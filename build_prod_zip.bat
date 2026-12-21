@echo off
rem Zip de PRODUCCION del plugin Magento. Salida: bluex-magento-vX.Y.Z.zip (raiz app/code/BlueExpress/Shipping/).
rem ORCH_URL_PDN y X_API_KEY_PDN se leen del archivo .env (ignorado por git; ver .env.example).
rem Si ya existen como variables de entorno esas tienen prioridad.
rem El working tree no se modifica: todo se arma en %TEMP%.

setlocal
if exist "%~dp0.env" for /f "usebackq eol=# tokens=1,* delims==" %%A in ("%~dp0.env") do if not defined %%A set "%%A=%%B"
call "%~dp0build_zip.bat" pdn
set "RC=%ERRORLEVEL%"
endlocal & exit /b %RC%
