@echo off
cd /d "%~dp0"
where npm >nul 2>nul
if errorlevel 1 (
 echo Pasang Node.js 22 LTS dengan npm, lalu buka kembali skrip ini.
 pause
 exit /b 1
)
call npm install --no-audit --no-fund
if errorlevel 1 goto gagal
call npm run build
if errorlevel 1 goto gagal
echo Build selesai. Muat ulang LembarLoka dengan Ctrl+F5.
pause
exit /b 0
:gagal
echo Build gagal. Lihat pesan di atas dan periksa koneksi internet.
pause
exit /b 1
