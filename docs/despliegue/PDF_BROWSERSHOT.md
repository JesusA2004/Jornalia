# PDF con Browsershot (constancia del convenio)

La constancia del convenio de registro electrónico (expediente › Registro electrónico › **PDF**, y **Convenios PDF** en Colaboradores) se genera con Browsershot (Chromium headless). Si Chromium no está instalado o falla, el sistema usa Dompdf con el mismo diseño: la descarga nunca se rompe.

Motor y rutas en `Web/config/pdf.php` (variables `PDF_ENGINE` y `BROWSERSHOT_*` del `.env`).

## Instalación en Ubuntu 24.04 (VPS compartido)

> **No instalar ni actualizar paquetes de base de datos.** El VPS es compartido con el ERP y otros sistemas: nada de `apt` de `mysql*`/`mariadb*`, ni `apt upgrade` general. Sólo los paquetes listados abajo, que son bibliotecas gráficas y fuentes.

1. Comprobar Node (≥ 20.19):

   ```bash
   node -v && which node && which npm
   ```

2. Bibliotecas que necesita Chromium headless y fuentes (sin tocar paquetes de BD):

   ```bash
   sudo apt-get update
   sudo apt-get install --no-install-recommends -y \
     libnss3 libatk1.0-0t64 libatk-bridge2.0-0t64 libcups2t64 libdrm2 \
     libxkbcommon0 libxcomposite1 libxdamage1 libxfixes3 libxrandr2 libgbm1 \
     libpango-1.0-0 libcairo2 libasound2t64 fonts-liberation fonts-dejavu-core
   ```

   Antes de confirmar, revisar que la lista de `apt` no incluya `mysql`, `mariadb` ni `libmysql*`; si aparecen, cancelar.

3. Puppeteer y Chrome en una carpeta propia (no dentro del proyecto, para que `npm ci` del despliegue no descargue Chromium):

   ```bash
   sudo mkdir -p /opt/mrclock-pdf && sudo chown "$USER":www-data /opt/mrclock-pdf
   cd /opt/mrclock-pdf
   npm init -y
   PUPPETEER_CACHE_DIR=/opt/mrclock-pdf/.cache npm install puppeteer@24
   PUPPETEER_CACHE_DIR=/opt/mrclock-pdf/.cache npx puppeteer browsers install chrome-headless-shell
   sudo chmod -R g+rX /opt/mrclock-pdf
   ```

   El último comando imprime la ruta del ejecutable, p. ej.
   `/opt/mrclock-pdf/.cache/chrome-headless-shell/linux-…/chrome-headless-shell-linux64/chrome-headless-shell`.

4. `.env` de la aplicación:

   ```dotenv
   PDF_ENGINE=browsershot
   BROWSERSHOT_NODE_BINARY=/usr/bin/node
   BROWSERSHOT_NPM_BINARY=/usr/bin/npm
   BROWSERSHOT_NODE_MODULES_PATH=/opt/mrclock-pdf/node_modules
   BROWSERSHOT_CHROME_PATH=/opt/mrclock-pdf/.cache/chrome-headless-shell/<versión>/chrome-headless-shell-linux64/chrome-headless-shell
   # Sólo si PHP-FPM corre sin espacio de nombres de usuario (error «No usable sandbox»):
   BROWSERSHOT_NO_SANDBOX=false
   BROWSERSHOT_TIMEOUT=60
   ```

   Luego `php artisan config:cache`.

5. Prueba como el usuario de PHP-FPM:

   ```bash
   sudo -u www-data php artisan tinker --execute="echo strlen(app(App\Domain\Signatures\Pdf\DesignedPdf::class)->render('<p>Prueba</p>'));"
   ```

   Si Browsershot falla, el error queda en el log (`report()`) y el PDF sale con Dompdf.

## Sin Chromium

Con `PDF_ENGINE=auto` (por omisión) y sin `BROWSERSHOT_CHROME_PATH`, se usa Dompdf directamente. Con `PDF_ENGINE=dompdf` nunca se intenta Browsershot.
