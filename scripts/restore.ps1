<#
.SYNOPSIS
  把 backup.ps1 產生的 .sql 備份匯入 MySQL（A9 備份還原演練）。Windows PowerShell 5.1 與 PowerShell 7 皆可執行。

.DESCRIPTION
  - 目標資料庫不存在時自動建立（utf8mb4 / utf8mb4_unicode_ci），因此可以還原到新的資料庫名稱做演練，不動到正式資料。
  - 目標資料庫已有資料表時，必須加 -Force 才會執行：先刪除整個目標資料庫再重建，確保還原結果與備份完全一致。
  - 還原後列出每張表的實際筆數（COUNT(*)）與 CHECKSUM TABLE；加 -CompareWith <來源資料庫> 會逐表比對，
    有任何不一致時以 exit code 2 結束。
  - 密碼不會出現在命令列：連線資訊寫進暫存的 --defaults-extra-file，用完立即刪除。
  - 操作紀錄追加到 storage\backups\backup_history.log。

.EXAMPLE
  powershell -ExecutionPolicy Bypass -File scripts\restore.ps1 -File storage\backups\textbook_exchange_20261124_101500.sql -Database textbook_exchange_restore -CompareWith textbook_exchange
.EXAMPLE
  pwsh -File scripts/restore.ps1 -File D:\backups\textbook_exchange_20261124_101500.sql -Database textbook_exchange -Force -AskPassword
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)][string]$File,
    [string]$Database = '',
    [string]$CompareWith = '',
    [string]$MysqlBin = '',
    [string]$User = '',
    [Alias('Host')][string]$DbHost = '',
    [int]$Port = 0,
    [switch]$Force,
    [switch]$AskPassword
)

$ErrorActionPreference = 'Stop'
Set-StrictMode -Version 2
$ProjectRoot = Split-Path -Parent $PSScriptRoot
try { [Console]::OutputEncoding = New-Object System.Text.UTF8Encoding($false) } catch { }

# ------------------------------------------------------------------ 共用函式（backup.ps1 內有相同的一份）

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

# 執行外部程式；stdin 可直接由檔案餵入（二進位安全，PowerShell 沒有 < 重新導向）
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

# ------------------------------------------------------------------ 還原

$Database = Get-Setting $Database 'DB_NAME' 'textbook_exchange'
$User = Get-Setting $User 'DB_USER' 'root'
$DbHost = Get-Setting $DbHost 'DB_HOST' '127.0.0.1'
if ($Port -le 0) { $Port = [int](Get-Setting '' 'DB_PORT' '3306') }
foreach ($name in @($Database, $CompareWith)) {
    if ($name -ne '' -and $name -notmatch '^[A-Za-z0-9_]{1,64}$') { throw "資料庫名稱只能包含英數字與底線：$name" }
}
if (-not (Test-Path -LiteralPath $File -PathType Leaf)) { throw "找不到備份檔：$File" }
$File = (Resolve-Path -LiteralPath $File).Path
$HistoryDir = Join-Path $ProjectRoot 'storage\backups'

$mysql = Find-MysqlBin $MysqlBin 'mysql.exe'
$version = (Invoke-Native $mysql @('--version')).StdOut.Trim()
Write-Host "mysql　：$mysql"
Write-Host "版本　 ：$version"
Write-Host "備份檔 ：$File（$((Get-Item -LiteralPath $File).Length) bytes，SHA-256 $((Get-FileHash -LiteralPath $File -Algorithm SHA256).Hash.ToLower())）"
Write-Host "目標　 ：$User@${DbHost}:$Port / $Database"

$optFile = New-MysqlOptionFile $User (Get-DbPassword $AskPassword.IsPresent) $DbHost $Port

# 以 mysql -N -B -e 執行查詢，回傳每列的欄位陣列
function Invoke-Query([string]$Sql, [string]$Db = '') {
    $queryArgs = @("--defaults-extra-file=$optFile", '--default-character-set=utf8mb4', '-N', '-B', '-e', $Sql)
    if ($Db -ne '') { $queryArgs += $Db }
    $r = Invoke-Native $mysql $queryArgs
    if ($r.ExitCode -ne 0) { throw "mysql 執行失敗（exit $($r.ExitCode)）：$($r.StdErr)" }
    $rows = @()
    foreach ($line in ($r.StdOut -split "`r?`n")) {
        if ($line -ne '') { $rows += , ($line -split "`t") }
    }
    return , $rows
}

# 每張表的實際筆數與 CHECKSUM TABLE
function Get-TableStats([string]$Db) {
    $tables = @()
    foreach ($row in (Invoke-Query "SELECT table_name FROM information_schema.tables WHERE table_schema = '$Db' AND table_type = 'BASE TABLE' ORDER BY table_name")) {
        if ($row[0] -notmatch '^[A-Za-z0-9_]+$') { throw "資料表名稱含有非預期字元：$($row[0])" }
        $tables += $row[0]
    }
    $stats = [ordered]@{}
    if ($tables.Count -eq 0) { return $stats }
    $countSql = ($tables | ForEach-Object { "SELECT '$_', COUNT(*) FROM ``$_``" }) -join ' UNION ALL '
    foreach ($row in (Invoke-Query $countSql $Db)) { $stats[$row[0]] = @{ Rows = [long]$row[1]; Checksum = '' } }
    $checksumSql = 'CHECKSUM TABLE ' + (($tables | ForEach-Object { "``$_``" }) -join ', ')
    foreach ($row in (Invoke-Query $checksumSql $Db)) {
        $t = $row[0].Substring($row[0].IndexOf('.') + 1)
        if ($stats.Contains($t)) { $stats[$t].Checksum = $row[1] }
    }
    return $stats
}

$sw = [System.Diagnostics.Stopwatch]::StartNew()
$exitCode = 0
try {
    $existing = [int](Invoke-Query "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$Database'")[0][0]
    if ($existing -gt 0) {
        if (-not $Force) {
            throw "目標資料庫 $Database 已有 $existing 張資料表。還原會覆蓋整個資料庫；確定要執行請加 -Force（演練時請改用新的資料庫名稱，例如 -Database textbook_exchange_restore）。"
        }
        Write-Warning "-Force：刪除並重建資料庫 $Database"
        [void](Invoke-Query "DROP DATABASE ``$Database``")
    }
    [void](Invoke-Query "CREATE DATABASE IF NOT EXISTS ``$Database`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")

    Write-Host '匯入中…'
    $import = Invoke-Native $mysql @("--defaults-extra-file=$optFile", '--default-character-set=utf8mb4', $Database) -StdinFile $File
    if ($import.ExitCode -ne 0) { throw "匯入失敗（exit $($import.ExitCode)）：$($import.StdErr)" }
    if ($import.StdErr -ne '') { Write-Warning $import.StdErr }
    $importSeconds = $sw.Elapsed.TotalSeconds

    $after = Get-TableStats $Database
    $before = $null
    if ($CompareWith -ne '') { $before = Get-TableStats $CompareWith }

    Write-Host ''
    if ($null -eq $before) {
        Write-Output '| 資料表 | 筆數 | CHECKSUM |'
        Write-Output '|---|---:|---:|'
        foreach ($t in $after.Keys) { Write-Output ("| {0} | {1} | {2} |" -f $t, $after[$t].Rows, $after[$t].Checksum) }
    } else {
        Write-Output ("| 資料表 | {0} 筆數 | {1} 筆數 | {0} CHECKSUM | {1} CHECKSUM | 結果 |" -f $CompareWith, $Database)
        Write-Output '|---|---:|---:|---:|---:|---|'
        $all = @($before.Keys) + @($after.Keys) | Sort-Object -Unique
        $mismatch = 0
        foreach ($t in $all) {
            $b = $null; $a = $null
            if ($before.Contains($t)) { $b = $before[$t] }
            if ($after.Contains($t)) { $a = $after[$t] }
            $ok = ($null -ne $a) -and ($null -ne $b) -and ($a.Rows -eq $b.Rows) -and ($a.Checksum -eq $b.Checksum)
            if (-not $ok) { $mismatch++ }
            $br = '-'; $bc = '-'; $ar = '-'; $ac = '-'
            if ($null -ne $b) { $br = $b.Rows; $bc = $b.Checksum }
            if ($null -ne $a) { $ar = $a.Rows; $ac = $a.Checksum }
            Write-Output ("| {0} | {1} | {2} | {3} | {4} | {5} |" -f $t, $br, $ar, $bc, $ac, $(if ($ok) { '一致' } else { '不一致' }))
        }
        Write-Host ''
        if ($mismatch -eq 0) {
            Write-Host ("比對結果：{0} 張表的筆數與 CHECKSUM 全部一致" -f $all.Count)
        } else {
            Write-Host ("比對結果：{0} 張表不一致" -f $mismatch)
            $exitCode = 2
        }
    }
    $sw.Stop()
    $total = ($after.Values | ForEach-Object { $_.Rows } | Measure-Object -Sum).Sum
    if ($null -eq $total) { $total = 0 }
    $status = 'OK'
    if ($exitCode -ne 0) { $status = 'MISMATCH' }
    $compareNote = ''
    if ($CompareWith -ne '') { $compareNote = "compare=$CompareWith" }
    Write-History $HistoryDir ("{0}`tRESTORE`t{1}`t{2}`t{3}`ttables={4}`trows={5}`timport={6:N2}s`ttotal={7:N2}s`t{8}" -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'), $status, (Split-Path -Leaf $File), $Database, $after.Count, $total, $importSeconds, $sw.Elapsed.TotalSeconds, $compareNote)
    Write-Host ("還原完成：{0} 張表、共 {1} 筆；匯入耗時 {2:N2} 秒，含驗證共 {3:N2} 秒" -f $after.Count, $total, $importSeconds, $sw.Elapsed.TotalSeconds)
} catch {
    Write-History $HistoryDir ("{0}`tRESTORE`tFAILED`t{1}`t{2}`t{3}" -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'), (Split-Path -Leaf $File), $Database, $_.Exception.Message)
    Write-Error $_.Exception.Message -ErrorAction Continue
    $exitCode = 1
} finally {
    Remove-Item -LiteralPath $optFile -Force -ErrorAction SilentlyContinue
}
exit $exitCode
