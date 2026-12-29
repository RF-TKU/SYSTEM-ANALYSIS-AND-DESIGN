@echo off
chcp 65001 >nul
title Textbook Exchange
"%~dp0runtime\php\php.exe" "%~dp0runtime\launch.php" start %*
if errorlevel 1 pause
