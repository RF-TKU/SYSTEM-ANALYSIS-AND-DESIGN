<# 停止 nginx 與所有 php-cgi（只停 <Runtime> 底下的程序，不動 MySQL）。#>
param(
    [string]$Runtime = 'C:\Users\user\textbook-dev-runtime',
    [int]$Workers = 8,
    [int]$BasePort = 9101
)
$nginxExe = Join-Path $Runtime 'nginx\nginx.exe'
$phpExe   = Join-Path $Runtime 'php\php-cgi.exe'
Get-Process nginx -ErrorAction SilentlyContinue | Where-Object { $_.Path -eq $nginxExe } | Stop-Process -Force -ErrorAction SilentlyContinue
Get-Process php-cgi -ErrorAction SilentlyContinue | Where-Object { $_.Path -eq $phpExe } | Stop-Process -Force -ErrorAction SilentlyContinue
$left = @(Get-Process nginx, php-cgi -ErrorAction SilentlyContinue | Where-Object { $_.Path -in @($nginxExe, $phpExe) }).Count
Write-Host "已停止 nginx 與 php-cgi（剩餘 $left 個）"
