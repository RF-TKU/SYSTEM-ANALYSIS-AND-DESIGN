<?php
declare(strict_types=1);
/**
 * G2 驗收工具：ISBN 批次自動帶入測試。
 *
 *   php scripts/isbn_batch_test.php <清單檔> [--no-cache] [--db=資料庫名稱]
 *
 * 清單檔：每行一個 ISBN（10 或 13 碼，可含連字號），# 之後為註解，空行略過。
 * 逐筆以 isbn_lookup（Google Books → Open Library）查詢，輸出 Markdown 表格與統計：
 *   「30 本中 N 本成功帶入（門檻 ≥ 10）」
 * 結果同時存到 storage/logs/isbn_test_<日期>.md。
 *
 * --no-cache：不讀 isbn_cache，每筆都重新查外部 API（查到的結果仍會更新快取）
 * --db=名稱 ：指定資料庫（預設依 .env）；資料庫連不上時自動改為不使用快取
 * 結束代碼：0 = 達到門檻，2 = 未達門檻，1 = 參數或檔案錯誤
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}

const ISBN_BATCH_THRESHOLD = 10;

$args = array_slice($argv, 1);
$noCache = in_array('--no-cache', $args, true);
$listFile = null;
foreach ($args as $a) {
    if (str_starts_with($a, '--db=')) {
        putenv('DB_NAME=' . substr($a, 5));
    } elseif (!str_starts_with($a, '--')) {
        $listFile = $a;
    }
}
if ($listFile === null) {
    fwrite(STDERR, "用法：php scripts/isbn_batch_test.php <清單檔> [--no-cache] [--db=資料庫名稱]\n");
    exit(1);
}

require __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/isbn.php';

$path = is_file($listFile) ? $listFile : project_path($listFile);
if (!is_file($path)) {
    fwrite(STDERR, "找不到清單檔：{$listFile}\n");
    exit(1);
}

// 資料庫（快取）是否可用
$dbOk = true;
try {
    db()->query('SELECT 1 FROM isbn_cache LIMIT 1');
} catch (Throwable $e) {
    $dbOk = false;
    fwrite(STDERR, "注意：無法使用資料庫快取（" . $e->getMessage() . "），改為直接查詢外部 API、不寫入快取。\n");
}
$useCache = $dbOk && !$noCache;

// 讀清單
$entries = [];
foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $lineNo => $line) {
    $line = preg_replace('/^\xEF\xBB\xBF/', '', $line) ?? $line; // 去除 UTF-8 BOM
    $comment = '';
    if (($pos = strpos($line, '#')) !== false) {
        $comment = trim(substr($line, $pos + 1));
        $line = substr($line, 0, $pos);
    }
    $raw = trim($line);
    if ($raw === '') {
        continue;
    }
    // 只取第一個欄位（允許「ISBN,備註」或「ISBN<tab>備註」）
    $raw = trim((string)preg_split('/[,\t]/', $raw)[0]);
    $entries[] = ['line' => $lineNo + 1, 'raw' => $raw, 'comment' => $comment];
}
if (!$entries) {
    fwrite(STDERR, "清單檔沒有任何 ISBN\n");
    exit(1);
}

$md = fn(?string $s): string => str_replace(['|', "\r", "\n"], ['\\|', ' ', ' '], trim((string)$s));

$rows = [];
$stats = ['total' => count($entries), 'valid' => 0, 'found' => 0, 'google' => 0, 'openlibrary' => 0, 'notfound' => 0, 'error' => 0, 'cover' => 0, 'review' => 0, 'cached' => 0];
$errorsSeen = [];
$started = microtime(true);

foreach ($entries as $i => $en) {
    $isbn = normalize_isbn($en['raw']);
    $row = ['no' => $i + 1, 'raw' => $en['raw'], 'isbn13' => $isbn, 'valid' => $isbn !== null, 'status' => 'invalid', 'book' => null, 'note' => '', 'comment' => $en['comment']];
    if ($isbn !== null) {
        $stats['valid']++;
        $r = isbn_lookup_detail($isbn, $useCache, $dbOk);
        $row['status'] = $r['status'];
        $row['book'] = $r['book'];
        if ($r['from_cache']) {
            $stats['cached']++;
            $row['note'] = '快取';
        }
        if ($r['book'] !== null) {
            $stats['found']++;
            $stats[$r['book']['source']] = ($stats[$r['book']['source']] ?? 0) + 1;
            if ($r['book']['cover_url']) {
                $stats['cover']++;
            }
            if (isbn_title_needs_review($isbn, $r['book']['title'])) {
                $stats['review']++;
                $row['note'] = trim($row['note'] . ' 書名為拼音，需人工修正');
            }
        } elseif ($r['status'] === 'error') {
            $stats['error']++;
            $row['note'] = trim($row['note'] . ' API 錯誤：' . implode('；', $r['errors']));
        } else {
            $stats['notfound']++;
        }
        foreach ($r['errors'] as $err) {
            $errorsSeen[$err] = ($errorsSeen[$err] ?? 0) + 1;
        }
        if (!$r['from_cache']) {
            usleep(300000); // 對免費 API 客氣一點
        }
    }
    $rows[] = $row;
    $label = $row['book'] ? '[帶入] ' . mb_strimwidth($row['book']['title'], 0, 50, '…') : ($row['valid'] ? ($row['status'] === 'error' ? '[API 錯誤]' : '[查無]') : '[格式錯誤]');
    fwrite(STDOUT, sprintf("[%2d/%d] %-18s %s\n", $i + 1, count($entries), $en['raw'], $label));
}

$elapsed = microtime(true) - $started;
$pass = $stats['found'] >= ISBN_BATCH_THRESHOLD;

// 產生 Markdown
$out = [];
$out[] = '# ISBN 自動帶入批次測試（G2）';
$out[] = '';
$out[] = '- 執行時間：' . date('Y-m-d H:i:s') . '（耗時 ' . number_format($elapsed, 1) . ' 秒）';
$out[] = '- 清單檔：`' . $md(basename($path)) . '`';
$out[] = '- 查詢順序：Google Books → Open Library（免費、免金鑰端點）';
$out[] = '- 快取：' . ($useCache ? '使用 isbn_cache（標示「快取」者為先前查過的結果）' : ($dbOk ? '--no-cache（每筆都重新查外部 API）' : '資料庫不可用，未使用快取'));
$out[] = '';
$out[] = '## 結果';
$out[] = '';
$out[] = sprintf('**%d 本中 %d 本成功帶入（門檻 ≥ %d）：%s**', $stats['total'], $stats['found'], ISBN_BATCH_THRESHOLD, $pass ? '達成' : '未達成');
$out[] = '';
$out[] = '| 項目 | 數量 |';
$out[] = '|---|---|';
$out[] = '| 清單筆數 | ' . $stats['total'] . ' |';
$out[] = '| ISBN 格式正確 | ' . $stats['valid'] . ' |';
$out[] = '| 成功帶入 | ' . $stats['found'] . '（Google Books ' . $stats['google'] . '、Open Library ' . $stats['openlibrary'] . '） |';
$out[] = '| 有封面 | ' . $stats['cover'] . ' |';
$out[] = '| 查無資料 | ' . $stats['notfound'] . ' |';
$out[] = '| API 錯誤（中斷、額度用完） | ' . $stats['error'] . ' |';
$out[] = '| 中文書但書名為拼音（需賣家修正） | ' . $stats['review'] . ' |';
$out[] = '';
if ($errorsSeen) {
    $out[] = '外部 API 錯誤紀錄（查詢仍會改由下一個來源取得）：';
    $out[] = '';
    foreach ($errorsSeen as $err => $n) {
        $out[] = '- ' . $md($err) . '：' . $n . ' 次';
    }
    $out[] = '';
}
$out[] = '## 明細';
$out[] = '';
$out[] = '| # | ISBN（輸入） | 格式 | ISBN-13 | 帶入 | 來源 | 書名 | 作者 | 封面 | 備註 |';
$out[] = '|---|---|---|---|---|---|---|---|---|---|';
foreach ($rows as $r) {
    $b = $r['book'];
    $out[] = '| ' . implode(' | ', [
        $r['no'],
        $md($r['raw']),
        $r['valid'] ? '正確' : '錯誤',
        $r['isbn13'] ?? '—',
        $b ? '是' : '否',
        $b ? isbn_source_label($b['source']) : ($r['status'] === 'error' ? 'API 錯誤' : ($r['valid'] ? '查無' : '—')),
        $b ? $md(mb_strimwidth($b['title'], 0, 80, '…')) : '',
        $b ? $md(mb_strimwidth($b['authors'], 0, 60, '…')) : '',
        $b ? ($b['cover_url'] ? '有' : '無') : '',
        $md(trim($r['note'] . ($r['comment'] !== '' ? '（清單註記：' . $r['comment'] . '）' : ''))),
    ]) . ' |';
}
$out[] = '';
$out[] = '> 說明：「成功帶入」指至少取得書名；作者、封面可能缺漏。書目資料可能有誤（封面、版次、拼音書名），上架時賣家須確認版次並可手動修正，商品頁會標示書目來源。';
$markdown = implode("\n", $out) . "\n";

$dir = BASE_PATH . '/storage/logs';
if (!is_dir($dir)) {
    @mkdir($dir, 0775, true);
}
$file = $dir . '/isbn_test_' . date('Y-m-d') . '.md';
file_put_contents($file, $markdown);

fwrite(STDOUT, "\n" . $markdown);
fwrite(STDOUT, "\n已存到 " . $file . "\n");
exit($pass ? 0 : 2);
