<?php
declare(strict_types=1);
/**
 * 極簡驗收測試框架（不需 Composer / PHPUnit）。由 tests/run.php 載入，環境變數已設好。
 *
 * 寫法（tests/acceptance/<模組>_test.php）：
 *   test('AC-ORD-01 買家可對上架中商品下單', function () {
 *       $seller = make_user();  $buyer = make_user();
 *       $c = login_as($buyer);
 *       $c->get('listing.php', ['id' => 1]);
 *       assert_status(200, $c);
 *       assert_contains('我要購買', $c->body);
 *       $c->post('order-new.php?product_id=1', ['trade_method' => 'meetup', ...]);
 *   });
 *
 * - make_user()/make_admin() 直接寫入資料庫，建立「已驗證、正常」的帳號（密碼 Passw0rd!）
 * - login_as($user) 走真正的登入流程（密碼 → 從 mail log 讀驗證碼 → 輸入驗證碼），回傳已登入的 TestClient
 * - TestClient 會自動帶 Cookie，post() 會自動補上 CSRF token（$csrf=false 可測試缺 token 的情境）
 * - 測試裡可以直接用 db_one()/db_all()/db_insert() 等函式準備資料或檢查結果
 */

require_once __DIR__ . '/../../src/bootstrap.php';

final class AssertionFailed extends Exception
{
}

$GLOBALS['__tests'] = [];

function test(string $name, callable $fn): void
{
    $GLOBALS['__tests'][] = ['name' => $name, 'fn' => $fn, 'file' => $GLOBALS['__current_test_file'] ?? ''];
}

function fail(string $message): never
{
    throw new AssertionFailed($message);
}

function assert_true(mixed $cond, string $message = '預期為 true'): void
{
    if (!$cond) {
        fail($message);
    }
}

function assert_false(mixed $cond, string $message = '預期為 false'): void
{
    if ($cond) {
        fail($message);
    }
}

function assert_eq(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected != $actual) {
        fail(($message ? $message . '：' : '') . '預期 ' . var_export($expected, true) . '，實際 ' . var_export($actual, true));
    }
}

function assert_contains(string $needle, string $haystack, string $message = ''): void
{
    if (!str_contains($haystack, $needle)) {
        fail(($message ? $message . '：' : '') . "內容中找不到「{$needle}」" . snippet($haystack));
    }
}

function assert_not_contains(string $needle, string $haystack, string $message = ''): void
{
    if (str_contains($haystack, $needle)) {
        fail(($message ? $message . '：' : '') . "內容中不應出現「{$needle}」");
    }
}

function assert_status(int $expected, TestClient $c, string $message = ''): void
{
    if ($c->status !== $expected) {
        fail(($message ? $message . '：' : '') . "HTTP 狀態預期 {$expected}，實際 {$c->status}（{$c->url}）" . snippet($c->body));
    }
}

function snippet(string $html): string
{
    $text = trim(preg_replace('/\s+/u', ' ', strip_tags(preg_replace('~<(script|style|head)\b.*?</\1>~is', '', $html) ?? '')) ?? '');
    return $text === '' ? '' : "\n      頁面文字：" . mb_substr($text, 0, 300);
}

final class TestClient
{
    public string $base;
    public string $cookieFile;
    public int $status = 0;
    public string $body = '';
    public string $url = '';
    public array $headers = [];
    public ?string $csrf = null;

    public function __construct(?string $base = null)
    {
        $this->base = rtrim($base ?? (getenv('TEST_BASE_URL') ?: 'http://127.0.0.1:8100'), '/');
        $this->cookieFile = tempnam(sys_get_temp_dir(), 'txc');
    }

    public function __destruct()
    {
        @unlink($this->cookieFile);
    }

    public function get(string $path, array $query = [], bool $follow = true): self
    {
        $url = $this->absolute($path);
        if ($query) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
        }
        return $this->request('GET', $url, null, $follow);
    }

    /** POST 表單；$csrf=true 時自動補 _csrf（必要時先 GET 一頁取得 token） */
    public function post(string $path, array $data = [], bool $follow = true, bool $csrf = true): self
    {
        if ($csrf && !array_key_exists('_csrf', $data)) {
            if ($this->csrf === null) {
                $this->get('terms.php');
            }
            $data['_csrf'] = $this->csrf;
        }
        return $this->request('POST', $this->absolute($path), $data, $follow);
    }

    /** 帶 X-CSRF-Token 與 Accept: application/json 的請求，回傳解析後的 JSON */
    public function json(string $method, string $path, array $data = []): ?array
    {
        if ($this->csrf === null) {
            $this->get('terms.php');
        }
        $url = $this->absolute($path);
        if ($method === 'GET' && $data) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($data);
            $data = [];
        }
        $this->request($method, $url, $method === 'GET' ? null : $data, false, ['Accept: application/json', 'X-CSRF-Token: ' . $this->csrf]);
        $decoded = json_decode($this->body, true);
        return is_array($decoded) ? $decoded : null;
    }

    private function absolute(string $path): string
    {
        return preg_match('~^https?://~', $path) ? $path : $this->base . '/' . ltrim($path, '/');
    }

    private function request(string $method, string $url, ?array $data, bool $follow, array $extraHeaders = []): self
    {
        $ch = curl_init($url);
        $headers = [];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => $follow,
            CURLOPT_MAXREDIRS      => 10,
            CURLOPT_COOKIEJAR      => $this->cookieFile,
            CURLOPT_COOKIEFILE     => $this->cookieFile,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_HTTPHEADER     => $extraHeaders,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$headers) {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data ?? []));
        } elseif ($method !== 'GET') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
            if ($data !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
            }
        }
        $body = curl_exec($ch);
        if ($body === false) {
            $err = curl_error($ch);
            fail("HTTP 請求失敗：{$method} {$url}：{$err}");
        }
        $this->status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $this->url = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        $this->body = (string)$body;
        $this->headers = $headers;
        if (preg_match('/<meta name="csrf-token" content="([^"]+)"/', $this->body, $m)) {
            $this->csrf = html_entity_decode($m[1]);
        } elseif (preg_match('/name="_csrf" value="([^"]+)"/', $this->body, $m)) {
            $this->csrf = html_entity_decode($m[1]);
        }
        return $this;
    }

    /** 目前頁面的純文字（方便除錯與比對） */
    public function text(): string
    {
        return trim(preg_replace('/\s+/u', ' ', strip_tags($this->body)) ?? '');
    }
}

/** 從 mail log 找出寄給 $email 的最新一封信 */
function last_mail_to(string $email): ?array
{
    $file = mail_log_file();
    if (!is_file($file)) {
        return null;
    }
    $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    for ($i = count($lines) - 1; $i >= 0; $i--) {
        $m = json_decode($lines[$i], true);
        if (is_array($m) && strtolower($m['to'] ?? '') === strtolower($email)) {
            return $m;
        }
    }
    return null;
}

/** 從最新一封信取出 6 位數驗證碼 */
function mail_code_for(string $email): ?string
{
    $m = last_mail_to($email);
    if ($m && preg_match('/\b(\d{6})\b/', $m['body'], $mm)) {
        return $mm[1];
    }
    return null;
}

/** 建立已驗證的一般會員（直接寫資料庫）。回傳的陣列多一個 'password' 欄位。 */
function make_user(array $overrides = []): array
{
    static $n = 0;
    $n++;
    $password = $overrides['password'] ?? 'Passw0rd!';
    unset($overrides['password']);
    $data = array_merge([
        'email'      => 'u' . $n . '_' . bin2hex(random_bytes(4)) . '@test.edu.tw',
        'nickname'   => '測試使用者' . $n,
        'school'     => '測試大學',
        'department' => '資訊管理系',
        'role'       => 'user',
        'status'     => 'active',
    ], $overrides);
    $id = db_insert(
        'INSERT INTO users (email, password_hash, nickname, school, department, role, status, email_verified_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())',
        [$data['email'], password_hash($password, PASSWORD_DEFAULT), $data['nickname'], $data['school'], $data['department'], $data['role'], $data['status']]
    );
    $user = db_one('SELECT * FROM users WHERE id = ?', [$id]);
    $user['password'] = $password;
    return $user;
}

function make_admin(array $overrides = []): array
{
    return make_user(array_merge(['role' => 'admin', 'nickname' => '管理員'], $overrides));
}

/** 走完整登入流程（密碼＋信箱一次性驗證碼），回傳已登入的 TestClient */
function login_as(array $user, ?TestClient $client = null): TestClient
{
    $c = $client ?? new TestClient();
    $c->get('login.php');
    $c->post('login.php', ['email' => $user['email'], 'password' => $user['password'] ?? 'Passw0rd!']);
    if (!str_contains($c->url, 'login-otp.php')) {
        fail("登入第一步失敗（{$user['email']}），停在 {$c->url}" . snippet($c->body));
    }
    $code = mail_code_for($user['email']);
    if ($code === null) {
        fail("mail log 中找不到 {$user['email']} 的登入驗證碼");
    }
    $c->post('login-otp.php', ['code' => $code]);
    if (str_contains($c->url, 'login')) {
        fail("登入第二步失敗（{$user['email']}），停在 {$c->url}" . snippet($c->body));
    }
    return $c;
}

/** 建立一筆上架中商品（直接寫資料庫），方便訂單／檢舉等模組測試 */
function make_product(int $sellerId, array $overrides = []): array
{
    $data = array_merge([
        'isbn13'          => '9789863120001',
        'title'           => '測試用教科書',
        'authors'         => '測試作者',
        'publisher'       => '測試出版社',
        'edition'         => '第 3 版',
        'course_name'     => '資料庫系統',
        'professor'       => '王教授',
        'school'          => '測試大學',
        'condition_grade' => 'good',
        'price'           => 300,
        'trade_methods'   => 'meetup,shipping',
        'status'          => 'available',
        'data_source'     => 'manual',
    ], $overrides);
    $id = db_insert(
        'INSERT INTO products (seller_id, isbn13, title, authors, publisher, edition, course_name, professor, school, condition_grade, price, trade_methods, status, data_source)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$sellerId, $data['isbn13'], $data['title'], $data['authors'], $data['publisher'], $data['edition'], $data['course_name'], $data['professor'], $data['school'], $data['condition_grade'], $data['price'], $data['trade_methods'], $data['status'], $data['data_source']]
    );
    return db_one('SELECT * FROM products WHERE id = ?', [$id]);
}

/** 建立訂單（直接寫資料庫） */
function make_order(array $product, int $buyerId, string $status = 'pending', array $overrides = []): array
{
    $data = array_merge(['trade_method' => 'meetup', 'payment_method' => 'cash', 'trade_note' => '週三中午圖書館門口'], $overrides);
    $id = db_insert(
        'INSERT INTO orders (product_id, buyer_id, seller_id, price, trade_method, payment_method, trade_note, status,
                             confirmed_at, completed_at, cancelled_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [(int)$product['id'], $buyerId, (int)$product['seller_id'], (int)$product['price'], $data['trade_method'], $data['payment_method'], $data['trade_note'], $status,
         in_array($status, ['confirmed', 'completed'], true) ? now() : null,
         $status === 'completed' ? now() : null,
         $status === 'cancelled' ? now() : null]
    );
    return db_one('SELECT * FROM orders WHERE id = ?', [$id]);
}
