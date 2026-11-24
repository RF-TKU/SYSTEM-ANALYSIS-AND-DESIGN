<?php
declare(strict_types=1);

/**
 * 資料庫存取：一律使用 PDO 預處理語句（B1、A9）。
 * 不要把使用者輸入串進 SQL 字串；需要動態欄位或排序時，用白名單對照。
 */
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $host = env('DB_HOST', '127.0.0.1');
    $port = env('DB_PORT', '3306');
    $name = env('DB_NAME', 'textbook_exchange');
    $dsn = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";
    $pdo = new PDO($dsn, env('DB_USER', 'root'), env('DB_PASS', ''), [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_STRINGIFY_FETCHES  => false,
    ]);
    $pdo->exec("SET time_zone = '+08:00'");
    return $pdo;
}

/** 依值的型別綁定參數（int 會以 PARAM_INT 綁定，LIMIT/OFFSET 可直接傳 int） */
function db_stmt(string $sql, array $params = []): PDOStatement
{
    $stmt = db()->prepare($sql);
    foreach ($params as $key => $value) {
        $param = is_int($key) ? $key + 1 : (str_starts_with((string)$key, ':') ? $key : ':' . $key);
        $type = match (true) {
            is_int($value)  => PDO::PARAM_INT,
            is_bool($value) => PDO::PARAM_INT,
            $value === null => PDO::PARAM_NULL,
            default         => PDO::PARAM_STR,
        };
        $stmt->bindValue($param, is_bool($value) ? (int)$value : $value, $type);
    }
    $stmt->execute();
    return $stmt;
}

/** 取一列，查無資料回傳 null */
function db_one(string $sql, array $params = []): ?array
{
    $row = db_stmt($sql, $params)->fetch();
    return $row === false ? null : $row;
}

/** 取多列 */
function db_all(string $sql, array $params = []): array
{
    return db_stmt($sql, $params)->fetchAll();
}

/** 取單一值 */
function db_value(string $sql, array $params = []): mixed
{
    $v = db_stmt($sql, $params)->fetchColumn();
    return $v === false ? null : $v;
}

/** 執行 INSERT/UPDATE/DELETE，回傳影響列數 */
function db_exec(string $sql, array $params = []): int
{
    return db_stmt($sql, $params)->rowCount();
}

/** 執行 INSERT，回傳新 id */
function db_insert(string $sql, array $params = []): int
{
    db_stmt($sql, $params);
    return (int)db()->lastInsertId();
}

/** 交易包裝：callback 丟出例外時自動 rollback */
function db_transaction(callable $fn): mixed
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $result = $fn($pdo);
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
