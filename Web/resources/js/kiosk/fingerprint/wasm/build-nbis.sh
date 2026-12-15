#!/usr/bin/env bash
# -----------------------------------------------------------------------------
# Compila NIST NBIS (mindtct + bozorth3, dominio público) a WebAssembly.
#
# ESTADO: preparado pero NO compilado en desarrollo (la PC no tiene Emscripten).
# Mientras no exista public/build/nbis/nbis.{js,wasm}, el kiosco usa la extracción y
# comparación en TypeScript (minutiae.ts / matcher.ts). Ver nbis.ts.
#
# Requisitos (reproducible): Docker con la imagen oficial de Emscripten, o emsdk.
#   docker run --rm -v "$PWD":/src -w /src emscripten/emsdk:3.1.74 \
#       bash resources/js/kiosk/fingerprint/wasm/build-nbis.sh
#
# Pasos:
#   1. Descarga NBIS 5.0.0 (NIST, dominio público) y verifica su SHA-256.
#   2. Compila sólo las bibliotecas necesarias: mindtct (lfs) y bozorth3 (bz_*),
#      más el adaptador nbis_glue.c con dos funciones exportadas.
#   3. Deja public/build/nbis/nbis.js + nbis.wasm (módulo ES, sin sistema de archivos).
#
# Después de compilar: prueba en /kiosco/diagnostico-huella y calibra el umbral de
# bozorth3 (habitual 40 para FMR ≈ 1/10 000; confirmar con datos de la sucursal).
# -----------------------------------------------------------------------------
set -euo pipefail

NBIS_VERSION="5.0.0"
NBIS_URL="${NBIS_URL:-https://nigos.nist.gov/nist/nbis/nbis_v5_0_0.zip}"
# Anotar aquí el SHA-256 del ZIP oficial la primera vez que se descargue desde NIST.
NBIS_SHA256="${NBIS_SHA256:-}"

ROOT="$(cd "$(dirname "$0")/../../../../.." && pwd)"
HERE="$ROOT/resources/js/kiosk/fingerprint/wasm"
WORK="${WORK:-$ROOT/storage/app/nbis-build}"
OUT="$ROOT/public/build/nbis"

mkdir -p "$WORK" "$OUT"
cd "$WORK"

if [ ! -f nbis.zip ]; then
    curl -fsSL "$NBIS_URL" -o nbis.zip
fi
if [ -n "$NBIS_SHA256" ]; then
    echo "$NBIS_SHA256  nbis.zip" | sha256sum -c -
else
    echo "AVISO: sin NBIS_SHA256; anota este valor tras verificarlo con NIST:"
    sha256sum nbis.zip
fi
rm -rf Rel_${NBIS_VERSION} && unzip -q nbis.zip

SRC="$(find . -maxdepth 2 -type d -name 'Rel_*' | head -n1)"
[ -n "$SRC" ] || SRC="."

INC=(
    -I"$SRC/mindtct/include"
    -I"$SRC/bozorth3/include"
    -I"$SRC/commonnbis/include"
)

# Fuentes mínimas: biblioteca LFS de mindtct y núcleo de bozorth3.
LFS_SRC=$(find "$SRC/mindtct/src/lib/mindtct" -name '*.c')
BZ_SRC=$(find "$SRC/bozorth3/src/lib/bozorth3" -name '*.c')
UTIL_SRC=$(find "$SRC/commonnbis/src/lib/util" -name '*.c' 2>/dev/null || true)

emcc -O3 -flto \
    "${INC[@]}" \
    $LFS_SRC $BZ_SRC $UTIL_SRC \
    "$HERE/nbis_glue.c" \
    -s MODULARIZE=1 -s EXPORT_ES6=1 -s ENVIRONMENT=web \
    -s FILESYSTEM=0 -s ALLOW_MEMORY_GROWTH=1 \
    -s EXPORTED_FUNCTIONS='["_nbis_extract","_nbis_match","_malloc","_free"]' \
    -s EXPORTED_RUNTIME_METHODS='["HEAPU8","HEAP32"]' \
    -o "$OUT/nbis.js"

echo "Listo: $OUT/nbis.js y $OUT/nbis.wasm"
