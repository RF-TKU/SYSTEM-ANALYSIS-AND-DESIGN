-- 二手教科書與共筆智慧媒合系統 V1.0 — 資料庫結構
-- 相容：MySQL 8.0+ / MariaDB 10.4+（XAMPP 內附 MariaDB 亦可）
-- 字元集：utf8mb4 / utf8mb4_unicode_ci
-- 時間欄位一律為台灣時間（連線時 SET time_zone = '+08:00'）
-- 金額一律為新臺幣整數（元），平台不經手金流，金額僅供紀錄

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS admin_logs;
DROP TABLE IF EXISTS notifications;
DROP TABLE IF EXISTS appeals;
DROP TABLE IF EXISTS reports;
DROP TABLE IF EXISTS reviews;
DROP TABLE IF EXISTS order_messages;
DROP TABLE IF EXISTS orders;
DROP TABLE IF EXISTS price_records;
DROP TABLE IF EXISTS wishlists;
DROP TABLE IF EXISTS notes;
DROP TABLE IF EXISTS products;
DROP TABLE IF EXISTS isbn_cache;
DROP TABLE IF EXISTS login_attempts;
DROP TABLE IF EXISTS email_codes;
DROP TABLE IF EXISTS users;

SET FOREIGN_KEY_CHECKS = 1;

-- 會員（管理員與一般會員共用，以 role 區分）
CREATE TABLE users (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  email             VARCHAR(191) NOT NULL,              -- 一律小寫，必須以 .edu.tw 結尾
  password_hash     VARCHAR(255) NOT NULL,
  nickname          VARCHAR(50)  NOT NULL,
  school            VARCHAR(100) NOT NULL,              -- 使用者自填
  department        VARCHAR(100) NOT NULL DEFAULT '',   -- 使用者自填
  role              ENUM('user','admin') NOT NULL DEFAULT 'user',
  status            ENUM('active','blocked') NOT NULL DEFAULT 'active',
  email_verified_at DATETIME NULL,
  blocked_reason    VARCHAR(255) NULL,
  blocked_at        DATETIME NULL,
  created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_email (email),
  KEY idx_users_role (role),
  KEY idx_users_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 信箱驗證碼／登入一次性驗證碼／重設密碼驗證碼（只存 HMAC 雜湊）
CREATE TABLE email_codes (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id     INT UNSIGNED NOT NULL,
  purpose     ENUM('verify_email','login','reset_password') NOT NULL,
  code_hash   CHAR(64) NOT NULL,
  attempts    TINYINT UNSIGNED NOT NULL DEFAULT 0,      -- 輸錯 5 次即失效
  expires_at  DATETIME NOT NULL,
  consumed_at DATETIME NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_codes_user_purpose (user_id, purpose, created_at),
  CONSTRAINT fk_codes_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 登入嘗試紀錄（防暴力破解）
CREATE TABLE login_attempts (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  email      VARCHAR(191) NOT NULL,
  ip         VARCHAR(45)  NOT NULL,
  success    TINYINT(1)   NOT NULL DEFAULT 0,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_attempts_email (email, created_at),
  KEY idx_attempts_ip (ip, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 書目 API 查詢快取（Google Books → Open Library）；found=0 代表查無資料
CREATE TABLE isbn_cache (
  isbn13         CHAR(13)     NOT NULL,
  found          TINYINT(1)   NOT NULL DEFAULT 0,
  title          VARCHAR(255) NOT NULL DEFAULT '',
  authors        VARCHAR(255) NOT NULL DEFAULT '',
  publisher      VARCHAR(255) NOT NULL DEFAULT '',
  published_date VARCHAR(20)  NOT NULL DEFAULT '',
  cover_url      VARCHAR(500) NULL,
  source         ENUM('google','openlibrary','demo','none') NOT NULL DEFAULT 'none',  -- demo = seed 示範假資料
  fetched_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (isbn13)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 二手書商品（Products）
CREATE TABLE products (
  id                      INT UNSIGNED NOT NULL AUTO_INCREMENT,
  seller_id               INT UNSIGNED NOT NULL,
  isbn13                  CHAR(13)     NOT NULL,
  title                   VARCHAR(255) NOT NULL,
  authors                 VARCHAR(255) NOT NULL DEFAULT '',
  publisher               VARCHAR(255) NOT NULL DEFAULT '',
  edition                 VARCHAR(50)  NOT NULL DEFAULT '',      -- 版次（賣家須確認）
  cover_url               VARCHAR(500) NULL,
  data_source             ENUM('google','openlibrary','manual','demo') NOT NULL DEFAULT 'manual', -- 書目來源標示（demo = 示範假資料）
  course_name             VARCHAR(100) NOT NULL DEFAULT '',      -- 課程名稱（教授＋課程媒合）
  professor               VARCHAR(50)  NOT NULL DEFAULT '',      -- 授課教授
  school                  VARCHAR(100) NOT NULL DEFAULT '',      -- 上架時複製賣家學校，供篩選
  condition_grade         ENUM('new','like_new','good','fair','poor') NOT NULL,
  has_notes               TINYINT(1)   NOT NULL DEFAULT 0,       -- 書內是否有筆記劃記
  price                   INT UNSIGNED NOT NULL,                 -- 售價（元，> 0）
  original_price          INT UNSIGNED NULL,                     -- 原價（選填，供規則估算）
  description             TEXT NULL,
  trade_methods           SET('meetup','shipping') NOT NULL,     -- 可接受的交易方式
  meetup_location         VARCHAR(100) NOT NULL DEFAULT '',      -- 建議面交地點
  status                  ENUM('available','reserved','sold','removed','taken_down') NOT NULL DEFAULT 'available',
  suggested_low           INT UNSIGNED NULL,                     -- 上架當下的建議區間（G3 回測用）
  suggested_high          INT UNSIGNED NULL,
  suggested_method        ENUM('history','rule') NULL,
  created_at              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_products_isbn (isbn13),
  KEY idx_products_status (status, created_at),
  KEY idx_products_seller (seller_id),
  KEY idx_products_course (course_name),
  KEY idx_products_professor (professor),
  CONSTRAINT fk_products_seller FOREIGN KEY (seller_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 共筆（免費分享；V1.0 不開放檔案上傳，只放外部連結＋文字說明）
CREATE TABLE notes (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id      INT UNSIGNED NOT NULL,
  title        VARCHAR(150) NOT NULL,
  course_name  VARCHAR(100) NOT NULL DEFAULT '',
  professor    VARCHAR(50)  NOT NULL DEFAULT '',
  school       VARCHAR(100) NOT NULL DEFAULT '',
  description  TEXT NULL,
  external_url VARCHAR(500) NOT NULL,                     -- 只允許 http/https
  status       ENUM('active','hidden','taken_down','removed') NOT NULL DEFAULT 'active',
               -- hidden = 被檢舉後自動隱藏、待管理員審查；taken_down = 確認違規下架；removed = 作者自行刪除
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_notes_status (status, created_at),
  KEY idx_notes_course (course_name),
  KEY idx_notes_user (user_id),
  CONSTRAINT fk_notes_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 願望清單（以 ISBN 或「教授＋課程」媒合）
CREATE TABLE wishlists (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id     INT UNSIGNED NOT NULL,
  isbn13      CHAR(13)     NULL,
  title_hint  VARCHAR(255) NOT NULL DEFAULT '',
  course_name VARCHAR(100) NOT NULL DEFAULT '',
  professor   VARCHAR(50)  NOT NULL DEFAULT '',
  max_price   INT UNSIGNED NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_wishlists_user (user_id),
  KEY idx_wishlists_isbn (isbn13),
  KEY idx_wishlists_course (course_name, professor),
  CONSTRAINT fk_wishlists_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 訂單（平台不經手金流，只記錄雙方約定的交易方式與付款方式）
-- 狀態：pending 待確認 → confirmed 已確認 → completed 已完成 / cancelled 已取消
CREATE TABLE orders (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  product_id     INT UNSIGNED NOT NULL,
  buyer_id       INT UNSIGNED NOT NULL,
  seller_id      INT UNSIGNED NOT NULL,
  price          INT UNSIGNED NOT NULL,                  -- 下單當下的商品價格快照
  trade_method   ENUM('meetup','shipping') NOT NULL,
  payment_method ENUM('cash','transfer','cod','other') NOT NULL,  -- 只做紀錄
  payment_note   VARCHAR(100) NOT NULL DEFAULT '',
  trade_note     VARCHAR(255) NOT NULL DEFAULT '',       -- 面交時間地點或物流方式（勿填完整地址）
  status         ENUM('pending','confirmed','completed','cancelled') NOT NULL DEFAULT 'pending',
  cancelled_by   INT UNSIGNED NULL,
  cancel_reason  VARCHAR(255) NULL,
  confirmed_at   DATETIME NULL,
  completed_at   DATETIME NULL,
  cancelled_at   DATETIME NULL,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_orders_product (product_id, status),
  KEY idx_orders_buyer (buyer_id, status),
  KEY idx_orders_seller (seller_id, status),
  CONSTRAINT fk_orders_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
  CONSTRAINT fk_orders_buyer FOREIGN KEY (buyer_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_orders_seller FOREIGN KEY (seller_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 訂單留言（買賣雙方約定細節；放鳥檢舉的佐證紀錄）
CREATE TABLE order_messages (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_id   INT UNSIGNED NOT NULL,
  sender_id  INT UNSIGNED NOT NULL,
  body       TEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_order_messages_order (order_id, created_at),
  CONSTRAINT fk_order_messages_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
  CONSTRAINT fk_order_messages_sender FOREIGN KEY (sender_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 雙向評價：只有「已完成」或「已取消」的訂單可以評價；每人每筆訂單限評一次
CREATE TABLE reviews (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_id      INT UNSIGNED NOT NULL,
  reviewer_id   INT UNSIGNED NOT NULL,
  reviewee_id   INT UNSIGNED NOT NULL,
  reviewer_role ENUM('buyer','seller') NOT NULL,
  rating        TINYINT UNSIGNED NOT NULL,                -- 1–5
  comment       VARCHAR(500) NOT NULL DEFAULT '',
  is_hidden     TINYINT(1) NOT NULL DEFAULT 0,            -- 管理員複查後可隱藏報復性評價
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_reviews_order_reviewer (order_id, reviewer_id),
  KEY idx_reviews_reviewee (reviewee_id, created_at),
  CONSTRAINT fk_reviews_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
  CONSTRAINT fk_reviews_reviewer FOREIGN KEY (reviewer_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_reviews_reviewee FOREIGN KEY (reviewee_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 檢舉（放鳥、交易糾紛、盜版／侵權…）
CREATE TABLE reports (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  reporter_id      INT UNSIGNED NOT NULL,
  target_type      ENUM('user','product','note','review','order') NOT NULL,
  target_id        INT UNSIGNED NOT NULL,
  reported_user_id INT UNSIGNED NULL,                    -- 被檢舉內容的擁有者（累計門檻用）
  order_id         INT UNSIGNED NULL,                    -- 放鳥／交易糾紛須附訂單
  reason           ENUM('no_show','dispute','infringement','fake_info','harassment','other') NOT NULL,
  detail           TEXT NOT NULL,
  status           ENUM('open','resolved','dismissed') NOT NULL DEFAULT 'open',
  resolution       VARCHAR(50) NULL,                     -- takedown / block_user / hide_review / warn / restore / none
  admin_note       TEXT NULL,
  handled_by       INT UNSIGNED NULL,
  handled_at       DATETIME NULL,
  created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_reports_status (status, created_at),
  KEY idx_reports_target (target_type, target_id),
  KEY idx_reports_reported_user (reported_user_id, status),
  CONSTRAINT fk_reports_reporter FOREIGN KEY (reporter_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 申訴（被封鎖、內容被下架、檢舉處理結果）
CREATE TABLE appeals (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id     INT UNSIGNED NOT NULL,
  appeal_type ENUM('block','takedown','report') NOT NULL,
  related_id  INT UNSIGNED NULL,                         -- 相關的商品／共筆／檢舉編號
  content     TEXT NOT NULL,
  status      ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  admin_reply TEXT NULL,
  handled_by  INT UNSIGNED NULL,
  handled_at  DATETIME NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_appeals_status (status, created_at),
  KEY idx_appeals_user (user_id),
  CONSTRAINT fk_appeals_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 站內通知（願望清單媒合、訂單狀態、檢舉結果…；Email 只寄驗證碼與重要通知）
CREATE TABLE notifications (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id    INT UNSIGNED NOT NULL,
  type       VARCHAR(30)  NOT NULL,
  message    VARCHAR(255) NOT NULL,
  link       VARCHAR(255) NULL,                          -- 站內相對路徑，例如 listing.php?id=3
  is_read    TINYINT(1)   NOT NULL DEFAULT 0,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_notifications_user (user_id, is_read, created_at),
  CONSTRAINT fk_notifications_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 成交價紀錄（價格建議的資料來源）
-- source：order = 平台訂單完成時寫入；simulated = 模擬資料（報告須標明）；imported = 外部公開成交價
CREATE TABLE price_records (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  isbn13          CHAR(13)     NOT NULL,
  price           INT UNSIGNED NOT NULL,
  condition_grade ENUM('new','like_new','good','fair','poor') NULL,
  source          ENUM('order','simulated','imported') NOT NULL,
  order_id        INT UNSIGNED NULL,
  sold_at         DATETIME     NOT NULL,
  note            VARCHAR(255) NOT NULL DEFAULT '',
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_price_records_isbn (isbn13, sold_at),
  UNIQUE KEY uq_price_records_order (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 管理員操作紀錄（封鎖、解除、下架、申訴處理…）
CREATE TABLE admin_logs (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  admin_id    INT UNSIGNED NOT NULL,
  action      VARCHAR(50)  NOT NULL,
  target_type VARCHAR(20)  NOT NULL,
  target_id   INT UNSIGNED NULL,
  detail      VARCHAR(500) NOT NULL DEFAULT '',
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_admin_logs_created (created_at),
  CONSTRAINT fk_admin_logs_admin FOREIGN KEY (admin_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
