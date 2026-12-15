<script setup lang="ts">
/**
 * Selector de ubicación en mapa: buscar dirección, tocar el mapa o arrastrar el pin.
 * Devuelve latitud/longitud como texto con 7 decimales. Opcionalmente dibuja un radio.
 */
import 'maplibre-gl/dist/maplibre-gl.css';
import '@/pages/ubicacion/lib/maplibreWorker';
import { Crosshair, LoaderCircle, MapPin, Search } from '@lucide/vue';
import * as maplibregl from 'maplibre-gl';
import type { GeoJSONSource } from 'maplibre-gl';
import { onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    cssToken,
    DEFAULT_CENTER,
    DEFAULT_ZOOM,
    mapStyle,
} from '@/pages/ubicacion/lib/map';

const props = defineProps<{
    /** Domicilio para sugerir la búsqueda. */
    address?: string | null;
    /** Radio en metros a dibujar (geocercas). */
    radius?: number | null;
    invalid?: boolean;
}>();

const latitude = defineModel<string | null>('latitude', { default: null });
const longitude = defineModel<string | null>('longitude', { default: null });

const container = ref<HTMLDivElement | null>(null);
const map = shallowRef<maplibregl.Map | null>(null);
let marker: maplibregl.Marker | null = null;

const query = ref(props.address ?? '');
const searching = ref(false);
const locating = ref(false);
const message = ref<string | null>(null);

function current(): [number, number] | null {
    const lat = Number(latitude.value);
    const lng = Number(longitude.value);

    return latitude.value &&
        longitude.value &&
        !Number.isNaN(lat) &&
        !Number.isNaN(lng)
        ? [lng, lat]
        : null;
}

function circle(center: [number, number], meters: number): GeoJSON.Feature {
    const points: [number, number][] = [];
    const [lng, lat] = center;
    const dLat = meters / 111_320;
    const dLng = meters / (111_320 * Math.cos((lat * Math.PI) / 180));
    for (let i = 0; i <= 64; i++) {
        const a = (i / 64) * Math.PI * 2;
        points.push([lng + dLng * Math.cos(a), lat + dLat * Math.sin(a)]);
    }

    return {
        type: 'Feature',
        properties: {},
        geometry: { type: 'Polygon', coordinates: [points] },
    };
}

function drawRadius(): void {
    const m = map.value;
    const source = m?.getSource('radius') as GeoJSONSource | undefined;
    const point = current();
    if (!source) {
        return;
    }
    source.setData({
        type: 'FeatureCollection',
        features: point && props.radius ? [circle(point, props.radius)] : [],
    });
}

function place(lng: number, lat: number, fly = false): void {
    latitude.value = lat.toFixed(7);
    longitude.value = lng.toFixed(7);
    message.value = null;
    const m = map.value;
    if (!m) {
        return;
    }
    if (!marker) {
        marker = new maplibregl.Marker({
            color: cssToken('--brand', '#3ACDDE'),
            draggable: true,
        })
            .setLngLat([lng, lat])
            .addTo(m);
        marker.on('dragend', () => {
            const p = marker!.getLngLat();
            place(p.lng, p.lat);
        });
    } else {
        marker.setLngLat([lng, lat]);
    }
    if (fly) {
        m.flyTo({ center: [lng, lat], zoom: Math.max(m.getZoom(), 16) });
    }
    drawRadius();
}

async function search(): Promise<void> {
    const q = query.value.trim();
    if (q.length < 3) {
        return;
    }
    searching.value = true;
    message.value = null;
    try {
        const url = `https://nominatim.openstreetmap.org/search?format=json&limit=1&countrycodes=mx&accept-language=es&q=${encodeURIComponent(q)}`;
        const res = await fetch(url, {
            headers: { Accept: 'application/json' },
        });
        const found = (await res.json()) as { lat: string; lon: string }[];
        if (found.length > 0) {
            place(Number(found[0].lon), Number(found[0].lat), true);
        } else {
            message.value = 'No se encontró. Toca el mapa en el lugar exacto.';
        }
    } catch {
        message.value =
            'Sin conexión al buscador. Toca el mapa en el lugar exacto.';
    } finally {
        searching.value = false;
    }
}

function locate(): void {
    if (!navigator.geolocation) {
        message.value = 'Este navegador no comparte ubicación.';

        return;
    }
    locating.value = true;
    navigator.geolocation.getCurrentPosition(
        (pos) => {
            locating.value = false;
            place(pos.coords.longitude, pos.coords.latitude, true);
        },
        () => {
            locating.value = false;
            message.value = 'No se pudo obtener tu ubicación.';
        },
        { enableHighAccuracy: true, timeout: 10_000 },
    );
}

onMounted(() => {
    if (!container.value) {
        return;
    }
    const start = current();
    const m = new maplibregl.Map({
        container: container.value,
        style: mapStyle(),
        center: start ?? DEFAULT_CENTER,
        zoom: start ? 16 : DEFAULT_ZOOM,
        attributionControl: { compact: true },
    });
    m.addControl(
        new maplibregl.NavigationControl({ showCompass: false }),
        'top-right',
    );
    m.on('load', () => {
        const color = cssToken('--brand', '#3ACDDE');
        m.addSource('radius', {
            type: 'geojson',
            data: { type: 'FeatureCollection', features: [] },
        });
        m.addLayer({
            id: 'radius-fill',
            type: 'fill',
            source: 'radius',
            paint: { 'fill-color': color, 'fill-opacity': 0.15 },
        });
        m.addLayer({
            id: 'radius-line',
            type: 'line',
            source: 'radius',
            paint: { 'line-color': color, 'line-width': 2 },
        });
        drawRadius();
    });
    m.on('click', (e) => place(e.lngLat.lng, e.lngLat.lat));
    map.value = m;
    if (start) {
        place(start[0], start[1]);
    }
});

watch(() => props.radius, drawRadius);

onBeforeUnmount(() => {
    marker?.remove();
    map.value?.remove();
});
</script>

<template>
    <div class="grid gap-2">
        <div class="flex gap-2">
            <Input
                v-model="query"
                placeholder="Busca la dirección"
                class="flex-1"
                @keydown.enter.prevent="search"
            />
            <Button
                type="button"
                variant="outline"
                size="icon"
                aria-label="Buscar"
                :disabled="searching"
                @click="search"
            >
                <LoaderCircle
                    v-if="searching"
                    class="animate-spin"
                    aria-hidden="true"
                />
                <Search v-else aria-hidden="true" />
            </Button>
            <Button
                type="button"
                variant="outline"
                size="icon"
                aria-label="Usar mi ubicación"
                :disabled="locating"
                @click="locate"
            >
                <LoaderCircle
                    v-if="locating"
                    class="animate-spin"
                    aria-hidden="true"
                />
                <Crosshair v-else aria-hidden="true" />
            </Button>
        </div>
        <div
            ref="container"
            class="h-64 w-full overflow-hidden rounded-xl border transition-shadow"
            :class="invalid ? 'border-destructive' : 'hover:shadow-elev-1'"
        />
        <p class="flex items-center gap-1.5 text-xs text-muted-foreground">
            <MapPin class="size-3.5 shrink-0" aria-hidden="true" />
            <span v-if="message">{{ message }}</span>
            <span v-else-if="latitude && longitude"
                >Pin colocado · arrástralo para ajustar.</span
            >
            <span v-else>Toca el mapa donde está la sucursal.</span>
        </p>
    </div>
</template>
