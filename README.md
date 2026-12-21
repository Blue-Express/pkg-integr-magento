# Bx Magento

## Instalación

Desde la raíz del proyecto Magento:

```
composer require blue-express/shipping

php bin/magento setup:upgrade
php bin/magento setup:di:compile
php bin/magento cache:clean
```

## Arquitectura (v1.1.0)

El plugin es un proxy delgado del orquestador. Cada carrier (EX/PY/MD, `Model/Carrier/AbstractBlueCarrier`) arma un único `POST /v1/pricing` con `origin` (ciudad y código de región de la tienda), `destination` (ciudad, región y `street` crudo), `country`, `domain`, `serviceTypes` (solo carriers activos) y `bultos`. El backend resuelve geolocalización, PUDO/PAQU, agencia y títulos; el plugin solo aplica `methodTitle`, `carrierTitle` y `total` del rate de su `serviceType`. `Model/RateQuoteCache` memoiza esa llamada en memoria durante el request PHP para que los 3 carriers compartan 1 sola (no hay cache persistente).

`POST /v1/geo` se usa únicamente en `Observer/OrderSaveAfter` para obtener distrito/estado de la orden hacia el webhook legacy. Las órdenes siguen yendo a `urlBx` (configuración del admin).

Ninguna falla (timeout, 5xx/HTML, 429, JSON inválido, `success=false`, falta el rate del carrier) debe romper el checkout ni el guardado de órdenes: el carrier simplemente no aparece y se reporta telemetría.
## Build (zips QA / producción)

`Model/BuildConfig.php` trae placeholders (`PON_AQUI_...`); los scripts lo reescriben **solo en el stage** (`%TEMP%`) y no modifican el working tree.

1. Completa `ORCH_URL_QA` / `ORCH_URL_PDN` al inicio de `build_qa_zip.bat` / `build_prod_zip.bat`.
2. Copia `.env.example` a `.env` (ignorado por git, no se incluye en el zip) y completa `ORCH_URL_QA|PDN` y `X_API_KEY_QA|PDN` (la API key la valida el API Gateway). También puedes definirlos como variables de entorno, que tienen prioridad.
3. Ejecuta `build_qa_zip.bat` o `build_prod_zip.bat`. Salida: `bluex-magento-qa-vX.Y.Z.zip` / `bluex-magento-vX.Y.Z.zip` con raíz `app/code/BlueExpress/Shipping/`. La versión sale de `composer.json`.

El build falla si la URL o la API key siguen con `PON_AQUI`. Nunca commitear estos valores.

## Tests

```
set COMPOSER=composer.test.json
composer install
vendor\bin\phpunit
```

(`composer.test.json` instala solo PHPUnit/Guzzle; los tests usan stubs mínimos de Magento.)

## Telemetría y códigos `BXM_*`

Los errores se loguean en `var/log` (con `errorCode` y `requestId`, para cruzar con el backend) y se envían a `POST /v1/plugin-errors` (máx. 20 eventos por request, sin PII).

**Contrato HTTP.** El backend devuelve el status HTTP real, siempre con el mismo envoltorio JSON (`success`, `errorCode`, `requestId`, `serverTime`, `data`/`rates`/`errors`). El cliente parsea el body aunque el status no sea 2xx, lee `errorCode` y nunca lanza; ante cualquier falla devuelve datos vacíos (geo `[]`, pricing `['pickup'=>false,'rates'=>[],'errors'=>[]]`).

**Qué NO es un error** (el carrier se oculta en silencio, sin telemetría ni logs `warning`/`error`, a lo sumo `debug`): datos incompletos del checkout (no se llama al backend), `200` con `MGT_VAL_INCOMPLETE_INPUT` o `MGT_PRC_NO_RATES`, `404 MGT_GEO_NOT_FOUND`, `422 MGT_PRC_INVALID_INPUT` (p. ej. país no CL) y `success=true` sin rates.

**Qué SÍ se reporta** (1 evento por request aunque consulten los 3 carriers): `400`, `401` (tras el reintento único), `429`, `500/502/503/504`, body vacío/no JSON (p. ej. HTML), keys faltantes, timeouts del cliente, excepciones PHP, configuración faltante y fallo del webhook de órdenes. El detalle incluye el status HTTP y el `errorCode` del backend.
| Código | Significado |
|---|---|
| `BXM_HTTP_TIMEOUT` | Timeout o falla de conexión con el orquestador |
| `BXM_HTTP_STATUS` | Status HTTP técnico (400, 401, 429, 5xx) o `success=false` con un `errorCode` inesperado; incluye status y `errorCode` del backend |
| `BXM_BAD_JSON` | Respuesta 200 que no es JSON o no trae `success` (con otro status se reporta como `BXM_HTTP_STATUS`) |
| `BXM_MISSING_KEY` | Respuesta sin las keys esperadas (p. ej. `rates`) |
| `BXM_CONFIG_MISSING` | URL/credenciales aún con placeholder en `BuildConfig` |
| `BXM_PHP_EXCEPTION` | Excepción PHP inesperada (carrier u observer) |
| `BXM_ORDER_WEBHOOK_FAILED` | Falló el envío de la orden a `urlBx` (incluye `orderId`) |
