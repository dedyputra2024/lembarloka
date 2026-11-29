@echo off
title Deploy Runtime LembarLoka
echo ========================================================
echo   Deploy Berkas Runtime LembarLoka (Aman / Whitelist)
echo ========================================================
echo Pastikan variabel lingkungan LEMBARLOKA_FTP_HOST,
echo LEMBARLOKA_FTP_USER, dan LEMBARLOKA_FTP_PASS sudah disetel
echo atau tersimpan di %%USERPROFILE%%\.lembarloka.env.
echo.
python deploy_live.py %*
echo.
pause
