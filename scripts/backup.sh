#!/usr/bin/env bash
# 以 mysqldump 備份網站資料庫（A9 備份還原演練）— backup.ps1 的 bash 版（Linux、macOS、Git Bash 皆可）。
#
#   scripts/backup.sh [--database 名稱] [--user root] [--host 127.0.0.1] [--port 3306]
#                     [--mysql-bin 資料夾] [--out-dir storage/backups] [--ask-password]
#
# - 匯出成 <資料庫>_<yyyyMMdd_HHmmss>.sql：
#     mysqldump --single-transaction --routines --triggers --default-character-set=utf8mb4 --no-tablespaces
# - 密碼不出現在命令列：連線資訊寫進暫存的 --defaults-extra-file（權限 600），結束時一定刪除。
# - 設定來源（優先順序）：參數 > 環境變數（DB_NAME、DB_USER、DB_HOST、DB_PORT、DB_PASS）> 專案根目錄 .env > 預設值。
# - 每次執行在輸出資料夾的 backup_history.log 追加一行操作紀錄。
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="$(dirname "$SCRIPT_DIR")"

usage() { sed -n '2,12p' "$0" | sed 's/^# \{0,1\}//'; exit "${1:-0}"; }

ARG_DB=''; ARG_USER=''; ARG_HOST=''; ARG_PORT=''; ARG_BIN=''; OUT_DIR=''; ASK=0
while [ $# -gt 0 ]; do
  case "$1" in
    --database|-d) ARG_DB="$2"; shift 2 ;;
    --user|-u)     ARG_USER="$2"; shift 2 ;;
    --host)        ARG_HOST="$2"; shift 2 ;;
    --port|-P)     ARG_PORT="$2"; shift 2 ;;
    --mysql-bin)   ARG_BIN="$2"; shift 2 ;;
    --out-dir|-o)  OUT_DIR="$2"; shift 2 ;;
    --ask-password|-p) ASK=1; shift ;;
    --help|-h)     usage 0 ;;
    *) echo "未知的參數：$1" >&2; usage 1 ;;
  esac
done

# ------------------------------------------------------------------ 共用函式（restore.sh 內有相同的一份）

# 讀 .env 的值（與 src/config.php 相同規則：略過註解、去掉行尾註解與外層引號）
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

# setting <參數值> <名稱> <預設值>
setting() {
  if [ -n "$1" ]; then printf '%s' "$1"; return; fi
  local envv="${!2:-}"
  if [ -n "$envv" ]; then printf '%s' "$envv"; return; fi
  local dv; dv="$(dotenv_get "$2")"
  if [ -n "$dv" ]; then printf '%s' "$dv"; return; fi
  printf '%s' "$3"
}

# find_bin <程式名稱>：--mysql-bin > $MYSQL_BIN > PATH > Laragon / XAMPP 常見路徑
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

# Windows 版的 mysql.exe 看不懂 /tmp/... 這種路徑，有 cygpath（Git Bash）時轉成 Windows 路徑
native_path() {
  if command -v cygpath >/dev/null 2>&1; then cygpath -w "$1"; else printf '%s' "$1"; fi
}

# 選項檔的值：反斜線要跳脫；含雙引號時改用單引號包住
opt_quote() {
  local s="${1//\\/\\\\}"
  case "$s" in *\"*) printf "'%s'" "$s" ;; *) printf '"%s"' "$s" ;; esac
}

OPT_FILE=''
cleanup() { [ -n "$OPT_FILE" ] && rm -f "$OPT_FILE" "$OPT_FILE.err"; return 0; }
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

# ------------------------------------------------------------------ 備份

DB_NAME="$(setting "$ARG_DB" DB_NAME textbook_exchange)"
DB_USER="$(setting "$ARG_USER" DB_USER root)"
DB_HOST="$(setting "$ARG_HOST" DB_HOST 127.0.0.1)"
DB_PORT="$(setting "$ARG_PORT" DB_PORT 3306)"
[ -n "$OUT_DIR" ] || OUT_DIR="$PROJECT_ROOT/storage/backups"
if ! [[ "$DB_NAME" =~ ^[A-Za-z0-9_]{1,64}$ ]]; then echo "資料庫名稱只能包含英數字與底線：$DB_NAME" >&2; exit 1; fi
if ! [[ "$DB_PORT" =~ ^[0-9]+$ ]]; then echo "埠號格式錯誤：$DB_PORT" >&2; exit 1; fi

DUMP="$(find_bin mysqldump)"
mkdir -p "$OUT_DIR"
OUT_DIR="$(cd "$OUT_DIR" && pwd)"
OUT_FILE="$OUT_DIR/${DB_NAME}_$(date +%Y%m%d_%H%M%S).sql"

echo "mysqldump：$DUMP"
echo "版本　　　：$("$DUMP" --version)"
echo "來源　　　：$DB_USER@$DB_HOST:$DB_PORT / $DB_NAME"
echo "輸出　　　：$OUT_FILE"

make_option_file
t0="$(now_ms)"
set +e
"$DUMP" --defaults-extra-file="$(native_path "$OPT_FILE")" \
  --single-transaction --routines --triggers \
  --default-character-set=utf8mb4 --no-tablespaces \
  "$DB_NAME" > "$OUT_FILE" 2> "$OPT_FILE.err"
rc=$?
set -e
t1="$(now_ms)"
errtext="$(cat "$OPT_FILE.err" 2>/dev/null || true)"; rm -f "$OPT_FILE.err"
cleanup; OPT_FILE=''
secs="$(awk -v a="$t0" -v b="$t1" 'BEGIN { printf "%.2f", (b - a) / 1000 }')"

if [ "$rc" -ne 0 ]; then
  rm -f "$OUT_FILE"
  history_line "$OUT_DIR" "$(date '+%Y-%m-%d %H:%M:%S')	BACKUP	FAILED	$DB_NAME	exit=$rc	$errtext"
  echo "mysqldump 失敗（exit $rc）：$errtext" >&2
  exit 1
fi
[ -z "$errtext" ] || echo "警告：$errtext" >&2
if ! tail -c 512 "$OUT_FILE" | grep -q 'Dump completed'; then
  echo "備份檔結尾沒有「Dump completed」，檔案可能不完整：$OUT_FILE" >&2
  exit 1
fi

size="$(wc -c < "$OUT_FILE" | tr -d ' ')"
hash="$(sha256_of "$OUT_FILE")"
tables="$(grep -c '^CREATE TABLE ' "$OUT_FILE" || true)"
history_line "$OUT_DIR" "$(date '+%Y-%m-%d %H:%M:%S')	BACKUP	OK	$DB_NAME	$(basename "$OUT_FILE")	$size bytes	sha256=$hash	${secs}s"

echo
echo "備份完成：$OUT_FILE"
echo "資料表　：$tables 張；大小 $size bytes；耗時 $secs 秒"
echo "SHA-256 ：$hash"
echo "還原演練：scripts/restore.sh --file \"$OUT_FILE\" --database ${DB_NAME}_restore --compare-with $DB_NAME"
