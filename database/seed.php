<?php
declare(strict_types=1);
/**
 * 示範／測試資料（notes-price 模組維護）——全部都是假資料（B1：不使用真實個資；信箱一律 @demo.edu.tw）。
 *
 *   php scripts/reset_db.php --db=tx_demo --seed     （先清空重建資料庫再匯入）
 *   php tests/run.php --db=... --seed
 *
 * 由 reset_db.php / run.php 在 bootstrap 載入後 require；db() 已指向目標資料庫。
 * 必須在「剛重建的空資料庫」上執行（已有會員資料時會停止，避免重複匯入）。
 * 使用固定亂數種子 mt_srand(20261124)，價格、書況、筆數等每次執行都相同；時間以執行當下往回推算。
 *
 * 產生內容：會員 12 位（含管理員、被封鎖者）、教科書書目 30 本（isbn_cache）、商品 40 筆（各種狀態，
 * 含上架當下的建議區間）、訂單 18 筆（含留言）、評價、願望清單、共筆 13 份（各種狀態）、檢舉、申訴、
 * 管理員紀錄、站內通知，以及 G3 回測用的模擬成交紀錄 price_records（source='simulated'、note='模擬資料'）。
 *
 * 模擬成交價 = 原價 × 書況係數 × 該書的需求係數 × 隨機雜訊
 *   - 書況係數（模擬「市場行情」，刻意和 src/price.php 的估算係數略有不同）：
 *       new .82、like_new .71、good .60、fair .46、poor .34
 *   - 需求係數：每本書 0.85–1.10（熱門書比較保值，規則估算無法得知，只有歷史資料看得出來）
 *   - 隨機雜訊：三角分布 ±15%；另有約 5% 的極端值（±18–30%，例如急售或附贈講義）
 *   - 約 5% 的紀錄不記錄書況（condition_grade = NULL）
 *   - 價格取整到 10 元；成交時間分布在過去 2 年內
 */

if (!function_exists('db_insert')) {
    fwrite(STDERR, "請用 php scripts/reset_db.php --seed 執行（需要先載入 src/bootstrap.php）\n");
    exit(1);
}

(static function (): void {
    if ((int)db_value('SELECT COUNT(*) FROM users') > 0) {
        throw new RuntimeException('database/seed.php 只能在空的資料庫執行，請改用 php scripts/reset_db.php --seed（會先清空資料庫）');
    }

    mt_srand(20261124);
    $now = time();
    $ago = static fn(float $days): string => date('Y-m-d H:i:s', $now - (int)round($days * 86400));
    $r01 = static fn(): float => mt_rand() / mt_getrandmax();
    $pick = static fn(array $a): mixed => $a[mt_rand(0, count($a) - 1)];
    $round10 = static fn(float $v): int => (int)(round($v / 10) * 10);

    db_transaction(function () use ($now, $ago, $r01, $pick, $round10): void {
        // ------------------------------------------------------------------ 會員
        $password = 'Demo1234';
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $people = [
            // key => [email, 暱稱, 學校, 科系, 角色, 狀態, 說明]
            'admin'    => ['admin@demo.edu.tw',    '平台管理員',   '示範大學',     '資訊管理系',   'admin', 'active',  '管理員：後台、檢舉／申訴處理'],
            'seller1'  => ['seller1@demo.edu.tw',  '書蟲小陳',     '示範大學',     '資訊管理系',   'user',  'active',  '賣家：多筆上架、已完成與交易中訂單'],
            'seller2'  => ['seller2@demo.edu.tw',  '期末清書包',   '示範大學',     '企業管理系',   'user',  'active',  '賣家：有已售出、已下架商品'],
            'seller3'  => ['seller3@demo.edu.tw',  '電機系學長',   '範例科技大學', '電機工程系',   'user',  'active',  '賣家：有違規下架商品、規則估算的書'],
            'seller4'  => ['seller4@demo.edu.tw',  '會計小白',     '模擬商業大學', '會計學系',     'user',  'active',  '賣家：會計／財管用書'],
            'buyer1'   => ['buyer1@demo.edu.tw',   '大一新生阿明', '示範大學',     '資訊管理系',   'user',  'active',  '買家：有願望清單媒合通知、待確認訂單'],
            'buyer2'   => ['buyer2@demo.edu.tw',   '轉學生小美',   '示範大學',     '財務金融系',   'user',  'active',  '買家：也分享了共筆'],
            'buyer3'   => ['buyer3@demo.edu.tw',   '省錢達人',     '範例科技大學', '機械工程系',   'user',  'active',  '買家：檢舉了一份共筆（審查中）'],
            'buyer4'   => ['buyer4@demo.edu.tw',   '夜貓子',       '模擬商業大學', '國際企業系',   'user',  'active',  '買家：有一次放鳥被檢舉（待處理）'],
            'notes1'   => ['notes1@demo.edu.tw',   '共筆分享王',   '示範大學',     '資訊工程系',   'user',  'active',  '共筆作者：多份公開共筆、1 份檢舉審查中'],
            'notes2'   => ['notes2@demo.edu.tw',   '筆記整理控',   '範例科技大學', '應用數學系',   'user',  'active',  '共筆作者：1 份違規下架並已提出申訴'],
            'blocked1' => ['blocked1@demo.edu.tw', '常放鳥的人',   '示範大學',     '企業管理系',   'user',  'blocked', '已封鎖：登入時會看到申訴連結'],
        ];
        $u = [];
        $joinDays = 430.0;
        foreach ($people as $key => [$email, $nick, $school, $dept, $role, $status, $memo]) {
            $created = $ago($joinDays);
            $verified = date('Y-m-d H:i:s', strtotime($created) + 600);
            $id = db_insert(
                'INSERT INTO users (email, password_hash, nickname, school, department, role, status, email_verified_at, blocked_reason, blocked_at, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$email, $hash, $nick, $school, $dept, $role, $status, $verified,
                 $status === 'blocked' ? '多次放鳥，檢舉成立 3 件（示範資料）' : null,
                 $status === 'blocked' ? $ago(6) : null, $created]
            );
            $u[$key] = ['id' => $id, 'email' => $email, 'nickname' => $nick, 'school' => $school, 'role' => $role, 'status' => $status, 'memo' => $memo];
            $joinDays -= mt_rand(10, 30) + $r01();
        }
        $adminId = $u['admin']['id'];

        // ------------------------------------------------------------------ 書目（isbn_cache）
        // [書名, 版次, 作者, 出版社, 出版年, 原價, 課程, 教授, 模擬成交筆數（null = 隨機 6–15 筆）]
        $bookRows = [
            ['微積分（第九版）',          '第九版',   '張建國、李淑芬', '示範出版社', '2022', 980,  '微積分',         '王教授', null],
            ['計算機概論（第十版）',      '第十版',   '林家豪',         '範例圖書',   '2023', 650,  '計算機概論',     '林教授', null],
            ['經濟學原理（第八版）',      '第八版',   '陳怡君',         '模擬書局',   '2021', 890,  '經濟學',         '陳教授', null],
            ['會計學（上）（第七版）',    '第七版',   '黃志明',         '示範出版社', '2022', 750,  '會計學',         '黃教授', null],
            ['統計學：觀念與應用',        '第三版',   '張雅婷',         '範例圖書',   '2021', 820,  '統計學',         '張教授', null],
            ['資料庫系統概論（第七版）',  '第七版',   '李宗翰',         '模擬書局',   '2020', 900,  '資料庫系統',     '李教授', null],
            ['作業系統（第十版）',        '第十版',   '吳俊傑',         '示範出版社', '2021', 950,  '作業系統',       '吳教授', null],
            ['線性代數（第五版）',        '第五版',   '劉信宏',         '範例圖書',   '2019', 600,  '線性代數',       '劉教授', null],
            ['普通物理（上）',            '第二版',   '蔡明哲',         '模擬書局',   '2020', 1100, '普通物理',       '蔡教授', null],
            ['普通化學（第六版）',        '第六版',   '楊佩珊',         '示範出版社', '2021', 1050, '普通化學',       '楊教授', null],
            ['管理學：理論與實務',        '第四版',   '許文彬',         '範例圖書',   '2022', 680,  '管理學',         '許教授', null],
            ['行銷管理（第十六版）',      '第十六版', '鄭雅文',         '模擬書局',   '2023', 850,  '行銷管理',       '鄭教授', null],
            ['財務管理（第五版）',        '第五版',   '謝承志',         '示範出版社', '2021', 780,  '財務管理',       '謝教授', null],
            ['Python 程式設計入門',       '初版',     '郭子豪',         '範例圖書',   '2023', 580,  '程式設計',       '郭教授', null],
            ['資料結構：使用 C++',        '第二版',   '洪偉倫',         '模擬書局',   '2020', 620,  '資料結構',       '洪教授', null],
            ['演算法導論（中譯本）',      '第四版',   '曾國華 譯',      '示範出版社', '2019', 1200, '演算法',         '曾教授', null],
            ['計算機網路（第八版）',      '第八版',   '邱建銘',         '範例圖書',   '2022', 880,  '計算機網路',     '邱教授', null],
            ['系統分析與設計',            '第三版',   '廖淑惠',         '模擬書局',   '2021', 720,  '系統分析與設計', '廖教授', null],
            ['民法概要',                  '第十二版', '賴正雄',         '示範出版社', '2023', 550,  '民法概要',       '賴教授', null],
            ['心理學導論',                '第二版',   '周心怡',         '範例圖書',   '2020', 700,  '心理學導論',     '周教授', null],
            ['社會學（第四版）',          '第四版',   '葉志遠',         '模擬書局',   '2019', 650,  '社會學',         '葉教授', null],
            ['大學英文閱讀與寫作',        '初版',     '蘇美華',         '示範出版社', '2022', 450,  '英文閱讀與寫作', '蘇教授', null],
            ['普通生物學',                '第三版',   '莊秀玲',         '範例圖書',   '2021', 1150, '普通生物學',     '莊教授', null],
            ['有機化學（第九版）',        '第九版',   '呂俊賢',         '模擬書局',   '2020', 1180, '有機化學',       '呂教授', null],
            ['工程數學（第十版）',        '第十版',   '江政道',         '示範出版社', '2022', 1000, '工程數學',       '江教授', 3],
            ['電子學（上）',              '第七版',   '何俊明',         '範例圖書',   '2021', 920,  '電子學',         '何教授', 2],
            ['電路學',                    '第六版',   '羅文傑',         '模擬書局',   '2023', 860,  '電路學',         '羅教授', 0],
            ['組織行為',                  '第二版',   '高雅琪',         '示範出版社', '2022', 640,  '組織行為',       '高教授', 0],
            ['專案管理實務',              '初版',     '潘志強',         '範例圖書',   '2023', 590,  '專案管理',       '潘教授', 0],
            ['資訊管理導論',              '第三版',   '簡宏儒',         '模擬書局',   '2024', 620,  '資訊管理導論',   '簡教授', 0],
        ];
        $books = [];
        foreach ($bookRows as $i => [$title, $edition, $authors, $publisher, $year, $original, $course, $prof, $records]) {
            $first12 = '97895799' . sprintf('%04d', 101 + $i);       // 假 ISBN（檢查碼正確）
            $isbn = $first12 . isbn13_check_digit($first12);
            $books[$i + 1] = [
                'isbn' => $isbn, 'title' => $title, 'edition' => $edition, 'authors' => $authors, 'publisher' => $publisher,
                'year' => $year, 'original' => $original, 'course' => $course, 'professor' => $prof,
                'records' => $records ?? mt_rand(6, 15),
                'demand' => 0.85 + mt_rand(0, 25) / 100,               // 需求係數 0.85–1.10
            ];
            // source 只能是 google/openlibrary/none；示範書目標成 google 以便上架頁帶入（實際上是假資料）
            db_exec(
                "INSERT INTO isbn_cache (isbn13, found, title, authors, publisher, published_date, cover_url, source, fetched_at)
                 VALUES (?, 1, ?, ?, ?, ?, NULL, 'google', NOW())",
                [$isbn, $title, $authors, $publisher, $year]
            );
        }

        // ------------------------------------------------------------------ 模擬成交紀錄（G3 回測用）
        $marketFactor = ['new' => 0.82, 'like_new' => 0.71, 'good' => 0.60, 'fair' => 0.46, 'poor' => 0.34];
        $conditionWeights = ['new' => 10, 'like_new' => 25, 'good' => 35, 'fair' => 20, 'poor' => 10];
        $pickCondition = static function () use ($conditionWeights): string {
            $roll = mt_rand(1, array_sum($conditionWeights));
            foreach ($conditionWeights as $c => $w) {
                $roll -= $w;
                if ($roll <= 0) {
                    return $c;
                }
            }
            return 'good';
        };
        $marketPrice = static function (array $book, string $cond) use ($marketFactor, $r01, $round10): int {
            $noise = 1 + ($r01() + $r01() - 1) * 0.15;                // 三角分布 ±15%
            if ($r01() < 0.05) {                                      // 約 5% 極端值
                $noise = 1 + ($r01() < 0.5 ? -1 : 1) * (0.18 + $r01() * 0.12);
            }
            return max(30, $round10($book['original'] * $marketFactor[$cond] * $book['demand'] * $noise));
        };
        $simCount = 0;
        $simIsbns = 0;
        foreach ($books as $book) {
            if ($book['records'] > 0) {
                $simIsbns++;
            }
            for ($k = 0; $k < $book['records']; $k++) {
                $cond = $pickCondition();
                $price = $marketPrice($book, $cond);
                $stored = $r01() < 0.05 ? null : $cond;                // 約 5% 沒有記錄書況
                $soldAt = date('Y-m-d', $now - mt_rand(2, 700) * 86400) . sprintf(' %02d:%02d:%02d', mt_rand(9, 21), mt_rand(0, 59), mt_rand(0, 59));
                db_insert(
                    "INSERT INTO price_records (isbn13, price, condition_grade, source, order_id, sold_at, note) VALUES (?, ?, ?, 'simulated', NULL, ?, '模擬資料')",
                    [$book['isbn'], $price, $stored, $soldAt]
                );
                $simCount++;
            }
        }

        // ------------------------------------------------------------------ 商品
        $locations = ['圖書館正門', '學生餐廳門口', '捷運站 2 號出口', '系館一樓大廳', '校門口警衛室旁', '綜合大樓中庭'];
        // [書目編號, 賣家, 狀態]
        $plan = [
            [1, 'seller1', 'available'], [1, 'seller3', 'available'], [2, 'seller1', 'available'], [3, 'seller2', 'available'],
            [4, 'seller4', 'available'], [5, 'seller2', 'available'], [6, 'seller1', 'available'], [6, 'seller2', 'available'],
            [7, 'seller1', 'available'], [8, 'seller3', 'available'], [9, 'seller3', 'available'], [11, 'seller2', 'available'],
            [12, 'seller2', 'available'], [13, 'seller4', 'available'], [14, 'seller1', 'available'], [15, 'seller1', 'available'],
            [16, 'notes1', 'available'], [17, 'seller1', 'available'], [19, 'seller4', 'available'], [20, 'buyer2', 'available'],
            [22, 'seller2', 'available'], [25, 'seller3', 'available'], [26, 'seller3', 'available'], [27, 'seller3', 'available'],
            [30, 'seller1', 'available'], [12, 'blocked1', 'available'],
            [3, 'seller2', 'reserved'], [8, 'seller1', 'reserved'], [13, 'seller4', 'reserved'], [18, 'seller1', 'reserved'],
            [2, 'seller1', 'sold'], [5, 'seller2', 'sold'], [11, 'seller2', 'sold'], [14, 'seller1', 'sold'], [4, 'seller4', 'sold'],
            [21, 'seller2', 'removed'], [23, 'seller3', 'removed'], [28, 'seller4', 'removed'],
            [24, 'seller3', 'taken_down'], [29, 'seller4', 'taken_down'],
        ];
        $conditionText = [
            'new' => '全新未拆封', 'like_new' => '幾乎全新，只翻閱過幾次', 'good' => '有少量使用痕跡，內頁乾淨',
            'fair' => '書角有磨損，內頁有些許摺痕', 'poor' => '封面破損但內容完整可讀',
        ];
        $products = [];
        foreach ($plan as $i => [$bn, $sellerKey, $status]) {
            $book = $books[$bn];
            $seller = $u[$sellerKey];
            $cond = $pickCondition();
            $hasNotes = mt_rand(0, 2) === 0 ? 1 : 0;
            $original = mt_rand(1, 4) <= 3 ? $book['original'] : null;
            $price = $marketPrice($book, $cond);
            $methods = $pick(['meetup', 'shipping', 'meetup,shipping', 'meetup,shipping']);
            $meet = str_contains($methods, 'meetup') ? $pick($locations) : '';
            $createdAgo = in_array($status, ['sold', 'reserved'], true) ? 30 + mt_rand(0, 25) + $r01() : 1 + mt_rand(0, 40) + $r01();
            $description = $status === 'taken_down'
                ? "整本影印裝訂，內容跟正版一樣，便宜出清。（示範：違規商品）"
                : "{$book['course']}（{$book['professor']}）上課用書，{$conditionText[$cond]}。" . ($hasNotes ? '內有少量螢光筆劃記與重點標示。' : '沒有筆記劃記。')
                  . ($meet !== '' ? "可在{$meet}面交。" : '僅限物流寄送。');
            $s = price_suggest($book['isbn'], $cond, $original);
            $id = db_insert(
                'INSERT INTO products (seller_id, isbn13, title, authors, publisher, edition, cover_url, data_source, course_name, professor, school,
                                       condition_grade, has_notes, price, original_price, description, trade_methods, meetup_location, status,
                                       suggested_low, suggested_high, suggested_method, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$seller['id'], $book['isbn'], $book['title'], $book['authors'], $book['publisher'], $book['edition'],
                 $i % 5 === 4 ? 'manual' : 'google', $book['course'], $book['professor'], $seller['school'],
                 $cond, $hasNotes, $price, $original, $description, $methods, $meet, $status,
                 $s['low'], $s['high'], $s['method'] === 'none' ? null : $s['method'], $ago($createdAgo), $ago($createdAgo)]
            );
            $products[$i] = ['id' => $id, 'book' => $book, 'seller' => $sellerKey, 'status' => $status, 'price' => $price,
                             'cond' => $cond, 'methods' => $methods, 'meet' => $meet, 'created_ago' => $createdAgo];
        }
        // 依「書目編號＋賣家＋狀態」找商品
        $findProduct = static function (int $bn, string $seller, string $status) use ($products, $books): array {
            foreach ($products as $p) {
                if ($p['book']['isbn'] === $books[$bn]['isbn'] && $p['seller'] === $seller && $p['status'] === $status) {
                    return $p;
                }
            }
            throw new RuntimeException("seed: 找不到商品 {$bn}/{$seller}/{$status}");
        };

        // ------------------------------------------------------------------ 通知（可指定時間與已讀）
        $notify = static function (string $userKey, string $type, string $message, ?string $link, bool $read, string $at) use ($u): void {
            db_insert(
                'INSERT INTO notifications (user_id, type, message, link, is_read, created_at) VALUES (?, ?, ?, ?, ?, ?)',
                [$u[$userKey]['id'], $type, mb_substr($message, 0, 255), $link, $read ? 1 : 0, $at]
            );
        };

        // ------------------------------------------------------------------ 訂單、留言、成交紀錄
        $orders = [];
        $makeOrder = function (array $p, string $buyerKey, string $status, array $opt = []) use ($u, $ago, $r01, $pick, &$orders): array {
            $method = $p['methods'] === 'shipping' ? 'shipping' : ($p['methods'] === 'meetup' ? 'meetup' : $pick(['meetup', 'shipping']));
            $payment = $method === 'meetup' ? 'cash' : $pick(['transfer', 'cod']);
            $note = $method === 'meetup'
                ? $pick(['週三中午 12:30', '週五下午 3 點', '週一早上 10 點', '週四晚上 6 點']) . '，' . ($p['meet'] ?: '圖書館正門')
                : $pick(['7-11 店到店（取貨門市於留言告知）', '全家店到店', '郵局包裹（地址私訊，不在此填寫）']);
            $createdAgo = $opt['created_ago'] ?? max(1.0, $p['created_ago'] - 1 - mt_rand(0, 4) - $r01());
            if ($createdAgo >= $p['created_ago']) {
                // 訂單時間早於商品上架時間時，把上架時間往前調，保持時間順序合理
                $listed = $ago($createdAgo + 1 + $r01());
                db_exec('UPDATE products SET created_at = ?, updated_at = ? WHERE id = ?', [$listed, $listed, $p['id']]);
            }
            $confirmedAgo = in_array($status, ['confirmed', 'completed'], true) ? max(0.5, $createdAgo - 0.5 - $r01()) : null;
            $completedAgo = $status === 'completed' ? max(0.2, ($confirmedAgo ?? $createdAgo) - 2 - mt_rand(0, 5) - $r01()) : null;
            $cancelledAgo = $status === 'cancelled' ? max(0.2, $createdAgo - 1 - $r01()) : null;
            $cancelledBy = $status === 'cancelled' ? $u[$opt['cancelled_by'] ?? $buyerKey]['id'] : null;
            $id = db_insert(
                'INSERT INTO orders (product_id, buyer_id, seller_id, price, trade_method, payment_method, payment_note, trade_note, status,
                                     cancelled_by, cancel_reason, confirmed_at, completed_at, cancelled_at, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$p['id'], $u[$buyerKey]['id'], $u[$p['seller']]['id'], $p['price'], $method, $payment,
                 $payment === 'transfer' ? '匯款後留言告知末五碼' : '', $note, $status,
                 $cancelledBy, $status === 'cancelled' ? ($opt['reason'] ?? '買家取消') : null,
                 $confirmedAgo !== null ? $ago($confirmedAgo) : null,
                 $completedAgo !== null ? $ago($completedAgo) : null,
                 $cancelledAgo !== null ? $ago($cancelledAgo) : null,
                 $ago($createdAgo), $ago($completedAgo ?? $cancelledAgo ?? $confirmedAgo ?? $createdAgo)]
            );
            $o = ['id' => $id, 'product' => $p, 'buyer' => $buyerKey, 'seller' => $p['seller'], 'status' => $status, 'method' => $method,
                  'created_ago' => $createdAgo, 'confirmed_ago' => $confirmedAgo, 'completed_ago' => $completedAgo, 'cancelled_ago' => $cancelledAgo];
            $orders[] = $o;
            return $o;
        };
        $message = static function (array $o, string $senderKey, string $body, float $daysAgo) use ($u, $ago): void {
            db_insert('INSERT INTO order_messages (order_id, sender_id, body, created_at) VALUES (?, ?, ?, ?)',
                [$o['id'], $u[$senderKey]['id'], $body, $ago($daysAgo)]);
        };
        $conversation = static function (array $o) use ($message): void {
            $t = $o['created_ago'];
            $message($o, $o['buyer'], '您好，請問書還在嗎？' . ($o['method'] === 'meetup' ? '想約面交。' : '可以寄送嗎？'), $t - 0.02);
            $message($o, $o['seller'], $o['method'] === 'meetup' ? '還在喔！訂單上的時間地點可以，到時見。' : '可以，確認後兩天內寄出。', $t - 0.05);
            if ($o['status'] === 'completed') {
                $message($o, $o['buyer'], '已收到書，書況跟描述一樣，謝謝！', max(0.1, ($o['completed_ago'] ?? 1) + 0.01));
            }
        };

        // 已完成（商品已售出）→ 寫入 price_records（source='order'，和 orders 模組完成訂單時的行為一致）
        foreach ([[2, 'seller1', 'buyer1'], [5, 'seller2', 'buyer2'], [11, 'seller2', 'buyer3'], [14, 'seller1', 'buyer1'], [4, 'seller4', 'buyer4']] as [$bn, $sk, $bk]) {
            $o = $makeOrder($findProduct($bn, $sk, 'sold'), $bk, 'completed');
            $conversation($o);
            db_insert(
                "INSERT INTO price_records (isbn13, price, condition_grade, source, order_id, sold_at, note) VALUES (?, ?, ?, 'order', ?, ?, '示範訂單（假資料）')",
                [$o['product']['book']['isbn'], $o['product']['price'], $o['product']['cond'], $o['id'], $ago($o['completed_ago'])]
            );
            $title = $o['product']['book']['title'];
            $notify($o['seller'], 'order_new', "有人想購買《{$title}》", 'order.php?id=' . $o['id'], true, $ago($o['created_ago']));
            $notify($o['buyer'], 'order_confirmed', "賣家已確認您的訂單《{$title}》", 'order.php?id=' . $o['id'], true, $ago($o['confirmed_ago']));
            $notify($o['seller'], 'order_completed', "訂單《{$title}》已完成，記得給對方評價", 'order.php?id=' . $o['id'], true, $ago($o['completed_ago']));
            $notify($o['buyer'], 'order_completed', "訂單《{$title}》已完成，記得給對方評價", 'order.php?id=' . $o['id'], false, $ago($o['completed_ago']));
        }
        // 已確認（商品交易中）
        foreach ([[3, 'seller2', 'buyer1'], [8, 'seller1', 'buyer2'], [13, 'seller4', 'buyer3'], [18, 'seller1', 'notes2']] as [$bn, $sk, $bk]) {
            $o = $makeOrder($findProduct($bn, $sk, 'reserved'), $bk, 'confirmed');
            $conversation($o);
            $title = $o['product']['book']['title'];
            $notify($o['seller'], 'order_new', "有人想購買《{$title}》", 'order.php?id=' . $o['id'], true, $ago($o['created_ago']));
            $notify($o['buyer'], 'order_confirmed', "賣家已確認您的訂單《{$title}》，請依約完成交易", 'order.php?id=' . $o['id'], false, $ago($o['confirmed_ago']));
        }
        // 待確認（商品仍上架中）
        foreach ([[6, 'seller1', 'buyer1'], [9, 'seller3', 'buyer3'], [16, 'notes1', 'buyer2']] as [$bn, $sk, $bk]) {
            $p = $findProduct($bn, $sk, 'available');
            $o = $makeOrder($p, $bk, 'pending', ['created_ago' => min($p['created_ago'] - 0.05, 0.3 + mt_rand(0, 3) + $r01())]);
            $message($o, $bk, '您好，想跟您買這本，訂單上的時間可以嗎？', max(0.05, $o['created_ago'] - 0.01));
            $notify($o['seller'], 'order_new', "有人想購買《{$p['book']['title']}》，請確認訂單", 'order.php?id=' . $o['id'], false, $ago($o['created_ago']));
        }
        // 已取消
        $noShowOrder = $makeOrder($findProduct(7, 'seller1', 'available'), 'buyer4', 'cancelled',
            ['cancelled_by' => 'seller1', 'reason' => '買家未依約面交（放鳥）', 'created_ago' => 9.5]);
        $message($noShowOrder, 'seller1', '我已經在約定地點等了 30 分鐘，請問您還會來嗎？', 8.4);
        $notify('buyer4', 'order_cancelled', "賣家取消了訂單《{$noShowOrder['product']['book']['title']}》", 'order.php?id=' . $noShowOrder['id'], false, $ago(8.3));
        $buyerCancel = $makeOrder($findProduct(12, 'seller2', 'available'), 'buyer2', 'cancelled',
            ['cancelled_by' => 'buyer2', 'reason' => '已在別處買到', 'created_ago' => 12.2]);
        $notify('seller2', 'order_cancelled', "買家取消了訂單《{$buyerCancel['product']['book']['title']}》", 'order.php?id=' . $buyerCancel['id'], true, $ago(11.1));
        $sellerCancel = $makeOrder($findProduct(15, 'seller1', 'available'), 'notes1', 'cancelled',
            ['cancelled_by' => 'seller1', 'reason' => '賣家臨時無法面交，改天重新上架', 'created_ago' => 15.6]);
        $notify('notes1', 'order_cancelled', "賣家取消了訂單《{$sellerCancel['product']['book']['title']}》", 'order.php?id=' . $sellerCancel['id'], true, $ago(14.5));
        // 被封鎖者的三次放鳥
        $blockedOrders = [];
        foreach ([[17, 'seller1', 40.0], [19, 'seller4', 28.0], [22, 'seller2', 16.0]] as [$bn, $sk, $days]) {
            $o = $makeOrder($findProduct($bn, $sk, 'available'), 'blocked1', 'cancelled',
                ['cancelled_by' => $sk, 'reason' => '買家未依約面交（放鳥）', 'created_ago' => $days]);
            $message($o, $sk, '約好的時間沒看到人，訊息也沒回，先取消訂單了。', $days - 1.2);
            $blockedOrders[] = $o;
        }

        // ------------------------------------------------------------------ 評價
        $review = static function (array $o, string $reviewerKey, int $rating, string $comment, bool $hidden = false) use ($u, $ago): int {
            $role = $reviewerKey === $o['buyer'] ? 'buyer' : 'seller';
            $reviewee = $role === 'buyer' ? $o['seller'] : $o['buyer'];
            $at = $ago(max(0.1, ($o['completed_ago'] ?? $o['cancelled_ago'] ?? 1) - 0.1));
            return db_insert(
                'INSERT INTO reviews (order_id, reviewer_id, reviewee_id, reviewer_role, rating, comment, is_hidden, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$o['id'], $u[$reviewerKey]['id'], $u[$reviewee]['id'], $role, $rating, $comment, $hidden ? 1 : 0, $at]
            );
        };
        $buyerComments = ['書況跟描述一樣，面交準時，推薦！', '回覆很快，包裝很仔細。', '價格合理，書很乾淨。', '人很好，還多送了講義。'];
        $sellerComments = ['買家準時出現，交易順利。', '付款迅速，溝通愉快。', '很有禮貌的買家，推薦。'];
        foreach ($orders as $o) {
            if ($o['status'] !== 'completed') {
                continue;
            }
            $rating = mt_rand(1, 5) === 1 ? 3 : mt_rand(4, 5);
            $review($o, $o['buyer'], $rating, $rating === 3 ? '書有些筆記比描述多，但還可以接受。' : $pick($buyerComments));
            $review($o, $o['seller'], mt_rand(4, 5), $pick($sellerComments));
            $notify($o['seller'], 'review_received', "{$u[$o['buyer']]['nickname']} 給了您 {$rating} 星評價", 'user.php?id=' . $u[$o['seller']]['id'], false, $ago(max(0.1, $o['completed_ago'] - 0.1)));
        }
        $review($noShowOrder, 'seller1', 1, '約好的時間沒出現，也沒有事先告知。');
        $retaliation = $review($noShowOrder, 'buyer4', 1, '賣家態度很差（經檢舉查證為報復性評價，已隱藏）', true);
        $review($blockedOrders[0], 'seller1', 1, '放鳥，沒有任何通知。');

        // ------------------------------------------------------------------ 願望清單
        foreach ([
            ['buyer1', $books[6]['isbn'], $books[6]['title'], '', '', 600],
            ['buyer1', null, '', '線性代數', '劉教授', null],
            ['buyer2', $books[13]['isbn'], $books[13]['title'], '', '', 450],
            ['buyer3', null, '電子學課本', '電子學', '何教授', 500],
            ['buyer4', $books[4]['isbn'], $books[4]['title'], '', '', null],
            ['notes2', null, '', '普通物理', '蔡教授', 650],
        ] as $i => [$uk, $isbn, $hint, $course, $prof, $max]) {
            db_insert(
                'INSERT INTO wishlists (user_id, isbn13, title_hint, course_name, professor, max_price, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$u[$uk]['id'], $isbn, $hint, $course, $prof, $max, $ago(60 - $i * 5)]
            );
        }
        $dbProduct = $findProduct(6, 'seller1', 'available');
        $notify('buyer1', 'wishlist_match', "您願望清單中的《{$books[6]['title']}》有新商品上架", 'listing.php?id=' . $dbProduct['id'], false, $ago($dbProduct['created_ago']));
        $laProduct = $findProduct(8, 'seller3', 'available');
        $notify('buyer1', 'wishlist_match', "有符合「線性代數／劉教授」的商品上架：《{$books[8]['title']}》", 'listing.php?id=' . $laProduct['id'], true, $ago($laProduct['created_ago']));
        $phProduct = $findProduct(9, 'seller3', 'available');
        $notify('notes2', 'wishlist_match', "有符合「普通物理／蔡教授」的商品上架：《{$books[9]['title']}》", 'listing.php?id=' . $phProduct['id'], false, $ago($phProduct['created_ago']));

        // ------------------------------------------------------------------ 共筆（外部連結皆為假網址）
        $noteRows = [
            // [作者, 標題, 課程, 教授, 說明, 連結, 狀態, 幾天前]
            ['notes1', '微積分期中考重點整理（王教授）', '微積分', '王教授',
             "涵蓋第 1–4 章：極限、導數、微分應用與積分基本定理。\n每章附 5 題自己整理的練習題與詳解。\n\n※ 內容為本人上課筆記整理，非課本內容翻拍。",
             'https://drive.google.com/file/d/demo-calculus-midterm-01/view', 'active', 41],
            ['notes1', '資料庫系統 SQL 練習題詳解', '資料庫系統', '李教授',
             "JOIN、子查詢、GROUP BY 常見題型。\n附 ER 圖轉關聯表的步驟說明。",
             'https://drive.google.com/drive/folders/demo-db-sql-practice', 'active', 33],
            ['notes1', '計算機概論 期末複習講義', '計算機概論', '林教授',
             "數字系統、邏輯閘、作業系統概念、網路基礎。\n用 HackMD 整理，可直接線上閱讀。",
             'https://hackmd.io/@demo-notes/intro-cs-final', 'active', 20],
            ['notes1', '作業系統 行程排程與同步筆記', '作業系統', '吳教授',
             "FCFS、SJF、RR 排程的甘特圖畫法。\nSemaphore 與 Monitor 的比較表。",
             'https://drive.google.com/file/d/demo-os-scheduling/view', 'active', 12],
            ['notes1', '演算法 動態規劃題型整理', '演算法', '曾教授',
             "背包問題、最長共同子序列、矩陣鏈乘法。",
             'https://drive.google.com/file/d/demo-algo-dp/view', 'hidden', 9],
            ['notes2', '線性代數 第 1–5 章手寫筆記', '線性代數', '劉教授',
             "矩陣運算、行列式、向量空間、特徵值。\n手寫掃描成 PDF，字有點醜請見諒。",
             'https://drive.google.com/file/d/demo-linear-algebra-ch1-5/view', 'active', 50],
            ['notes2', '工程數學 Laplace 轉換公式表', '工程數學', '江教授',
             "常用 Laplace 轉換對照表與部分分式技巧。",
             'https://drive.google.com/file/d/demo-engmath-laplace/view', 'active', 26],
            ['notes2', '普通物理 實驗報告格式範例', '普通物理', '蔡教授',
             "報告架構、誤差分析寫法、圖表規範（不含數據，請勿直接抄寫）。",
             'https://hackmd.io/@demo-notes/physics-lab-template', 'active', 18],
            ['notes2', '電子學 課本習題解答（掃描）', '電子學', '何教授',
             "整本課本第 1–8 章習題解答。",
             'https://drive.google.com/file/d/demo-electronics-solutions/view', 'taken_down', 30],
            ['seller1', '統計學 歷屆小考題目整理（自行作答）', '統計學', '張教授',
             "整理 3 個學期的小考題型與自己的解法，答案不保證正確，歡迎討論。",
             'https://drive.google.com/file/d/demo-stat-quiz/view', 'active', 15],
            ['buyer2', '經濟學 供需圖與彈性重點', '經濟學', '陳教授',
             "供需移動、價格彈性、消費者剩餘的圖解。",
             'https://drive.google.com/file/d/demo-econ-graphs/view', 'active', 7],
            ['seller2', '管理學 個案討論筆記', '管理學', '許教授',
             "課堂個案討論的重點紀錄。",
             'https://drive.google.com/file/d/demo-mgmt-cases/view', 'removed', 45],
            ['blocked1', '行銷管理 4P 分析筆記', '行銷管理', '鄭教授',
             "（示範：作者已被封鎖，這份共筆不會出現在公開列表）",
             'https://drive.google.com/file/d/demo-marketing-4p/view', 'active', 60],
        ];
        $notes = [];
        foreach ($noteRows as [$uk, $title, $course, $prof, $desc, $link, $status, $days]) {
            $id = db_insert(
                'INSERT INTO notes (user_id, title, course_name, professor, school, description, external_url, status, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$u[$uk]['id'], $title, $course, $prof, $u[$uk]['school'], $desc, $link, $status, $ago($days + $r01()), $ago(max(0.5, $days - 3))]
            );
            $notes[$title] = ['id' => $id, 'author' => $uk, 'title' => $title];
        }
        $hiddenNote = $notes['演算法 動態規劃題型整理'];
        $takenNote = $notes['電子學 課本習題解答（掃描）'];

        // ------------------------------------------------------------------ 檢舉、申訴、管理員紀錄
        $report = static function (string $reporter, string $type, int $targetId, ?string $reportedUser, ?int $orderId, string $reason, string $detail,
                                   string $status, ?string $resolution, ?string $adminNote, float $daysAgo, ?float $handledAgo) use ($u, $ago, $adminId): int {
            return db_insert(
                'INSERT INTO reports (reporter_id, target_type, target_id, reported_user_id, order_id, reason, detail, status, resolution, admin_note, handled_by, handled_at, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$u[$reporter]['id'], $type, $targetId, $reportedUser ? $u[$reportedUser]['id'] : null, $orderId, $reason, $detail, $status,
                 $resolution, $adminNote, $handledAgo !== null ? $adminId : null, $handledAgo !== null ? $ago($handledAgo) : null, $ago($daysAgo)]
            );
        };
        $adminLog = static function (string $action, string $targetType, ?int $targetId, string $detail, float $daysAgo) use ($adminId, $ago): void {
            db_insert('INSERT INTO admin_logs (admin_id, action, target_type, target_id, detail, created_at) VALUES (?, ?, ?, ?, ?, ?)',
                [$adminId, $action, $targetType, $targetId, $detail, $ago($daysAgo)]);
        };

        // 共筆檢舉：送出即自動隱藏（待審查）
        $report('buyer3', 'note', $hiddenNote['id'], 'notes1', null, 'infringement', '內容疑似直接翻拍付費題庫的題目與解答。', 'open', null, null, 2.5, null);
        $notify('notes1', 'content_takedown', "您的共筆《{$hiddenNote['title']}》被檢舉，已暫時隱藏，待管理員審查", 'note.php?id=' . $hiddenNote['id'], false, $ago(2.5));
        // 共筆檢舉成立 → 違規下架；作者提出申訴（待處理）
        $r = $report('buyer1', 'note', $takenNote['id'], 'notes2', null, 'infringement', '分享的是整本課本習題解答的掃描檔，屬於侵權內容。', 'resolved', 'takedown', '確認為課本解答掃描檔，下架。', 6.0, 4.0);
        $adminLog('takedown_note', 'note', $takenNote['id'], "檢舉 #{$r} 成立：課本解答掃描檔，下架", 4.0);
        $notify('notes2', 'content_takedown', "您的共筆《{$takenNote['title']}》經檢舉確認違規，已下架；如有疑問可提出申訴", 'note.php?id=' . $takenNote['id'], false, $ago(4.0));
        $notify('buyer1', 'report_result', '您檢舉的共筆已處理：違規下架', 'note.php?id=' . $takenNote['id'], true, $ago(4.0));
        db_insert('INSERT INTO appeals (user_id, appeal_type, related_id, content, status, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$u['notes2']['id'], 'takedown', $takenNote['id'], '我已經把掃描的部分刪掉，只保留自己整理的解題思路，請重新審查。', 'pending', $ago(3.0)]);

        // 放鳥檢舉（待處理）
        $report('seller1', 'order', $noShowOrder['id'], 'buyer4', $noShowOrder['id'], 'no_show', '約好時間地點，等了 30 分鐘沒出現，訊息也未讀。', 'open', null, null, 8.0, null);
        // 報復性評價被隱藏
        $adminLog('hide_review', 'review', $retaliation, '報復性評價（對方因放鳥被檢舉），隱藏', 7.0);
        // 被封鎖者：三件放鳥檢舉成立 → 封鎖；封鎖申訴被駁回
        foreach ($blockedOrders as $i => $o) {
            $r = $report($o['seller'], 'order', $o['id'], 'blocked1', $o['id'], 'no_show', '買家未依約面交，也沒有事先告知。', 'resolved', 'warn',
                '查證訂單留言屬實，記點一次。', $o['created_ago'] - 1.5, $o['created_ago'] - 2.5);
            $adminLog('resolve_report', 'report', $r, '放鳥檢舉成立（記點）', $o['created_ago'] - 2.5);
        }
        $adminLog('block_user', 'user', $u['blocked1']['id'], '放鳥檢舉成立累計 3 件，封鎖帳號', 6.0);
        $notify('blocked1', 'account', '您的帳號因多次放鳥（檢舉成立 3 件）已被封鎖，如有疑問請提出申訴', null, false, $ago(6.0));
        $appealId = db_insert(
            'INSERT INTO appeals (user_id, appeal_type, related_id, content, status, admin_reply, handled_by, handled_at, created_at) VALUES (?, ?, NULL, ?, ?, ?, ?, ?, ?)',
            [$u['blocked1']['id'], 'block', '那幾次是因為臨時有課，希望可以解除封鎖。', 'rejected', '三次皆未事先告知賣家，且有訂單留言佐證，維持封鎖。', $adminId, $ago(4.5), $ago(5.5)]
        );
        $adminLog('reject_appeal', 'appeal', $appealId, '封鎖申訴駁回', 4.5);
        $notify('blocked1', 'appeal_result', '您的封鎖申訴已處理：申訴駁回', null, false, $ago(4.5));

        // 商品檢舉：盜版影印書成立下架；不實資訊檢舉不成立
        foreach ([[24, 'seller3'], [29, 'seller4']] as [$bn, $sk]) {
            $p = $findProduct($bn, $sk, 'taken_down');
            $r = $report('buyer1', 'product', $p['id'], $sk, null, 'infringement', '商品說明寫「整本影印裝訂」，是盜版影印書。', 'resolved', 'takedown',
                '確認為影印書，違規下架。', max(1.0, $p['created_ago'] - 1), max(0.5, $p['created_ago'] - 2));
            $adminLog('takedown_product', 'product', $p['id'], "檢舉 #{$r} 成立：盜版影印書，下架", max(0.5, $p['created_ago'] - 2));
            $notify($sk, 'content_takedown', "您的商品《{$p['book']['title']}》經檢舉確認為盜版影印書，已下架", 'listing.php?id=' . $p['id'], false, $ago(max(0.5, $p['created_ago'] - 2)));
        }
        $fp = $findProduct(1, 'seller1', 'available');
        $r = $report('buyer2', 'product', $fp['id'], 'seller1', null, 'fake_info', '版次好像寫錯了？', 'dismissed', 'none', '查證版次正確，檢舉不成立。', 5.0, 3.5);
        $adminLog('dismiss_report', 'report', $r, '檢舉不成立：版次正確', 3.5);
        $notify('buyer2', 'report_result', '您檢舉的商品經查證後不成立', 'listing.php?id=' . $fp['id'], false, $ago(3.5));
        $notify('seller1', 'order_message', "{$u['buyer1']['nickname']} 在訂單中留言", 'order.php?id=' . $orders[0]['id'], true, $ago(max(0.1, $orders[0]['completed_ago'])));

        // ------------------------------------------------------------------ 結果摘要
        $counts = db_one(
            'SELECT (SELECT COUNT(*) FROM users) AS users, (SELECT COUNT(*) FROM isbn_cache) AS isbn_cache,
                    (SELECT COUNT(*) FROM products) AS products, (SELECT COUNT(*) FROM orders) AS orders,
                    (SELECT COUNT(*) FROM order_messages) AS order_messages, (SELECT COUNT(*) FROM reviews) AS reviews,
                    (SELECT COUNT(*) FROM wishlists) AS wishlists, (SELECT COUNT(*) FROM notes) AS notes,
                    (SELECT COUNT(*) FROM reports) AS reports, (SELECT COUNT(*) FROM appeals) AS appeals,
                    (SELECT COUNT(*) FROM notifications) AS notifications, (SELECT COUNT(*) FROM admin_logs) AS admin_logs,
                    (SELECT COUNT(*) FROM price_records) AS price_records'
        ) ?? [];
        $labels = ['users' => '會員', 'isbn_cache' => '書目', 'products' => '商品', 'orders' => '訂單', 'order_messages' => '訂單留言',
                   'reviews' => '評價', 'wishlists' => '願望清單', 'notes' => '共筆', 'reports' => '檢舉', 'appeals' => '申訴',
                   'notifications' => '通知', 'admin_logs' => '管理員紀錄', 'price_records' => '成交紀錄'];
        echo PHP_EOL . '示範資料已建立（全部為假資料；price_records 的模擬成交紀錄 source = simulated）' . PHP_EOL;
        foreach ($counts as $table => $n) {
            echo sprintf('  %-15s %4d 筆（%s）', $table, (int)$n, $labels[$table] ?? '') . PHP_EOL;
        }
        echo sprintf('  （模擬成交紀錄 %d 筆、%d 個 ISBN；其中 %d 個 ISBN ≥ 5 筆，2 個 ISBN 只有 2–3 筆可展示「規則估算」）',
                $simCount, $simIsbns, count(array_filter($books, fn($b) => $b['records'] >= 5))) . PHP_EOL;
        echo PHP_EOL . "示範帳號（密碼一律 {$password}；登入第二步的驗證碼寫在 MAIL_LOG_FILE，預設 storage/logs/mail.log）" . PHP_EOL;
        foreach ($u as $acc) {
            $kind = $acc['role'] === 'admin' ? '管理員' : ($acc['status'] === 'blocked' ? '已封鎖' : '會員');
            echo sprintf('  %-22s [%s] %s — %s', $acc['email'], $kind, $acc['nickname'], $acc['memo']) . PHP_EOL;
        }
        echo '價格建議示範 ISBN：' . $books[6]['isbn'] . '（歷史估算）、' . $books[25]['isbn'] . '（3 筆→規則估算）、' . $books[27]['isbn'] . '（無紀錄：需輸入原價）' . PHP_EOL;
    });
})();
