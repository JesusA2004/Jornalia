import { createContext, type ReactNode, useCallback, useContext, useEffect, useMemo, useState } from 'react';

import * as SecureStore from 'expo-secure-store';

import { ApiRequestError, NetworkError } from '@/api/errors';
import { api } from '@/services/container';
import { cacheGet, cacheSet } from '@/storage/db';
import type { PendingDocument } from '@/types/contracts';

import { AGREEMENT_CODE, applyKioskOnly, decideGate, type FetchOutcome, type GateDecision } from './gate';

const CACHE_KEY = 'documents.pending';

interface DocumentsValue extends GateDecision {
  loading: boolean;
  refresh: () => Promise<void>;
  /** Quita de la lista un documento ya firmado/aceptado. */
  markSigned: (id: number) => void;
  /** No aceptó el convenio: marca sólo en el kiosco de su sucursal. */
  kioskOnly: boolean;
  setKioskOnly: (value: boolean) => Promise<void>;
}

const kioskKey = (userId: number) => `kiosk_only_${userId}`;

const DocumentsContext = createContext<DocumentsValue | null>(null);

async function fetchOutcome(): Promise<FetchOutcome> {
  try {
    return { kind: 'ok', docs: await api.documents.pending() };
  } catch (e) {
    if (e instanceof ApiRequestError && (e.status === 404 || e.status === 405)) return { kind: 'unsupported' };
    if (e instanceof NetworkError || (e instanceof ApiRequestError && e.isRetriable)) return { kind: 'network' };
    return { kind: 'error' };
  }
}

/** Consulta el servidor (o la caché sin conexión) y decide el bloqueo. */
async function loadDecision(): Promise<GateDecision> {
  const outcome = await fetchOutcome();
  if (outcome.kind === 'ok') await cacheSet(CACHE_KEY, outcome.docs).catch(() => undefined);
  const cached = outcome.kind === 'ok' ? null : ((await cacheGet<PendingDocument[]>(CACHE_KEY).catch(() => null))?.value ?? null);
  return decideGate(outcome, cached);
}

/** Estado del convenio/aviso pendiente para bloquear el marcaje. */
export function DocumentsProvider({ userId, children }: { userId: number; children: ReactNode }) {
  const [decision, setDecision] = useState<GateDecision>({ blocked: false, docs: [], fromCache: false });
  const [loading, setLoading] = useState(true);
  const [kioskOnly, setKioskOnlyState] = useState(false);

  useEffect(() => {
    void SecureStore.getItemAsync(kioskKey(userId))
      .then((v) => setKioskOnlyState(v === '1'))
      .catch(() => undefined);
  }, [userId]);

  const setKioskOnly = useCallback(
    async (value: boolean) => {
      setKioskOnlyState(value);
      await (value ? SecureStore.setItemAsync(kioskKey(userId), '1') : SecureStore.deleteItemAsync(kioskKey(userId))).catch(() => undefined);
    },
    [userId],
  );

  const refresh = useCallback(async () => {
    setDecision(await loadDecision());
    setLoading(false);
  }, []);

  useEffect(() => {
    let alive = true;
    void loadDecision().then((d) => {
      if (!alive) return;
      setDecision(d);
      setLoading(false);
    });
    return () => {
      alive = false;
    };
  }, [userId]);

  const markSigned = useCallback((id: number) => {
    setDecision((d) => {
      // Firmó el convenio: vuelve a marcar desde su teléfono.
      if (d.docs.some((x) => x.id === id && x.code === AGREEMENT_CODE)) void setKioskOnly(false);
      const docs = d.docs.filter((x) => x.id !== id);
      void cacheSet(CACHE_KEY, docs).catch(() => undefined);
      return { ...d, docs, blocked: docs.length > 0 };
    });
  }, [setKioskOnly]);

  const value = useMemo<DocumentsValue>(
    () => ({ ...applyKioskOnly(decision, kioskOnly), loading, refresh, markSigned, kioskOnly, setKioskOnly }),
    [decision, kioskOnly, loading, refresh, markSigned, setKioskOnly],
  );
  return <DocumentsContext.Provider value={value}>{children}</DocumentsContext.Provider>;
}

export function useDocuments(): DocumentsValue {
  const ctx = useContext(DocumentsContext);
  if (!ctx) throw new Error('useDocuments debe usarse dentro de DocumentsProvider');
  return ctx;
}
