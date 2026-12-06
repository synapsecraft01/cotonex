@echo off
title Cotonex Wallet Service (Self-Custody)
cd /d "%~dp0wallet-service"
node src/run-all.js
pause
