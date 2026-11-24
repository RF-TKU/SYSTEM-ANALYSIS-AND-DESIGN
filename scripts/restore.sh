#!/usr/bin/env bash
# 把 backup.sh / backup.ps1 產生的 .sql 備份匯入 MySQL（A9 備份還原演練）— restore.ps1 的 bash 版。
#
#   scripts/restore.sh --file 備份.sql [--database 目標資料庫] [--compare-with 來源資料庫] [--force]
#                      [--user root] [--host 127.0.0.1] [--port 3306] [--mysql-bin 資料夾] [--ask-password]
#
# - 目標資料庫不存在時自動建立（utf8mb4 / utf8mb4_unicode_ci），可還原到新的資料庫名稱做演練。
# - 目標資料庫已有資料表時必須加 --force：先刪除整個目標資料庫再重建，確保結果與備份完全一致。
# - 還原後列出每張表的實際筆數（COUNT(*)）與 CHECKSUM TABLE；--compare-with 會逐表比對，不一致時 exit 2。
# - 密碼不出現在命令列：連線資訊寫進暫存的 --defaults-extra-file（權限 600），結束時一定刪除。
# - 操作紀錄追加到 storage/backups/backup_history.log。
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="$(dirname "$SCRIPT_DIR")"

usage() { sed -n '2,11p' "$0" | sed 's/^# \{0,1\}//'; exit "${1:-0}"; }

FILE=''; ARG_DB=''; COMPARE=''; FORCE=0; ARG_USER=''; ARG_HOST=''; ARG_PORT=''; ARG_BIN=''; ASK=0
while [ $# -gt 0 ]; do
  case "$1" in
    --file|-f)         FILE="$2"; shift 2 ;;
    --database|-d)     ARG_DB="$2"; shift 2 ;;
    --compare-with|-c) COMPARE="$2"; shift 2 ;;
    --force)           FORCE=1; shift ;;
    --user|-u)         ARG_USER="$2"; shift 2 ;;
    --host)            ARG_HOST="$2"; shift 2 ;;
    --port|-P)         ARG_PORT="$2"; shift 2 ;;
    --mysql-bin)       ARG_BIN="$2"; shift 2 ;;
    --ask-password|-p) ASK=1; shift ;;
    --help|-h)         usage 0 ;;
    *) if [ -z "$FILE" ] && [ -f "$1" ]; then FILE="$1"; shift; else echo "未知的參數：$1" >&2; usage 1; fi ;;
  esac
done

# ------------------------------------------------------------------ 共用函式（backup.sh 內有相同的一份）

dotenv_get() {
  local file="$PROJECT_ROOT/.env" line v
  [ -f "$file" ] || return 0
  line="$(grep -E "^[[:space:]]*$1[[:space:]]*=" "$file" | tail -n 1 | tr -d '\r')" || true
  [ -n "$line" ] || return 0
  v="${line#*=}"
  v="$(printf '%s' "$v" | sed -E 's/^[[:space:]]+//; s/[[:space:]]+$//')"
  case "$v" in
    \"*\") v="${v#\"}"; v="${v%\"}" ;;
    \'*\') v="${v#\'}"; v="${v%\'}" ;;
    *) v="$(printf '%s' "$v" | sed -E 's/[[:space:]]+#.*$//')" ;;
  esac
  printf '%s' "$v"
}

setting() {
  if [ -n "$1" ]; then printf '%s' "$1"; return; fi
  local envv="${!2:-}"
  if [ -n "$envv" ]; then printf '%s' "$envv"; return; fi
  local dv; dv="$(dotenv_get "$2")"
  if [ -n "$dv" ]; then printf '%s' "$dv"; return; fi
  printf '%s' "$3"
}

find_bin() {
  local name="$1" dir
  local dirs=()
  if [ -n "$ARG_BIN" ]; then
    dirs=("$ARG_BIN")
  else
    [ -n "${MYSQL_BIN:-}" ] && dirs+=("$MYSQL_BIN")
    if command -v "$name" >/dev/null 2>&1; then command -v "$name"; return 0; fi
    for dir in /c/laragon/bin/mysql/*/bin /d/laragon/bin/mysql/*/bin; do [ -d "$dir" ] && dirs+=("$dir"); done
    dirs+=(/c/xampp/mysql/bin /d/xampp/mysql/bin /opt/lampp/bin /Applications/XAMPP/xamppfiles/bin)
  fi
  for dir in "${dirs[@]}"; do
    for exe in "$dir/$name" "$dir/$name.exe"; do
      if [ -f "$exe" ]; then printf '%s' "$exe"; return 0; fi
    done
  done
  echo "找不到 $name，請用 --mysql-bin 指定資料夾（例如 --mysql-bin /c/laragon/bin/mysql/mysql-8.0.30-winx64/bin）" >&2
  exit 1
}

native_path() {
  if command -v cygpath >/dev/null 2>&1; then cygpath -w "$1"; else printf '%s' "$1"; fi
}

opt_quote() {
  local s="${1//\\/\\\\}"
  case "$s" in *\"*) printf "'%s'" "$s" ;; *) printf '"%s"' "$s" ;; esac
}

OPT_FILE=''; TMP_A=''; TMP_B=''
cleanup() { rm -f ${OPT_FILE:+"$OPT_FILE"} ${TMP_A:+"$TMP_A"} ${TMP_B:+"$TMP_B"}; return 0; }
trap cleanup EXIT INT TERM

make_option_file() {
  local password
  if [ "$ASK" = 1 ]; then
    read -r -s -p 'MySQL 密碼：' password; echo >&2
  else
    password="$(setting '' DB_PASS '')"
  fi
  OPT_FILE="$(mktemp "${TMPDIR:-/tmp}/txdb.XXXXXX")"
  chmod 600 "$OPT_FILE"
  printf '[client]\nuser=%s\npassword=%s\nhost=%s\nport=%s\n' "$(opt_quote "$DB_USER")" "$(opt_quote "$password")" "$DB_HOST" "$DB_PORT" > "$OPT_FILE"
  unset password
}

sha256_of() {
  if command -v sha256sum >/dev/null 2>&1; then sha256sum "$1" | cut -d' ' -f1; else shasum -a 256 "$1" | cut -d' ' -f1; fi
}

now_ms() { local t; t="$(date +%s%3N 2>/dev/null)"; case "$t" in *[!0-9]*|"") echo $(( $(date +%s) * 1000 )) ;; *) echo "$t" ;; esac; }

history_line() {
  mkdir -p "$1"
  printf '%s\n' "$2" >> "$1/backup_history.log"
}

# ------------------------------------------------------------------ 還原

DB_NAME="$(setting "$ARG_DB" DB_NAME textbook_exchange)"
DB_USER="$(setting "$ARG_USER" DB_USER root)"
DB_HOST="$(setting "$ARG_HOST" DB_HOST 127.0.0.1)"
DB_PORT="$(setting "$ARG_PORT" DB_PORT 3306)"
HISTORY_DIR="$PROJECT_ROOT/storage/backups"
for n in "$DB_NAME" "$COMPARE"; do
  if [ -n "$n" ] && ! [[ "$n" =~ ^[A-Za-z0-9_]{1,64}$ ]]; then echo "資料庫名稱只能包含英數字與底線：$n" >&2; exit 1; fi
done
if ! [[ "$DB_PORT" =~ ^[0-9]+$ ]]; then echo "埠號格式錯誤：$DB_PORT" >&2; exit 1; fi
if [ -z "$FILE" ] || [ ! -f "$FILE" ]; then echo "請用 --file 指定存在的備份檔（目前：${FILE:-未指定}）" >&2; exit 1; fi
FILE="$(cd "$(dirname "$FILE")" && pwd)/$(basename "$FILE")"

MYSQL="$(find_bin mysql)"
echo "mysql　：$MYSQL"
echo "版本　 ：$("$MYSQL" --version)"
echo "備份檔 ：$FILE（$(wc -c < "$FILE" | tr -d ' ') bytes，SHA-256 $(sha256_of "$FILE")）"
echo "目標　 ：$DB_USER@$DB_HOST:$DB_PORT / $DB_NAME"

make_option_file
OPT_NATIVE="$(native_path "$OPT_FILE")"

q() { # q <SQL> [資料庫]：-N -B 輸出（以 tab 分隔）
  "$MYSQL" --defaults-extra-file="$OPT_NATIVE" --default-character-set=utf8mb4 -N -B -e "$1" ${2:+"$2"} | tr -d '\r'
}

fail() {
  history_line "$HISTORY_DIR" "$(date '+%Y-%m-%d %H:%M:%S')	RESTORE	FAILED	$(basename "$FILE")	$DB_NAME	$1"
  echo "$1" >&2
  exit 1
}

# table_stats <資料庫> <輸出檔>：每行「資料表<TAB>筆數<TAB>CHECKSUM」，依名稱排序
table_stats() {
  local db="$1" out="$2" tables t sql='' list=''
  tables="$(q "SELECT table_name FROM information_schema.tables WHERE table_schema = '$db' AND table_type = 'BASE TABLE' ORDER BY table_name")"
  : > "$out"
  [ -n "$tables" ] || return 0
  for t in $tables; do
    [[ "$t" =~ ^[A-Za-z0-9_]+$ ]] || fail "資料表名稱含有非預期字元：$t"
    sql="${sql:+$sql UNION ALL }SELECT '$t', COUNT(*) FROM \`$t\`"
    list="${list:+$list, }\`$t\`"
  done
  # 合併「筆數」與「CHECKSUM TABLE」兩份結果（CHECKSUM 的表名是 db.table）
  awk -F'\t' 'NR == FNR { sub(/^[^.]*\./, "", $1); sum[$1] = $2; next } { print $1 "\t" $2 "\t" sum[$1] }' \
    <(q "CHECKSUM TABLE $list" "$db") <(q "$sql" "$db") | LC_ALL=C sort > "$out"
}

t0="$(now_ms)"
existing="$(q "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$DB_NAME'")" || fail "無法連線到 MySQL"
if [ "$existing" -gt 0 ]; then
  if [ "$FORCE" != 1 ]; then
    fail "目標資料庫 $DB_NAME 已有 $existing 張資料表。還原會覆蓋整個資料庫；確定要執行請加 --force（演練時請改用新的資料庫名稱，例如 --database textbook_exchange_restore）。"
  fi
  echo "警告：--force，刪除並重建資料庫 $DB_NAME" >&2
  q "DROP DATABASE \`$DB_NAME\`" > /dev/null
fi
q "CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" > /dev/null

echo '匯入中…'
if ! "$MYSQL" --defaults-extra-file="$OPT_NATIVE" --default-character-set=utf8mb4 "$DB_NAME" < "$FILE"; then
  fail "匯入失敗"
fi
t1="$(now_ms)"

TMP_A="$(mktemp "${TMPDIR:-/tmp}/txstat.XXXXXX")"
TMP_B="$(mktemp "${TMPDIR:-/tmp}/txstat.XXXXXX")"
table_stats "$DB_NAME" "$TMP_A"
rc=0
echo
if [ -z "$COMPARE" ]; then
  echo '| 資料表 | 筆數 | CHECKSUM |'
  echo '|---|---:|---:|'
  awk -F'\t' '{ printf "| %s | %s | %s |\n", $1, $2, $3 }' "$TMP_A"
else
  table_stats "$COMPARE" "$TMP_B"
  echo "| 資料表 | $COMPARE 筆數 | $DB_NAME 筆數 | $COMPARE CHECKSUM | $DB_NAME CHECKSUM | 結果 |"
  echo '|---|---:|---:|---:|---:|---|'
  # join：-a 1 -a 2 讓只出現在單邊的表也列出（-e - 補空值）
  LC_ALL=C join -t "$(printf '\t')" -a 1 -a 2 -e - -o 0,1.2,2.2,1.3,2.3 "$TMP_B" "$TMP_A" > "$TMP_B.join"
  awk -F'\t' '{ ok = ($2 != "-" && $2 == $3 && $4 == $5); printf "| %s | %s | %s | %s | %s | %s |\n", $1, $2, $3, $4, $5, (ok ? "一致" : "不一致") }' "$TMP_B.join"
  bad="$(awk -F'\t' '{ if (!($2 != "-" && $2 == $3 && $4 == $5)) bad++ } END { print bad + 0 }' "$TMP_B.join")"
  rm -f "$TMP_B.join"
  echo
  total_tables="$(wc -l < "$TMP_A" | tr -d ' ')"
  if [ "$bad" -eq 0 ]; then
    echo "比對結果：$total_tables 張表的筆數與 CHECKSUM 全部一致"
  else
    echo "比對結果：$bad 張表不一致"
    rc=2
  fi
fi
t2="$(now_ms)"
tables="$(wc -l < "$TMP_A" | tr -d ' ')"
rows="$(awk -F'\t' '{ s += $2 } END { print s + 0 }' "$TMP_A")"
import_s="$(awk -v a="$t0" -v b="$t1" 'BEGIN { printf "%.2f", (b - a) / 1000 }')"
total_s="$(awk -v a="$t0" -v b="$t2" 'BEGIN { printf "%.2f", (b - a) / 1000 }')"
status=OK; [ "$rc" -eq 0 ] || status=MISMATCH
history_line "$HISTORY_DIR" "$(date '+%Y-%m-%d %H:%M:%S')	RESTORE	$status	$(basename "$FILE")	$DB_NAME	tables=$tables	rows=$rows	import=${import_s}s	total=${total_s}s	${COMPARE:+compare=$COMPARE}"
echo "還原完成：$tables 張表、共 $rows 筆；匯入耗時 $import_s 秒，含驗證共 $total_s 秒"
exit "$rc"
