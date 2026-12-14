# Microservicio de verificación facial 1:1 (Mr. Clock Asistencias).
# Motor: OpenCV (YuNet + SFace) + MiniFASNet en onnxruntime. Sin torch, sin GPU.
# IMPORTANTE: sólo debe escuchar en loopback del host. Ver docker-compose.yml.
FROM python:3.12-slim

# Dependencias de sistema mínimas:
#  - libglib2.0-0: requerida por opencv-python-headless.
#  - libgomp1: requerida por onnxruntime (OpenMP).
#  - curl: sólo para el HEALTHCHECK.
RUN apt-get update \
 && apt-get install -y --no-install-recommends libglib2.0-0 libgomp1 curl \
 && rm -rf /var/lib/apt/lists/*

WORKDIR /srv/face

# 1) Dependencias primero (capa cacheable, no cambia entre despliegues).
COPY requirements.txt ./
RUN pip install --no-cache-dir -r requirements.txt

# 2) Código y modelos. Los .onnx se verifican por sha256 al arrancar;
#    si alguno está alterado, el servicio NO inicia.
COPY app ./app
COPY models ./models

# Usuario sin privilegios (no corre como root).
RUN useradd --system --no-create-home --uid 10001 face \
 && chown -R face:face /srv/face
USER face

ENV FACE_MODELS_DIR=/srv/face/models \
    PYTHONUNBUFFERED=1 \
    HOME=/tmp

EXPOSE 8090

# El token se inyecta por entorno (FACE_SERVICE_TOKEN); nunca se hornea en la imagen.
HEALTHCHECK --interval=30s --timeout=5s --start-period=25s --retries=3 \
  CMD curl -fsS -H "Authorization: Bearer $FACE_SERVICE_TOKEN" \
      http://127.0.0.1:8090/health || exit 1

# Un worker es suficiente para ~300 colaboradores (1 req/s en picos). Sube
# --workers sólo si la medición real lo justifica (cada worker carga los modelos).
CMD ["uvicorn", "app.main:app", "--host", "0.0.0.0", "--port", "8090", "--workers", "1"]
