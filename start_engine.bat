@echo off
title Moteur Cotonex
cd /d "%~dp0"
:boucle
C:\xampp\php\php.exe engine.php
echo Le moteur s est arrete. Redemarrage dans 3 secondes...
timeout /t 3 >nul
goto boucle
