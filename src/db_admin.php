<?php
declare(strict_types=1);

/** 開發／測試用的資料庫工具（不由 bootstrap 自動載入） */

function reset_database(string $name): void
{
    if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $name)) {
        throw new InvalidArgumentException('資料庫名稱只能包含英數字與底線');
    }
    $dsn = 'mysql:host=' . env('DB_HOST', '127.0.0.1') . ';port=' . env('DB_PORT', '3306') . ';charset=utf8mb4';
    $pdo = new PDO($dsn, env('DB_USER', 'root'), env('DB_PASS', ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("DROP DATABASE IF EXISTS `{$name}`");
    $pdo->exec("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo->exec("USE `{$name}`");
    foreach (split_sql_file(BASE_PATH . '/database/schema.sql') as $stmt) {
        $pdo->exec($stmt);
    }
}

/** 把 .sql 檔切成單一敘述（不支援預存程序；schema.sql 也沒有） */
function split_sql_file(string $file): array
{
    $sql = (string)file_get_contents($file);
    // 注意：一定要加 /u，否則 \R 會把 UTF-8 中文字裡的 0x85 位元組當成換行切斷
    $lines = array_filter(preg_split('/\r?\n/u', $sql) ?: [], fn($l) => !preg_match('/^[ \t]*--/u', $l));
    $parts = preg_split('/;[ \t\r]*(?:\n|$)/u', implode("\n", $lines)) ?: [];
    return array_values(array_filter(array_map('trim', $parts), fn($s) => $s !== ''));
}
