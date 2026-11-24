<#
 啟動壓測用多程序伺服器：N 個 php-cgi（127.0.0.1:9101…）+ nginx（127.0.0.1:8108，round robin）。
 php -S 在 Windows 是單執行緒，不能代表正式部署；這個組合用來做 50 人壓測。
 用法（在專案根目錄）：
   powershell -File tests\k6\nginx\start-pool.ps1 [-Runtime C:\Users\user\textbook-dev-runtime] [-Workers 8] [-Port 8108] [-DbName tx_load]
 需要：<Runtime>\php\php-cgi.exe、<Runtime>\nginx\nginx.exe（nginx.org 的 Windows zip 解壓即可）。
 不會修改 .env：測試用設定都以「程序環境變數」傳給 php-cgi（程式的 env() 優先讀環境變數）。
 測完請執行 stop-pool.ps1。
#>
param(
    [string]$Runtime = 'C:\Users\user\textbook-dev-runtime',
    [int]$Workers = 8,
    [int]$Port = 8108,
    [int]$BasePort = 9101,
    [string]$DbName = 'tx_load',
    [string]$Otp = '246810'
)
$ErrorActionPreference = 'Stop'
$project = (Resolve-Path (Join-Path $PSScriptRoot ([string]"..{0}..{0}.." -f [char]92))).Path
$php   = Join-Path $Runtime 'php\php-cgi.exe'
$nginx = Join-Path $Runtime 'nginx\nginx.exe'
foreach ($f in @($php, $nginx)) { if (-not (Test-Path $f)) { throw "找不到 $f" } }

# 先清掉舊的（避免埠被占用）
& (Join-Path $PSScriptRoot 'stop-pool.ps1') -Runtime $Runtime -Workers $Workers -BasePort $BasePort | Out-Null

# 測試模式環境變數（只存在於這些子程序）
$envs = @{
    PHP_FCGI_MAX_REQUESTS = '0'   # 否則 Windows 的 php-cgi 處理約 500 個請求後會自行結束
    APP_ENV        = 'testing'
    TEST_FIXED_OTP = $Otp
    MAIL_DRIVER    = 'log'
    MAIL_LOG_FILE  = 'storage/logs/mail_tx_load.log'
    APP_LOG_FILE   = 'storage/logs/app_tx_load.log'
    DB_NAME        = $DbName
    SESSION_SECURE = 'false'
}
foreach ($k in $envs.Keys) { Set-Item -Path "Env:$k" -Value $envs[$k] }

$pidFile = Join-Path $Runtime 'nginx\logs\phpcgi.pids'
New-Item -ItemType Directory -Force (Join-Path $Runtime 'nginx\logs') | Out-Null
$pids = @()
$servers = @()
for ($i = 0; $i -lt $Workers; $i++) {
    $p = $BasePort + $i
    $proc = Start-Process -FilePath $php -ArgumentList '-b', "127.0.0.1:$p" -WorkingDirectory $project -WindowStyle Hidden -PassThru
    $pids += $proc.Id
    $servers += "        server 127.0.0.1:$p;"
}
$pids | Set-Content $pidFile

# 產生 nginx 設定（Windows 路徑改正斜線）
$tpl = Get-Content (Join-Path $PSScriptRoot 'nginx.conf.template') -Raw -Encoding UTF8
$docRoot = (Join-Path $project 'public').Replace([string][char]92, '/')
$conf = $tpl.Replace('@@LISTEN_PORT@@', "$Port").Replace('@@DOC_ROOT@@', $docRoot).Replace('@@UPSTREAM_SERVERS@@', ($servers -join "`n"))
$confPath = Join-Path $Runtime 'nginx\conf\textbook.conf'
[IO.File]::WriteAllText($confPath, $conf, (New-Object Text.UTF8Encoding($false)))

$prefix = (Join-Path $Runtime 'nginx') + '\'
& $nginx -p $prefix -c 'conf/textbook.conf' -t
if ($LASTEXITCODE -ne 0) { throw 'nginx 設定檢查失敗' }
Start-Process -FilePath $nginx -ArgumentList '-p', "`"$prefix`"", '-c', 'conf/textbook.conf' -WorkingDirectory $prefix -WindowStyle Hidden
Start-Sleep -Seconds 2
Write-Host "已啟動：nginx http://127.0.0.1:$Port ，php-cgi x $Workers（$BasePort-$($BasePort+$Workers-1)），DB=$DbName"
Write-Host "測完請執行 stop-pool.ps1"
