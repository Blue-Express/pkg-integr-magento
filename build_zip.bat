@echo off
rem Script comun de build (no ejecutar directo): build_qa_zip.bat / build_prod_zip.bat
rem Uso interno: build_zip.bat qa|pdn   (ORCH_URL_QA / ORCH_URL_PDN vienen del wrapper)
rem
rem Todo se arma en %TEMP%; el working tree NO se modifica. BuildConfig.php se reescribe
rem solo en el stage. Valores por ambiente: X_API_KEY_QA|PDN (header x-api-key)
rem o .env (ignorado por git; ver .env.example).

setlocal
pushd "%~dp0"

set "ENVNAME=%~1"
if /i not "%ENVNAME%"=="qa" if /i not "%ENVNAME%"=="pdn" (echo ERROR: ambiente invalido "%ENVNAME%" & popd & exit /b 1)

if /i "%ENVNAME%"=="qa" set "ORCH_URL=%ORCH_URL_QA%"
if /i "%ENVNAME%"=="qa" set "API_KEY=%X_API_KEY_QA%"
if /i "%ENVNAME%"=="pdn" set "ORCH_URL=%ORCH_URL_PDN%"
if /i "%ENVNAME%"=="pdn" set "API_KEY=%X_API_KEY_PDN%"

if "%ORCH_URL%"=="" (echo ERROR: URL del orquestador vacia & popd & exit /b 1)
if "%API_KEY%"=="" (echo ERROR: falta X_API_KEY_%ENVNAME% ^(variable de entorno o .env^) & popd & exit /b 1)
echo "%ORCH_URL%"| findstr /i /c:"PON_AQUI" >nul
if not errorlevel 1 (echo ERROR: la URL del orquestador sigue con placeholder PON_AQUI & popd & exit /b 1)
echo "%API_KEY%"| findstr /i /c:"PON_AQUI" >nul
if not errorlevel 1 (echo ERROR: la API key sigue con placeholder PON_AQUI & popd & exit /b 1)

set "VER="
for /f "tokens=2 delims=:, " %%v in ('findstr /c:"\"version\"" composer.json') do set "VER=%%~v"
if "%VER%"=="" (echo ERROR: no se pudo leer la version de composer.json & popd & exit /b 1)

if /i "%ENVNAME%"=="qa" (set "OUT=bluex-magento-qa-v%VER%.zip") else (set "OUT=bluex-magento-v%VER%.zip")
set "STAGE=%TEMP%\bluex-magento-%ENVNAME%-build"
set "PKG=%STAGE%\app\code\BlueExpress\Shipping"
set "CFG=%PKG%\Model\BuildConfig.php"
set "ZIPPATH=app/code/BlueExpress/Shipping/Model/BuildConfig.php"

if exist "%STAGE%" rmdir /s /q "%STAGE%"
mkdir "%PKG%"
if errorlevel 1 (echo ERROR: no se pudo crear %STAGE% & popd & exit /b 1)

echo Copiando archivos al stage...
robocopy "%~dp0." "%PKG%" /E /NFL /NDL /NJH /NJS /NP /XD .git .agentkit docs tests vendor /XF *.bat *.zip phpunit.xml composer.phar composer.test.json composer.lock .phpunit.result.cache .gitignore .env .env.example
if errorlevel 8 (echo ERROR: robocopy fallo & popd & exit /b 1)

echo Generando BuildConfig.php (%ENVNAME%, v%VER%)...
> "%CFG%" echo ^<?php declare(strict_types=1);
>> "%CFG%" echo(
>> "%CFG%" echo namespace BlueExpress\Shipping\Model;
>> "%CFG%" echo(
>> "%CFG%" echo class BuildConfig
>> "%CFG%" echo {
>> "%CFG%" echo     const ENV = '%ENVNAME%';
>> "%CFG%" echo     const ORCHESTRATOR_URL = '%ORCH_URL%';
>> "%CFG%" echo     const PLUGIN_VERSION = '%VER%';
>> "%CFG%" echo     const API_KEY = '%API_KEY%';
>> "%CFG%" echo }

echo Creando %OUT%...
if exist "%OUT%" del /q "%OUT%"
tar -a -c -f "%OUT%" -C "%STAGE%" app
if errorlevel 1 (echo ERROR: fallo la creacion del zip & popd & exit /b 1)

echo Verificando BuildConfig dentro del zip...
set "CHECK=%STAGE%\BuildConfig.check.php"
tar -x -O -f "%OUT%" "%ZIPPATH%" > "%CHECK%"
if errorlevel 1 (echo ERROR: BuildConfig no esta en el zip & del /q "%OUT%" & popd & exit /b 1)
findstr /c:"const ENV = '%ENVNAME%';" "%CHECK%" >nul
if errorlevel 1 (echo ERROR: ENV incorrecto en el zip & del /q "%OUT%" & popd & exit /b 1)
findstr /c:"const PLUGIN_VERSION = '%VER%';" "%CHECK%" >nul
if errorlevel 1 (echo ERROR: version incorrecta en el zip & del /q "%OUT%" & popd & exit /b 1)
findstr /c:"const ORCHESTRATOR_URL = '%ORCH_URL%';" "%CHECK%" >nul
if errorlevel 1 (echo ERROR: URL incorrecta en el zip & del /q "%OUT%" & popd & exit /b 1)
findstr /c:"const API_KEY = '%API_KEY%';" "%CHECK%" >nul
if errorlevel 1 (echo ERROR: API key incorrecta en el zip & del /q "%OUT%" & popd & exit /b 1)
findstr /c:"PON_AQUI" "%CHECK%" >nul
if not errorlevel 1 (echo ERROR: quedan placeholders en el zip & del /q "%OUT%" & popd & exit /b 1)

rmdir /s /q "%STAGE%"
echo.
echo Listo: %CD%\%OUT%
popd
endlocal
