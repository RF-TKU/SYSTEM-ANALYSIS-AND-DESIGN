<?php
declare(strict_types=1);

/**
 * 價格建議（G3）— 跨模組介面，由 notes-price 模組維護。
 *
 * price_suggest(string $isbn13, string $condition, ?int $originalPrice): array{
 *   low: ?int, high: ?int, median: ?int,
 *   method: 'history'|'rule'|'none',
 *   sample_size: int,
 *   label: string            // 例如「依 8 筆歷史成交估算…」或「規則估算（歷史資料不足 5 筆）…」
 * }
 *
 * 演算法（章程 G3：區間寬度不超過中位數 ±15%；歷史資料不足 5 筆須標示「規則估算」）：
 *   1. 取該 ISBN 近 2 年的成交紀錄（price_records，所有 source）。
 *   2. 依書況係數把每筆價格換算成目標書況：價格 × 係數(目標) ÷ 係數(該筆)；該筆沒有書況則不換算。
 *   3. 樣本 ≥ 5（history）：以換算後的中位數 m 為中心，上下界取「分位數與中位數的距離 × 放大倍數」，
 *      再夾在 m×(1−15%)～m×(1+15%) 之內（至少 ±5%，避免樣本太集中時區間縮成一個點）。
 *   4. 樣本 < 5（rule）：有原價 → 原價 × 書況係數；沒原價但有 1–4 筆 → 以其中位數為基準；區間 ±15%。
 *   5. 完全沒資料又沒原價（none）：low/high/median 為 null，提示輸入原價。
 *   金額一律取整到 10 元，並保證 low ≤ median ≤ high、low ≥ median×0.85、high ≤ median×1.15。
 *
 * 參數以 scripts/price_backtest.php --sweep 回測調整（較早的紀錄調參、最近 N 筆當保留測試集）。
 */

/** 書況係數（相對新書原價的比例；用於規則估算與不同書況之間的換算） */
const PRICE_CONDITION_FACTORS = [
    'new'      => 0.80,
    'like_new' => 0.70,
    'good'     => 0.60,
    'fair'     => 0.45,
    'poor'     => 0.35,
];

/** 歷史成交至少幾筆才採用 history 方法（章程：不足 5 筆須標示規則估算） */
const PRICE_MIN_HISTORY = 5;

/** 只採用近幾天的成交紀錄（2 年） */
const PRICE_LOOKBACK_DAYS = 730;

/** 區間寬度上限：中位數 ±15%（章程 G3） */
const PRICE_MAX_SPREAD = 0.15;

/**
 * history 方法的預設參數（經回測調整，見 scripts/price_backtest.php --sweep；以較早的紀錄調參、最近 20 筆為保留測試集）：
 *   q_low / q_high  取換算後價格的第 10、90 百分位數
 *   expand          與中位數的距離再放大 2 倍（5–15 筆的小樣本，分位數會低估實際分散程度）
 *   min_spread      區間至少為中位數 ±5%
 * 資料越集中區間越窄；分散時由 ±15% 上限封頂。固定 ±15% 命中率略高，但不反映資料分布，因此不採用。
 */
const PRICE_DEFAULT_PARAMS = [
    'q_low'      => 0.10,
    'q_high'     => 0.90,
    'expand'     => 2.0,
    'min_spread' => 0.05,
];

function price_suggest(string $isbn13, string $condition, ?int $originalPrice = null): array
{
    return price_suggest_from_records(price_history($isbn13), $condition, $originalPrice);
}

/** 取某 ISBN 近 2 年的成交紀錄（所有來源），依成交時間排序 */
function price_history(string $isbn13): array
{
    return db_all(
        'SELECT id, isbn13, price, condition_grade, source, sold_at FROM price_records
          WHERE isbn13 = ? AND sold_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
          ORDER BY sold_at, id',
        [$isbn13, PRICE_LOOKBACK_DAYS]
    );
}

/**
 * 回測用：從記憶體中的紀錄挑出「$asOf 之前（不含）且在 2 年內」的紀錄，並排除 $excludeId。
 * 確保回測時每筆只用到「該筆成交時間之前」的資料。
 */
function price_window(array $records, string $asOf, ?int $excludeId = null): array
{
    $end = strtotime($asOf);
    $start = $end - PRICE_LOOKBACK_DAYS * 86400;
    $out = [];
    foreach ($records as $r) {
        $t = strtotime((string)$r['sold_at']);
        if ($t < $end && $t >= $start && ($excludeId === null || (int)$r['id'] !== $excludeId)) {
            $out[] = $r;
        }
    }
    return $out;
}

/** 書況係數；未知書況回傳 null */
function price_condition_factor(?string $condition): ?float
{
    return $condition !== null && isset(PRICE_CONDITION_FACTORS[$condition]) ? PRICE_CONDITION_FACTORS[$condition] : null;
}

/**
 * 核心計算（不碰資料庫，方便回測與測試）。
 * $records 每筆至少要有 price、condition_grade；$params 可覆寫 PRICE_DEFAULT_PARAMS（回測調參用）。
 */
function price_suggest_from_records(array $records, string $condition, ?int $originalPrice = null, array $params = []): array
{
    $p = array_merge(PRICE_DEFAULT_PARAMS, $params);
    if (!isset(PRICE_CONDITION_FACTORS[$condition])) {
        $condition = 'good'; // 未知書況以「良好」估算（api/price.php 會先擋掉不合法的值）
    }
    $target = PRICE_CONDITION_FACTORS[$condition];
    if ($originalPrice !== null && $originalPrice <= 0) {
        $originalPrice = null;
    }

    $converted = [];
    foreach ($records as $r) {
        $price = (float)$r['price'];
        if ($price <= 0) {
            continue;
        }
        $f = price_condition_factor($r['condition_grade'] ?? null);
        $converted[] = $f !== null ? $price * $target / $f : $price;
    }
    sort($converted);
    $n = count($converted);

    if ($n >= PRICE_MIN_HISTORY) {
        $m = price_quantile($converted, 0.5);
        $rLow = ($m - price_quantile($converted, (float)$p['q_low'])) * (float)$p['expand'] / $m;
        $rHigh = (price_quantile($converted, (float)$p['q_high']) - $m) * (float)$p['expand'] / $m;
        return price_build_range($m, $rLow, $rHigh, (float)$p['min_spread'], 'history', $n,
            "依 {$n} 筆歷史成交估算（近 2 年，已依書況換算）");
    }

    $min = PRICE_MIN_HISTORY;
    if ($originalPrice !== null) {
        $why = $n === 0 ? "尚無歷史成交資料" : "歷史資料僅 {$n} 筆，不足 {$min} 筆";
        return price_build_range($originalPrice * $target, PRICE_MAX_SPREAD, PRICE_MAX_SPREAD, PRICE_MAX_SPREAD, 'rule', $n,
            "規則估算（{$why}）：原價 NT$ " . number_format($originalPrice) . ' × 「' . CONDITION_LABELS[$condition] . "」係數 {$target}，區間 ±15%");
    }
    if ($n > 0) {
        return price_build_range(price_quantile($converted, 0.5), PRICE_MAX_SPREAD, PRICE_MAX_SPREAD, PRICE_MAX_SPREAD, 'rule', $n,
            "規則估算（歷史資料僅 {$n} 筆，不足 {$min} 筆，以其中位數為基準 ±15%；輸入原價可改用原價估算）");
    }
    return [
        'low' => null, 'high' => null, 'median' => null,
        'method' => 'none', 'sample_size' => 0,
        'label' => '尚無歷史成交資料，請輸入原價以取得規則估算',
    ];
}

/**
 * 由中心價與上下比例產生區間：比例夾在 [min_spread, 15%]，金額取整到 10 元，
 * 並保證 low ≤ median ≤ high、low ≥ median×0.85、high ≤ median×1.15（以整數比較，避免浮點誤差）。
 */
function price_build_range(float $center, float $rLow, float $rHigh, float $minSpread, string $method, int $n, string $label): array
{
    $limit = (int)round(PRICE_MAX_SPREAD * 100);
    $median = max(10, price_round10($center));
    $minSpread = min(PRICE_MAX_SPREAD, max(0.0, $minSpread));
    $rLow = min(PRICE_MAX_SPREAD, max($minSpread, $rLow));
    $rHigh = min(PRICE_MAX_SPREAD, max($minSpread, $rHigh));

    $low = price_round10($median * (1 - $rLow));
    if ($low * 100 < $median * (100 - $limit)) {
        $low += 10;
    }
    $high = price_round10($median * (1 + $rHigh));
    if ($high * 100 > $median * (100 + $limit)) {
        $high -= 10;
    }
    $low = min($low, $median);
    $high = max($high, $median);

    return ['low' => $low, 'high' => $high, 'median' => $median, 'method' => $method, 'sample_size' => $n, 'label' => $label];
}

/** 四捨五入到 10 元 */
function price_round10(float $v): int
{
    return (int)(round($v / 10) * 10);
}

/** 分位數（線性內插；$sorted 必須已由小到大排序） */
function price_quantile(array $sorted, float $q): float
{
    $n = count($sorted);
    if ($n === 0) {
        return 0.0;
    }
    if ($n === 1) {
        return (float)$sorted[0];
    }
    $q = min(1.0, max(0.0, $q));
    $pos = ($n - 1) * $q;
    $lo = (int)floor($pos);
    $hi = (int)ceil($pos);
    return (float)$sorted[$lo] + ((float)$sorted[$hi] - (float)$sorted[$lo]) * ($pos - $lo);
}

/** 建議區間是否符合「low ≤ 中位數 ≤ high 且在中位數 ±15% 內」（回測與測試用） */
function price_range_within_limit(array $s): bool
{
    if ($s['low'] === null || $s['high'] === null || $s['median'] === null) {
        return true;
    }
    $limit = (int)round(PRICE_MAX_SPREAD * 100);
    return $s['low'] <= $s['median'] && $s['median'] <= $s['high']
        && $s['low'] * 100 >= $s['median'] * (100 - $limit)
        && $s['high'] * 100 <= $s['median'] * (100 + $limit);
}
