#!/usr/bin/env bash
# Redirige las carpetas de compilación nativa (build/ y .cxx/) de la app y de cada
# módulo de node_modules a otra unidad mediante uniones de directorio (junctions)
# de Windows. Útil cuando C: tiene poco espacio: la compilación de React Native
# genera varios GB. Las rutas que ve Gradle/CMake no cambian (siguen bajo
# Mobile/), sólo el lugar físico donde se escriben los archivos.
#
# Uso:  bash Mobile/e2e/android/build-en-otra-unidad.sh [D:/jornalia-movil-build]
# Revertir: borrar las uniones (rmdir) — se regeneran al compilar.
set -euo pipefail
MOBILE="$(cd "$(dirname "$0")/../.." && pwd)"
TARGET_ROOT="${1:-D:/jornalia-movil-build}"
mkdir -p "$TARGET_ROOT"

to_win() { cygpath -w "$1"; }

link_dir() { # <carpeta en Mobile> <nombre destino>
  local src="$1" name="$2" dst="$TARGET_ROOT/$2"
  mkdir -p "$dst"
  if [ -e "$src" ] || [ -L "$src" ]; then
    # Si ya es unión, no se toca.
    if [ -L "$src" ]; then return 0; fi
    rm -rf "$src"
  fi
  powershell.exe -NoProfile -Command "New-Item -ItemType Junction -Path '$(to_win "$src")' -Target '$(to_win "$dst")' | Out-Null"
  echo "unión: ${src#$MOBILE/} -> $dst"
}

cd "$MOBILE"
for d in node_modules/*/android node_modules/@*/*/android; do
  [ -f "$d/build.gradle" ] || [ -f "$d/build.gradle.kts" ] || continue
  name="$(echo "${d%/android}" | sed 's#node_modules/##; s#[@/]#_#g')"
  link_dir "$MOBILE/$d/build" "$name/build"
  if [ -f "$d/CMakeLists.txt" ] || grep -qs "externalNativeBuild" "$d/build.gradle" "$d/build.gradle.kts"; then
    link_dir "$MOBILE/$d/.cxx" "$name/.cxx"
  fi
done
if [ -d android ]; then
  link_dir "$MOBILE/android/build" "app-root/build"
  link_dir "$MOBILE/android/app/build" "app/build"
  link_dir "$MOBILE/android/app/.cxx" "app/.cxx"
fi
