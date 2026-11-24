<#
.SYNOPSIS
  以 mysqldump 備份網站資料庫（A9 備份還原演練）。Windows PowerShell 5.1 與 PowerShell 7 皆可執行。

.DESCRIPTION
  匯出成 <資料庫>_<yyyyMMdd_HHmmss>.sql，使用
    mysqldump --single-transaction --routines --triggers --default-character-set=utf8mb4 --no-tablespaces
  密碼不會出現在命令列：連線資訊寫進暫存的 --defaults-extra-file，用完立即刪除。
  連線設定的來源（優先順序）：參數 > 環境變數 > 專案根目錄的 .env > 預設值。
  每次執行都會在輸出資料夾的 backup_history.log 追加一行操作紀錄（時間、檔案、大小、SHA-256、耗時）。

.PARAMETER MysqlBin
  mysqldump.exe 所在資料夾。預設依序尋找：環境變數 MYSQL_BIN、Laragon（C:\laragon\bin\mysql\*\bin）、
  XAMPP（C:\xampp\mysql\bin）、PATH。

.PARAMETER Database
  要備份的資料庫，預設為 .env 的 DB_NAME（textbook_exchange）。

.PARAMETER Host
  MySQL 主機（也可寫 -DbHost），預設 .env 的 DB_HOST 或 127.0.0.1。

.PARAMETER AskPassword
  執行時以隱藏輸入詢問密碼；不加時使用環境變數或 .env 的 DB_PASS（Laragon/XAMPP 預設 root 無密碼）。

.EXAMPLE
  powershell -ExecutionPolicy Bypass -File scripts\backup.ps1
.EXAMPLE
  pwsh -File scripts/backup.ps1 -Database textbook_exchange -User root -Host 127.0.0.1 -Port 3306 -AskPassword
.EXAMPLE
  .\scripts\backup.ps1 -MysqlBin "C:\xampp\mysql\bin" -OutDir "D:\backups"
#>
[CmdletBinding()]
param(
    [string]$MysqlBin = '',
    [string]$Database = '',
    [string]$User = '',
    [Alias('Host')][string]$DbHost = '',
    [int]$Port = 0,
    [string]$OutDir = '',
    [switch]$AskPassword
)

$ErrorActionPreference = 'Stop'
Set-StrictMode -Version 2
$ProjectRoot = Split-Path -Parent $PSScriptRoot
try { [Console]::OutputEncoding = New-Object System.Text.UTF8Encoding($false) } catch { }

# ------------------------------------------------------------------ 共用函式（restore.ps1 內有相同的一份）

function Read-DotEnv([string]$Path) {
    $map = @{}
    if (-not (Test-Path -LiteralPath $Path)) { return $map }
    foreach ($raw in [System.IO.File]::ReadAllLines($Path)) {
        $line = $raw.Trim()
        if ($line -eq '' -or $line.StartsWith('#')) { continue }
        $pos = $line.IndexOf('=')
        if ($pos -lt 1) { continue }
        $k = $line.Substring(0, $pos).Trim()
        $v = $line.Substring($pos + 1).Trim()
        if ($v -ne '' -and $v[0] -ne '"' -and $v[0] -ne "'") { $v = ($v -replace '\s+#.*$', '').Trim() }
        if ($v.Length -ge 2 -and (($v[0] -eq '"' -and $v[-1] -eq '"') -or ($v[0] -eq "'" -and $v[-1] -eq "'"))) { $v = $v.Substring(1, $v.Length - 2) }
        $map[$k] = $v
    }
    return $map
}

$DotEnv = Read-DotEnv (Join-Path $ProjectRoot '.env')

function Get-Setting([string]$Value, [string]$Name, [string]$Default) {
    if ($Value -ne '') { return $Value }
    $envValue = [Environment]::GetEnvironmentVariable($Name)
    if ($null -ne $envValue -and $envValue -ne '') { return $envValue }
    if ($DotEnv.ContainsKey($Name) -and $DotEnv[$Name] -ne '') { return $DotEnv[$Name] }
    return $Default
}

function Find-MysqlBin([string]$Override, [string]$Exe) {
    $candidates = New-Object System.Collections.Generic.List[string]
    if ($Override -ne '') {
        if (Test-Path -LiteralPath $Override -PathType Leaf) { $Override = Split-Path -Parent $Override }
        $candidates.Add($Override)
    } else {
        if ($env:MYSQL_BIN) { $candidates.Add($env:MYSQL_BIN) }
        foreach ($root in @('C:\laragon\bin\mysql', 'D:\laragon\bin\mysql')) {
            if (Test-Path -LiteralPath $root) {
                Get-ChildItem -LiteralPath $root -Directory | Sort-Object Name -Descending | ForEach-Object { $candidates.Add((Join-Path $_.FullName 'bin')) }
            }
        }
        $candidates.Add('C:\xampp\mysql\bin')
        $candidates.Add('D:\xampp\mysql\bin')
        $cmd = Get-Command $Exe -ErrorAction SilentlyContinue
        if ($cmd) { $candidates.Add((Split-Path -Parent $cmd.Source)) }
    }
    foreach ($dir in $candidates) {
        $path = Join-Path $dir $Exe
        if (Test-Path -LiteralPath $path -PathType Leaf) { return (Resolve-Path -LiteralPath $path).Path }
    }
    throw "找不到 $Exe。請用 -MysqlBin 指定資料夾，例如 -MysqlBin 'C:\laragon\bin\mysql\mysql-8.0.30-winx64\bin'"
}

function Get-DbPassword([bool]$Ask) {
    if ($Ask) {
        $secure = Read-Host -AsSecureString 'MySQL 密碼'
        $bstr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
        try { return [Runtime.InteropServices.Marshal]::PtrToStringBSTR($bstr) } finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($bstr) }
    }
    return (Get-Setting '' 'DB_PASS' '')
}

# 連線資訊寫進暫存的 MySQL 選項檔（--defaults-extra-file），密碼不出現在命令列與行程清單
function New-MysqlOptionFile([string]$User, [string]$Password, [string]$DbHost, [int]$Port) {
    $quote = {
        param([string]$s)
        $s = $s.Replace('\', '\\')
        if ($s.Contains('"')) { return "'" + $s + "'" }
        return '"' + $s + '"'
    }
    $content = "[client]`nuser=" + (& $quote $User) + "`npassword=" + (& $quote $Password) + "`nhost=" + $DbHost + "`nport=" + $Port + "`n"
    $path = [System.IO.Path]::GetTempFileName()
    [System.IO.File]::WriteAllText($path, $content, (New-Object System.Text.UTF8Encoding($false)))
    return $path
}

function ConvertTo-WinArg([string]$Arg) {
    if ($Arg -ne '' -and $Arg -notmatch '[\s"]') { return $Arg }
    $sb = New-Object System.Text.StringBuilder
    [void]$sb.Append('"')
    $backslashes = 0
    foreach ($ch in $Arg.ToCharArray()) {
        if ($ch -eq '\') { $backslashes++; continue }
        if ($ch -eq '"') { [void]$sb.Append('\' * (2 * $backslashes + 1)); [void]$sb.Append('"'); $backslashes = 0; continue }
        if ($backslashes -gt 0) { [void]$sb.Append('\' * $backslashes); $backslashes = 0 }
        [void]$sb.Append($ch)
    }
    [void]$sb.Append('\' * (2 * $backslashes))
    [void]$sb.Append('"')
    return $sb.ToString()
}

# 執行外部程式；stdout 可直接寫入檔案（二進位安全，避免 PowerShell 5.1 把重新導向轉成 UTF-16）
function Invoke-Native([string]$Exe, [string[]]$Arguments, [string]$StdinFile = '', [string]$StdoutFile = '') {
    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = $Exe
    $psi.Arguments = (($Arguments | ForEach-Object { ConvertTo-WinArg $_ }) -join ' ')
    $psi.UseShellExecute = $false
    $psi.CreateNoWindow = $true
    $psi.RedirectStandardOutput = $true
    $psi.RedirectStandardError = $true
    $psi.RedirectStandardInput = ($StdinFile -ne '')
    $utf8 = New-Object System.Text.UTF8Encoding($false)
    $psi.StandardOutputEncoding = $utf8
    $psi.StandardErrorEncoding = $utf8
    $p = [System.Diagnostics.Process]::Start($psi)
    $errTask = $p.StandardError.ReadToEndAsync()
    $outTask = $null
    if ($StdoutFile -ne '') {
        $fs = [System.IO.File]::Open($StdoutFile, [System.IO.FileMode]::Create, [System.IO.FileAccess]::Write, [System.IO.FileShare]::None)
        try { $p.StandardOutput.BaseStream.CopyTo($fs) } finally { $fs.Dispose() }
    } else {
        $outTask = $p.StandardOutput.ReadToEndAsync()
    }
    if ($StdinFile -ne '') {
        $in = [System.IO.File]::OpenRead($StdinFile)
        try { $in.CopyTo($p.StandardInput.BaseStream) } catch [System.IO.IOException] { } finally { $in.Dispose(); try { $p.StandardInput.Close() } catch { } }
    }
    $p.WaitForExit()
    $stdout = ''
    if ($null -ne $outTask) { $stdout = $outTask.Result }
    return [pscustomobject]@{ ExitCode = $p.ExitCode; StdOut = $stdout; StdErr = $errTask.Result.Trim() }
}

function Write-History([string]$Dir, [string]$Line) {
    if (-not (Test-Path -LiteralPath $Dir)) { New-Item -ItemType Directory -Path $Dir -Force | Out-Null }
    [System.IO.File]::AppendAllText((Join-Path $Dir 'backup_history.log'), $Line + [Environment]::NewLine, (New-Object System.Text.UTF8Encoding($false)))
}

# ------------------------------------------------------------------ 備份

$Database = Get-Setting $Database 'DB_NAME' 'textbook_exchange'
$User = Get-Setting $User 'DB_USER' 'root'
$DbHost = Get-Setting $DbHost 'DB_HOST' '127.0.0.1'
if ($Port -le 0) { $Port = [int](Get-Setting '' 'DB_PORT' '3306') }
if ($OutDir -eq '') { $OutDir = Join-Path $ProjectRoot 'storage\backups' }
if ($Database -notmatch '^[A-Za-z0-9_]{1,64}$') { throw "資料庫名稱只能包含英數字與底線：$Database" }

$dump = Find-MysqlBin $MysqlBin 'mysqldump.exe'
if (-not (Test-Path -LiteralPath $OutDir)) { New-Item -ItemType Directory -Path $OutDir -Force | Out-Null }
$OutDir = (Resolve-Path -LiteralPath $OutDir).Path
$stamp = Get-Date -Format 'yyyyMMdd_HHmmss'
$outFile = Join-Path $OutDir ("{0}_{1}.sql" -f $Database, $stamp)

$version = (Invoke-Native $dump @('--version')).StdOut.Trim()
Write-Host "mysqldump：$dump"
Write-Host "版本　　　：$version"
Write-Host "來源　　　：$User@${DbHost}:$Port / $Database"
Write-Host "輸出　　　：$outFile"

$optFile = New-MysqlOptionFile $User (Get-DbPassword $AskPassword.IsPresent) $DbHost $Port
$sw = [System.Diagnostics.Stopwatch]::StartNew()
try {
    $result = Invoke-Native $dump @(
        "--defaults-extra-file=$optFile",
        '--single-transaction', '--routines', '--triggers',
        '--default-character-set=utf8mb4', '--no-tablespaces',
        $Database
    ) -StdoutFile $outFile
} finally {
    Remove-Item -LiteralPath $optFile -Force -ErrorAction SilentlyContinue
}
$sw.Stop()

if ($result.ExitCode -ne 0) {
    Remove-Item -LiteralPath $outFile -Force -ErrorAction SilentlyContinue
    Write-History $OutDir ("{0}`tBACKUP`tFAILED`t{1}`texit={2}`t{3}" -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'), $Database, $result.ExitCode, $result.StdErr)
    Write-Error "mysqldump 失敗（exit $($result.ExitCode)）：$($result.StdErr)" -ErrorAction Continue
    exit 1
}
if ($result.StdErr -ne '') { Write-Warning $result.StdErr }

# 完整性檢查：mysqldump 正常結束時最後一行是「-- Dump completed on …」
$tail = ''
$fs = [System.IO.File]::OpenRead($outFile)
try {
    $len = [Math]::Min(512, $fs.Length)
    [void]$fs.Seek(-$len, [System.IO.SeekOrigin]::End)
    $buf = New-Object byte[] $len
    [void]$fs.Read($buf, 0, $len)
    $tail = [System.Text.Encoding]::UTF8.GetString($buf)
} finally { $fs.Dispose() }
if ($tail -notmatch 'Dump completed') {
    Write-Error "備份檔結尾沒有「Dump completed」，檔案可能不完整：$outFile" -ErrorAction Continue
    exit 1
}

$size = (Get-Item -LiteralPath $outFile).Length
$hash = (Get-FileHash -LiteralPath $outFile -Algorithm SHA256).Hash.ToLower()
$tables = @(Select-String -LiteralPath $outFile -Pattern '^CREATE TABLE ' -Encoding UTF8).Count
$seconds = '{0:N2}' -f $sw.Elapsed.TotalSeconds
Write-History $OutDir ("{0}`tBACKUP`tOK`t{1}`t{2}`t{3} bytes`tsha256={4}`t{5}s" -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'), $Database, (Split-Path -Leaf $outFile), $size, $hash, $seconds)

Write-Host ''
Write-Host "備份完成：$outFile"
Write-Host ("資料表　：{0} 張；大小 {1:N0} bytes；耗時 {2} 秒" -f $tables, $size, $seconds)
Write-Host "SHA-256 ：$hash"
Write-Host "還原演練：scripts\restore.ps1 -File `"$outFile`" -Database ${Database}_restore -CompareWith $Database"
