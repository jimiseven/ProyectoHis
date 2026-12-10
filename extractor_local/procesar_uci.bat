@echo off
cd /d "%~dp0"
python gui_launcher.py
if errorlevel 1 (
    echo.
    echo Verifica que Python este instalado en el PATH de Windows.
    pause
)
