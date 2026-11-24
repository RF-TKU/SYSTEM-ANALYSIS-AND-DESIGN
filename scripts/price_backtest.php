<?php
declare(strict_types=1);
/**
 * G3 價格建議回測（驗收工具）。
 *
 *   php scripts/price_backtest.php [--db=名稱] [--n=20] [--source=simulated|order|imported|all] [--sweep]
 *
 * 時間序回測：從 price_records 選「最近 N 筆」成交紀錄（只選該筆成交前 2 年內已有 ≥ 5 筆紀錄的 ISBN，
 * 也就是會走 history 方法的情境），每一筆只用「該筆成交時間之前」的其他紀錄計算建議區間
 * （src/price.php 的 price_suggest_from_records，與上架時呼叫的 price_suggest 同一套演算法），
 * 檢查實際成交價是否落在區間內，並檢查區間寬度是否 ≤ 中位數 ±15%。
 *
 * --source  回測對象與訓練資料的來源（預設 simulated：本專案不試辦，以模擬資料驗證，見部署決策 #3、待決 #1）
 * --sweep   另外比較幾組區間參數：以「較早的紀錄」（不含最近 N 筆）調參，最近 N 筆當保留測試集
 *
 * 輸出：storage/logs/price_backtest_<日期>.md 與 .csv（同一天重跑會覆寫），並把報告印到畫面。
 * 結束代碼：0 = 通過較嚴格的門檻（20 筆中 ≥ 12 筆）；2 = 未通過。
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}

$opts = getopt('', ['db:', 'n:', 'source:', 'sweep']);
if (isset($opts['db'])) {
    putenv('DB_NAME=' . $opts['db']);
}
require __DIR__ . '/../src/bootstrap.php';

const BT_SOURCES = ['simulated', 'order', 'imported', 'all'];
const BT_SWEEP = [
    'IQR ×1.0'      => ['q_low' => 0.25, 'q_high' => 0.75, 'expand' => 1.0],
    'IQR ×1.5'      => ['q_low' => 0.25, 'q_high' => 0.75, 'expand' => 1.5],
    'IQR ×2.0'      => ['q_low' => 0.25, 'q_high' => 0.75, 'expand' => 2.0],
    'P10–P90 ×1.0'  => ['q_low' => 0.10, 'q_high' => 0.90, 'expand' => 1.0],
    'P10–P90 ×1.5'  => ['q_low' => 0.10, 'q_high' => 0.90, 'expand' => 1.5],
    'P10–P90 ×2.0'  => ['q_low' => 0.10, 'q_high' => 0.90, 'expand' => 2.0],
    '固定 ±15%'     => ['min_spread' => 0.15],
];

$n = max(1, (int)($opts['n'] ?? 20));
$source = (string)($opts['source'] ?? 'simulated');
if (!in_array($source, BT_SOURCES, true)) {
    fwrite(STDERR, '--source 只能是 ' . implode('、', BT_SOURCES) . PHP_EOL);
    exit(1);
}
$dbName = (string)env('DB_NAME', 'textbook_exchange');

// ---------------------------------------------------------------- 載入資料
$sql = 'SELECT pr.id, pr.isbn13, pr.price, pr.condition_grade, pr.source, pr.sold_at, COALESCE(ic.title, \'\') AS title
          FROM price_records pr LEFT JOIN isbn_cache ic ON ic.isbn13 = pr.isbn13';
$records = $source === 'all'
    ? db_all($sql . ' ORDER BY pr.sold_at, pr.id')
    : db_all($sql . ' WHERE pr.source = ? ORDER BY pr.sold_at, pr.id', [$source]);
$byIsbn = [];
foreach ($records as $r) {
    $byIsbn[$r['isbn13']][] = $r;
}
$sourceCounts = db_all('SELECT source, COUNT(*) AS c, COUNT(DISTINCT isbn13) AS isbns FROM price_records GROUP BY source ORDER BY source');

// 由新到舊找出「可回測」的紀錄：有書況、且成交前 2 年內已有 ≥ 5 筆其他紀錄
$eligible = [];
$skippedNoCondition = 0;
$skippedFewHistory = 0;
foreach (array_reverse($records) as $r) {
    if ($r['condition_grade'] === null) {
        $skippedNoCondition++;
        continue;
    }
    $history = price_window($byIsbn[$r['isbn13']], (string)$r['sold_at'], (int)$r['id']);
    if (count($history) < PRICE_MIN_HISTORY) {
        $skippedFewHistory++;
        continue;
    }
    $eligible[] = ['record' => $r, 'history' => $history];
}
$testSet = array_slice($eligible, 0, $n);       // 最近 N 筆
$tuneSet = array_slice($eligible, $n);          // 更早的紀錄（調參用）

/** 對一組紀錄計算建議並統計 */
function bt_evaluate(array $set, array $params = []): array
{
    $rows = [];
    $hits = 0;
    $widthOk = 0;
    $halfWidth = 0.0;
    $absErr = 0.0;
    foreach ($set as $item) {
        $r = $item['record'];
        $s = price_suggest_from_records($item['history'], (string)$r['condition_grade'], null, $params);
        $price = (int)$r['price'];
        $hit = $s['low'] !== null && $price >= $s['low'] && $price <= $s['high'];
        $ok = price_range_within_limit($s);
        $hits += $hit ? 1 : 0;
        $widthOk += $ok ? 1 : 0;
        if ($s['median']) {
            $halfWidth += ($s['high'] - $s['low']) / 2 / $s['median'];
            $absErr += abs($price - $s['median']) / $s['median'];
        }
        $rows[] = ['record' => $r, 'suggestion' => $s, 'hit' => $hit, 'width_ok' => $ok];
    }
    $count = count($set);
    return [
        'rows' => $rows, 'count' => $count, 'hits' => $hits, 'width_ok' => $widthOk,
        'rate' => $count ? $hits / $count : 0.0,
        'avg_half_width' => $count ? $halfWidth / $count : 0.0,
        'mape' => $count ? $absErr / $count : 0.0,
    ];
}

function bt_pct(float $v, int $digits = 1): string
{
    return number_format($v * 100, $digits) . '%';
}

function bt_md(string $s): string
{
    return str_replace(['|', "\n", "\r"], ['\\|', ' ', ' '], $s);
}

$result = bt_evaluate($testSet);
$latest10 = array_slice($result['rows'], 0, 10);
$latest20 = array_slice($result['rows'], 0, 20);
$hits10 = count(array_filter($latest10, fn($row) => $row['hit']));
$hits20 = count(array_filter($latest20, fn($row) => $row['hit']));
$passA = count($latest10) >= 10 && $hits10 >= 6;
$passB = count($latest20) >= 20 && $hits20 >= 12;
$allWidthOk = $result['count'] > 0 && $result['width_ok'] === $result['count'];
$verdict = $passB && $allWidthOk;

$sweep = [];
if (isset($opts['sweep'])) {
    foreach (BT_SWEEP as $name => $params) {
        $sweep[$name] = ['tune' => bt_evaluate($tuneSet, $params), 'test' => bt_evaluate($testSet, $params), 'params' => $params];
    }
}

// ---------------------------------------------------------------- 產生報告
$generatedAt = date('Y-m-d H:i:s');
$isSimulated = $source === 'simulated';
$p = PRICE_DEFAULT_PARAMS;
$md = [];
$md[] = '# G3 價格建議回測報告';
$md[] = '';
if ($isSimulated) {
    $md[] = '> **以模擬資料驗證（price_records.source = simulated）**。本專案不試辦、不開放真實使用者（部署決策 #3），沒有真實成交紀錄，'
        . '依待決事項 #1 採方案 (b)：以 database/seed.php 產生的模擬成交紀錄驗證。結果只代表演算法在模擬資料上的表現，不代表真實市場。';
} else {
    $md[] = "> 回測資料來源：price_records.source = {$source}" . ($source === 'all' ? '（含模擬資料，請在報告中標明）' : '') . '。';
}
$md[] = '';
$md[] = "- 產生時間：{$generatedAt}";
$md[] = "- 資料庫：{$dbName}";
$md[] = '- 成交紀錄組成：' . implode('、', array_map(fn($c) => "{$c['source']} {$c['c']} 筆（{$c['isbns']} 個 ISBN）", $sourceCounts));
$md[] = "- 回測對象：source = {$source} 中最近 {$result['count']} 筆可回測的成交（要求 {$n} 筆）；可回測 = 有記錄書況，且成交前 2 年內同 ISBN 已有 ≥ " . PRICE_MIN_HISTORY . ' 筆紀錄';
$md[] = '- 不列入回測的紀錄（全部 ' . count($records) . " 筆中）：沒有書況 {$skippedNoCondition} 筆、成交前歷史不足 " . PRICE_MIN_HISTORY . " 筆 {$skippedFewHistory} 筆";
$md[] = '- 方法：時間序回測，每一筆只用「該筆成交時間之前」的紀錄（不含該筆本身）計算建議區間，再檢查實際成交價是否落在區間內';
$md[] = '- 演算法：src/price.php `price_suggest_from_records()`（與上架時的 `price_suggest()` 相同）；近 ' . PRICE_LOOKBACK_DAYS . ' 天紀錄、依書況係數換算'
    . '（new ' . PRICE_CONDITION_FACTORS['new'] . '、like_new ' . PRICE_CONDITION_FACTORS['like_new'] . '、good ' . PRICE_CONDITION_FACTORS['good']
    . '、fair ' . PRICE_CONDITION_FACTORS['fair'] . '、poor ' . PRICE_CONDITION_FACTORS['poor'] . '）、以中位數為中心，'
    . "上下界 = P" . (int)round($p['q_low'] * 100) . '／P' . (int)round($p['q_high'] * 100) . " 與中位數的距離 × {$p['expand']}，夾在中位數 ±" . (int)round(PRICE_MAX_SPREAD * 100) . '%（至少 ±' . (int)round($p['min_spread'] * 100) . '%），取整到 10 元';
$md[] = '';
$md[] = '## 結果統計';
$md[] = '';
$md[] = '| 項目 | 結果 |';
$md[] = '|---|---|';
$md[] = "| 命中（實際成交價落在建議區間內） | **{$result['hits']} / {$result['count']}**（命中率 " . bt_pct($result['rate']) . '） |';
$md[] = "| 區間寬度 ≤ 中位數 ±15% | {$result['width_ok']} / {$result['count']}" . ($allWidthOk ? '（全部符合）' : '（有不符合者）') . ' |';
$md[] = '| 平均區間半寬（相對中位數） | ±' . bt_pct($result['avg_half_width']) . ' |';
$md[] = '| 中位數的平均絕對百分比誤差（MAPE） | ' . bt_pct($result['mape']) . ' |';
$md[] = '| 門檻 A（章程目標欄：至少 10 筆、≥ 6 筆命中） | 最近 10 筆命中 ' . $hits10 . ' / ' . count($latest10) . ' → ' . ($passA ? '**通過**' : '**未通過**') . ' |';
$md[] = '| 門檻 B（章程衡量方式欄：20 筆中 ≥ 12 筆命中） | 最近 20 筆命中 ' . $hits20 . ' / ' . count($latest20) . ' → ' . ($passB ? '**通過**' : '**未通過**') . ' |';
$md[] = '| **G3 判定**（兩處門檻不一致，採較嚴格的門檻 B，且區間寬度須全部符合） | ' . ($verdict ? '**通過**' : '**未通過**') . ' |';
$md[] = '';
$md[] = '## 明細（由新到舊）';
$md[] = '';
$md[] = '| # | 成交時間 | ISBN | 書名 | 書況 | 實際成交價 | 建議區間 | 中位數 | 方法 | 樣本數 | 是否命中 | 寬度 ≤ ±15% |';
$md[] = '|---|---|---|---|---|---|---|---|---|---|---|---|';
$csv = [['#', '成交時間', 'ISBN', '書名', '書況', '來源', '實際成交價', '建議下限', '建議上限', '中位數', '方法', '樣本數', '是否命中', '寬度≤±15%']];
foreach ($result['rows'] as $i => $row) {
    $r = $row['record'];
    $s = $row['suggestion'];
    $md[] = '| ' . ($i + 1) . ' | ' . substr((string)$r['sold_at'], 0, 16) . ' | ' . $r['isbn13'] . ' | ' . bt_md(str_limit($r['title'], 18)) . ' | '
        . label(CONDITION_LABELS, $r['condition_grade']) . ' | ' . $r['price'] . ' | ' . $s['low'] . '–' . $s['high'] . ' | ' . $s['median'] . ' | '
        . $s['method'] . ' | ' . $s['sample_size'] . ' | ' . ($row['hit'] ? '是' : '**否**') . ' | ' . ($row['width_ok'] ? '是' : '**否**') . ' |';
    $csv[] = [$i + 1, $r['sold_at'], $r['isbn13'], $r['title'], $r['condition_grade'], $r['source'], $r['price'], $s['low'], $s['high'], $s['median'],
              $s['method'], $s['sample_size'], $row['hit'] ? '是' : '否', $row['width_ok'] ? '是' : '否'];
}
if (!$result['rows']) {
    $md[] = '| — | 沒有可回測的紀錄（請先執行 php scripts/reset_db.php --seed） | | | | | | | | | | |';
}

if ($sweep) {
    $md[] = '';
    $md[] = '## 參數比較（--sweep）';
    $md[] = '';
    $md[] = '以「較早的紀錄」' . count($tuneSet) . ' 筆（不含最近 ' . $result['count'] . ' 筆）比較不同區間參數；最近 ' . $result['count'] . ' 筆為保留測試集，只用來確認，不用來挑參數。'
        . '所有參數都受「中位數 ±15%」上限限制；區間越寬命中率越高但資訊越少。預設採調參集命中率最高的「依資料分布」設定；'
        . '「固定 ±15%」不反映資料分散程度，只列為上限參考。';
    $md[] = '';
    $md[] = '| 參數 | 調參集命中率 | 調參集平均半寬 | 測試集命中 | 測試集平均半寬 |';
    $md[] = '|---|---|---|---|---|';
    foreach ($sweep as $name => $sw) {
        $isDefault = !array_diff_assoc(array_merge(PRICE_DEFAULT_PARAMS, $sw['params']), PRICE_DEFAULT_PARAMS);
        $md[] = '| ' . $name . ($isDefault ? '（目前預設）' : '') . ' | ' . bt_pct($sw['tune']['rate']) . "（{$sw['tune']['hits']}/{$sw['tune']['count']}）"
            . ' | ±' . bt_pct($sw['tune']['avg_half_width']) . ' | ' . "{$sw['test']['hits']}/{$sw['test']['count']}" . ' | ±' . bt_pct($sw['test']['avg_half_width']) . ' |';
    }
}

$md[] = '';
$md[] = '## 說明與限制';
$md[] = '';
$md[] = '- 模擬成交價 = 原價 × 書況行情係數 × 每本書的需求係數（0.85–1.10）× 三角分布雜訊（±15%），約 5% 為 ±18–30% 的極端值、約 5% 未記錄書況（詳見 database/seed.php）。'
    . '模擬用的書況係數刻意與估算用的係數略有差異，演算法也不會讀取模擬時的基準價或係數。';
$md[] = '- 使用固定亂數種子（mt_srand(20261124)），重新執行 seed 與回測可得到相同結果（時間以執行當天往回推算）。';
$md[] = '- 回測只涵蓋 history 方法（樣本 ≥ 5）；樣本不足 5 筆時系統改用「規則估算」並在介面標示，該情境沒有足夠資料可回測。';
$md[] = '- 真實上線後，訂單完成時會寫入 source = order 的成交紀錄，可用 `--source=order` 或 `--source=all` 重新回測。';
$md[] = '';
$markdown = implode(PHP_EOL, $md) . PHP_EOL;

$dir = BASE_PATH . '/storage/logs';
if (!is_dir($dir)) {
    @mkdir($dir, 0775, true);
}
$base = $dir . '/price_backtest_' . date('Y-m-d');
file_put_contents($base . '.md', $markdown);
$fh = fopen($base . '.csv', 'wb');
fwrite($fh, "\xEF\xBB\xBF"); // UTF-8 BOM，讓 Excel 正確顯示中文
foreach ($csv as $line) {
    fputcsv($fh, $line, ',', '"', '');
}
fclose($fh);

echo $markdown;
echo PHP_EOL . '報告已存到 storage/logs/' . basename($base) . '.md 與 .csv' . PHP_EOL;
echo sprintf('命中 %d/%d（%s）｜門檻 A（10/6）%s｜門檻 B（20/12）%s｜G3 判定：%s%s',
    $result['hits'], $result['count'], bt_pct($result['rate']), $passA ? '通過' : '未通過', $passB ? '通過' : '未通過',
    $verdict ? '通過' : '未通過', $isSimulated ? '（以模擬資料驗證）' : '') . PHP_EOL;
exit($verdict ? 0 : 2);
