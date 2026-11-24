// A9 壓力測試：模擬多人同時「登入（含二步驟驗證）→ 搜尋 → 看商品 → 上架 → 下單 → 登出」
//
// 先執行：php scripts/loadtest_prepare.php --db=tx_load --reset     （產生 tests/k6/data/accounts.csv、products.csv）
// 伺服器：APP_ENV=testing TEST_FIXED_OTP=246810 MAIL_DRIVER=log DB_NAME=tx_load（詳見 tests/k6/README.md）
// 執行：  k6 run tests/k6/loadtest.js                                 （預設 50 VUs、3 分鐘、完整流程）
//         k6 run -e MODE=smoke -e VUS=5 -e DURATION=30s tests/k6/loadtest.js   （冒煙測試）
//
// 環境變數（都可省略）：
//   BASE_URL    網站網址，預設 http://127.0.0.1:8106（Apache 例如 http://localhost/textbook-exchange/public）
//   VUS         同時使用者數，預設 50（不可超過 accounts.csv 的帳號數，否則同一帳號會被兩個 VU 同時登入）
//   DURATION    持續時間，預設 3m；ITERATIONS 有設定時改為「每個 VU 跑固定次數」
//   ITERATIONS  每個 VU 的流程次數（例如 3）
//   MODE        full（預設）或 smoke
//   STEPS       自訂步驟（逗號分隔），覆寫 MODE：home,search,listing,sell,order,notifications,profile
//               登入與登出一定會執行
//   THINK_TIME  每一步之間的思考時間（秒），預設 1
//   OTP         固定驗證碼，預設 246810（必須與伺服器的 TEST_FIXED_OTP 相同）
//   DATA_DIR    CSV 資料夾（相對於本檔），預設 ./data

import http from 'k6/http';
import { check, group, sleep } from 'k6';
import { SharedArray } from 'k6/data';
import { Counter } from 'k6/metrics';
import exec from 'k6/execution';

const BASE = (__ENV.BASE_URL || 'http://127.0.0.1:8106').replace(/\/+$/, '');
const OTP = __ENV.OTP || '246810';
const MODE = (__ENV.MODE || 'full').toLowerCase();
const VUS = parseInt(__ENV.VUS || '50', 10);
const DURATION = __ENV.DURATION || '3m';
const ITERATIONS = parseInt(__ENV.ITERATIONS || '0', 10);
const THINK = parseFloat(__ENV.THINK_TIME || '1');
const DATA_DIR = (__ENV.DATA_DIR || './data').replace(/\/+$/, '');

const MODE_STEPS = {
  full: ['home', 'search', 'listing', 'sell', 'order'],
  smoke: ['home', 'notifications', 'profile'],
};
const STEPS = (__ENV.STEPS ? __ENV.STEPS.split(',') : (MODE_STEPS[MODE] || MODE_STEPS.full))
  .map((s) => s.trim())
  .filter((s) => s !== '');

// 搜尋關鍵字（與 loadtest_prepare.php 產生的書名、課程、教授對應）
const KEYWORDS = ['資料庫', '統計學', '會計', '經濟學', '計算機概論', '管理學', '微積分', '行銷', '作業系統', 'Python', '王教授', '9789571000008'];

function parseCsv(text) {
  const lines = text.replace(/^﻿/, '').split(/\r?\n/).filter((l) => l.trim() !== '');
  const header = lines.shift().split(',');
  return lines.map((line) => {
    // 產生的 CSV 欄位不含逗號；保險起見仍去掉外層雙引號
    const cells = line.split(',').map((c) => c.replace(/^"(.*)"$/, '$1').replace(/""/g, '"'));
    const row = {};
    header.forEach((h, i) => { row[h] = cells[i]; });
    return row;
  });
}

const accounts = new SharedArray('accounts', () => parseCsv(open(`${DATA_DIR}/accounts.csv`)));
const products = new SharedArray('products', () => parseCsv(open(`${DATA_DIR}/products.csv`)));

// 每一頁都設 p(95) < 10 秒的門檻，結果摘要會逐頁列出
const PAGE_TAGS = ['login_form', 'login', 'otp', 'logout'];
const STEP_PAGES = {
  home: ['home'],
  search: ['search'],
  listing: ['listing'],
  sell: ['sell_form', 'sell'],
  order: ['order_form', 'order'],
  notifications: ['notifications'],
  profile: ['profile'],
};
STEPS.forEach((s) => (STEP_PAGES[s] || []).forEach((p) => PAGE_TAGS.push(p)));

const thresholds = {
  'http_req_duration{expected_response:true}': ['p(95)<10000'],
  http_req_failed: ['rate<0.10'],
  checks: ['rate>0.90'],
};
PAGE_TAGS.forEach((p) => { thresholds[`http_req_duration{page:${p}}`] = ['p(95)<10000']; });

export const options = {
  scenarios: {
    users: ITERATIONS > 0
      ? { executor: 'per-vu-iterations', vus: VUS, iterations: ITERATIONS, maxDuration: '30m' }
      : { executor: 'constant-vus', vus: VUS, duration: DURATION },
  },
  thresholds,
  summaryTrendStats: ['avg', 'min', 'med', 'p(90)', 'p(95)', 'max'],
};

const flowCompleted = new Counter('flow_completed');
const flowAborted = new Counter('flow_aborted');

export function setup() {
  if (accounts.length < VUS) {
    console.warn(`accounts.csv 只有 ${accounts.length} 個帳號，少於 VUS=${VUS}；同一帳號會被多個 VU 同時使用，登入驗證碼會互相作廢。請用 --users=${VUS} 重新準備資料。`);
  }
  const r = http.get(`${BASE}/login.php`, { tags: { page: 'setup' } });
  if (r.status !== 200) {
    throw new Error(`無法連到 ${BASE}/login.php（HTTP ${r.status}），請確認伺服器已啟動`);
  }
  console.log(`BASE_URL=${BASE}  MODE=${MODE}  STEPS=${STEPS.join(',')}  VUS=${VUS}  ${ITERATIONS > 0 ? `ITERATIONS=${ITERATIONS}` : `DURATION=${DURATION}`}`);
  // 每次執行用不同的起點挑選要下單的商品，降低「同一買家重複下單同一商品」的機率
  return { offset: Math.floor(Math.random() * Math.max(1, products.length)) };
}

function csrfFrom(res) {
  const body = typeof res.body === 'string' ? res.body : '';
  const m = body.match(/<meta name="csrf-token" content="([^"]+)"/) || body.match(/name="_csrf" value="([^"]+)"/);
  return m ? m[1] : null;
}

function pause() {
  if (THINK > 0) {
    sleep(THINK * (0.5 + Math.random()));
  }
}

function isOk(res) {
  return res.status === 200 && !/Fatal error|Uncaught|Parse error/.test(res.body || '');
}

// 這個 VU 可下單的商品（排除自己上架的）
let myCandidates = null;
function candidateProducts(userId) {
  if (myCandidates === null) {
    myCandidates = products.filter((p) => p.seller_id !== String(userId)).map((p) => p.product_id);
  }
  return myCandidates;
}

export default function (data) {
  const vuIndex = exec.vu.idInTest - 1;
  const iter = exec.vu.iterationInScenario;
  const acc = accounts[vuIndex % accounts.length];
  const state = { token: null, listingId: null };

  // 每一輪都從未登入開始
  http.cookieJar().clear(BASE);

  // ---------- 1. 登入（密碼 → 信箱一次性驗證碼）
  const loggedIn = group('01 登入', () => {
    let r = http.get(`${BASE}/login.php`, { tags: { page: 'login_form' } });
    if (!check(r, { '登入頁 200': isOk })) return false;
    state.token = csrfFrom(r);

    r = http.post(`${BASE}/login.php`, { _csrf: state.token, email: acc.email, password: acc.password, next: 'index.php' }, { tags: { page: 'login' } });
    if (!check(r, { '密碼正確 → 進入驗證碼頁': (x) => isOk(x) && x.url.includes('login-otp.php') })) return false;
    state.token = csrfFrom(r) || state.token;

    r = http.post(`${BASE}/login-otp.php`, { _csrf: state.token, code: OTP }, { tags: { page: 'otp' } });
    if (!check(r, { '驗證碼正確 → 登入成功': (x) => isOk(x) && !x.url.includes('login') })) return false;
    state.token = csrfFrom(r) || state.token;
    return true;
  });
  if (!loggedIn) {
    flowAborted.add(1);
    pause();
    return;
  }
  pause();

  // 某一步失敗（checks 會記錄）也繼續做後面的步驟，最後一定登出
  for (const step of STEPS) {
    runStep(step, acc, state, data, vuIndex, iter);
    pause();
  }

  // ---------- 登出
  group('99 登出', () => {
    const r = http.post(`${BASE}/logout.php`, { _csrf: state.token }, { tags: { page: 'logout' } });
    check(r, { '登出成功 → 回登入頁': (x) => isOk(x) && x.url.includes('login.php') });
  });
  flowCompleted.add(1);
  pause();
}

function runStep(step, acc, state, data, vuIndex, iter) {
  switch (step) {
    case 'home':
      return group('02 首頁', () => {
        const r = http.get(`${BASE}/index.php`, { tags: { page: 'home' } });
        state.token = csrfFrom(r) || state.token;
        return check(r, { '首頁 200': isOk });
      });

    case 'search':
      return group('03 搜尋', () => {
        const kw = KEYWORDS[(vuIndex + iter) % KEYWORDS.length];
        const r = http.get(`${BASE}/search.php?q=${encodeURIComponent(kw)}`, { tags: { page: 'search' } });
        const ok = check(r, { '搜尋 200': isOk, '搜尋有結果（含商品連結）': (x) => /listing\.php\?id=\d+/.test(x.body || '') });
        const m = (r.body || '').match(/listing\.php\?id=(\d+)/);
        if (m) state.listingId = m[1];
        state.token = csrfFrom(r) || state.token;
        return ok;
      });

    case 'listing':
      return group('04 商品頁', () => {
        const ids = candidateProducts(acc.user_id);
        const id = state.listingId || ids[(vuIndex + iter) % ids.length];
        const r = http.get(`${BASE}/listing.php?id=${id}`, { tags: { page: 'listing' } });
        state.token = csrfFrom(r) || state.token;
        return check(r, { '商品頁 200': isOk });
      });

    case 'sell':
      return group('05 上架', () => {
        let r = http.get(`${BASE}/sell.php`, { tags: { page: 'sell_form' } });
        if (!check(r, { '上架頁 200': isOk })) return false;
        state.token = csrfFrom(r) || state.token;
        // 欄位名稱依 public/sell.php + src/listings.php 的 listing_form_input()
        const n = vuIndex * 1000 + iter;
        const body = [
          ['_csrf', state.token],
          ['action', 'submit'],
          ['isbn', '9789571000008'],
          ['title', `壓測上架 資料庫系統概論 #${n}`],
          ['authors', 'Abraham Silberschatz'],
          ['publisher', '東華書局'],
          ['edition', '第 7 版'],
          ['course_name', '資料庫系統'],
          ['professor', '王教授'],
          ['condition_grade', 'good'],
          ['has_notes', '1'],
          ['price', String(200 + (n % 200))],
          ['original_price', '800'],
          ['description', 'k6 壓測自動上架的測試資料'],
          ['trade_methods[]', 'meetup'],
          ['trade_methods[]', 'shipping'],
          ['meetup_location', '圖書館一樓大門'],
          ['edition_confirmed', '1'],
          ['genuine', '1'],
        ].map(([k, v]) => `${encodeURIComponent(k)}=${encodeURIComponent(v)}`).join('&');
        r = http.post(`${BASE}/sell.php`, body, {
          headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
          tags: { page: 'sell' },
        });
        state.token = csrfFrom(r) || state.token;
        return check(r, { '上架成功 → 商品頁': (x) => isOk(x) && /listing\.php\?id=\d+/.test(x.url) });
      });

    case 'order':
      return group('06 下單', () => {
        const ids = candidateProducts(acc.user_id);
        // 同一個 VU 每一輪換一個商品（order-new.php 不允許同一買家對同一商品重複下單）
        const pid = ids[(data.offset + vuIndex * 37 + iter) % ids.length];
        let r = http.get(`${BASE}/order-new.php?product_id=${pid}`, { tags: { page: 'order_form' } });
        if (!check(r, { '下單頁 200': isOk })) return false;
        state.token = csrfFrom(r) || state.token;
        r = http.post(`${BASE}/order-new.php?product_id=${pid}`, {
          _csrf: state.token,
          trade_method: 'meetup',
          payment_method: 'cash',
          payment_note: '面交時付現',
          trade_note: '週三中午 12:10 圖書館一樓大門',
          message: 'k6 壓測自動下單',
        }, { tags: { page: 'order' } });
        state.token = csrfFrom(r) || state.token;
        return check(r, { '下單成功 → 訂單頁': (x) => isOk(x) && /order\.php\?id=\d+/.test(x.url) });
      });

    case 'notifications':
      return group('07 通知', () => {
        const r = http.get(`${BASE}/notifications.php`, { tags: { page: 'notifications' } });
        state.token = csrfFrom(r) || state.token;
        return check(r, { '通知頁 200': (x) => isOk(x) && !x.url.includes('login.php') });
      });

    case 'profile':
      return group('08 我的帳號', () => {
        const r = http.get(`${BASE}/profile.php`, { tags: { page: 'profile' } });
        state.token = csrfFrom(r) || state.token;
        return check(r, { '我的帳號頁 200': (x) => isOk(x) && (x.body || '').includes(acc.email) });
      });

    default:
      console.warn(`未知的步驟：${step}`);
      return true;
  }
}
