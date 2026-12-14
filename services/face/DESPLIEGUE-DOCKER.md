# Desplegar la verificación facial en el VPS (Docker)

Microservicio **interno** y **local** (sin terceros): OpenCV YuNet + SFace + MiniFASNet
sobre `onnxruntime` (sin torch, sin GPU). Dimensionado para tu VPS: 4 vCPU / 16 GB,
~300 colaboradores (≈1 verificación por segundo en picos de entrada).

> Detalle técnico, modelos, licencias y umbrales: `../../docs/seguridad/BIOMETRIA.md`.

## 1. Requisitos en el servidor
- Docker + plugin `compose` (Ubuntu 24.04: `apt install docker.io docker-compose-v2`).
- Los 4 modelos en `services/face/models/` (ya versionados; se validan por sha256 al arrancar).

## 2. Token compartido
En `services/face/.env` (no versionado):
```
FACE_SERVICE_TOKEN=<cadena larga aleatoria>
```
Genera uno: `openssl rand -base64 48 | tr -d '\n'`. El **mismo** valor va en `Web/.env`.

## 3. Levantar el servicio
```
cd services/face
docker compose up -d --build
```
Queda escuchando **sólo** en `127.0.0.1:8090` (no se expone a internet).
Comprobar:
```
curl -s -H "Authorization: Bearer $FACE_SERVICE_TOKEN" http://127.0.0.1:8090/health
```
Debe responder `{"status":"ok", ...}`. Sin token → `401`.

## 4. Conectar Laravel
En `Web/.env`:
```
FACE_SERVICE_URL=http://127.0.0.1:8090
FACE_SERVICE_TOKEN=<el mismo token>
```
Luego:
```
php artisan config:clear   # en producción: php artisan config:cache
```
A partir de aquí `available = true` y RH puede **exigir** rostro en la política del puesto.

## 5. Antes de usarlo en serio (honesto)
- **Calibrar umbrales con teléfonos reales** (`FACE_MATCH_THRESHOLD`, `FACE_LIVENESS_THRESHOLD`
  en `services/face/.env`): probar que entra el titular y que **no** entra una foto/pantalla/video.
- No es certificado ISO 30107-3 ni NIST: es un **factor adicional**, no infalible. Úsalo junto
  con dispositivo autorizado, firma del marcaje y geocerca; nunca como control único.
- Mantén siempre una **alternativa de asistencia** (NIP/biometría del teléfono) ante fallos.
- Publica el **aviso de privacidad biométrico** (documento `BIOMETRIA`) y recaba consentimiento
  antes de enrolar: el enrolamiento ya lo exige.

## 6. Seguridad del contenedor
- Publicado sólo en loopback (`127.0.0.1:8090:8090`), usuario sin privilegios, `no-new-privileges`.
- No escribe imágenes a disco ni a logs; procesa en memoria y descarta.
- No lo pongas detrás de Nginx público ni le abras el puerto en el firewall.
