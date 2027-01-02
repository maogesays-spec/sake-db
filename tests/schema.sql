-- 杉玉錄資料庫（MariaDB 10.4+／MySQL 8.0.16+）
-- 原則：areas、breweries、brands、sakes 的編號就是公開網址，沿用原編號，不使用自動編號。
-- seq＝原始檔案中的順序；核心資料 seq 為 NULL 代表 Sakenowa 已移除（保留紀錄，但不輸出）。
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS areas (
  id INT NOT NULL PRIMARY KEY, seq INT NULL,
  name VARCHAR(100) NOT NULL, zh VARCHAR(100) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS breweries (
  id INT NOT NULL PRIMARY KEY, seq INT NULL, area_id INT NOT NULL,
  name VARCHAR(200) NOT NULL, zh VARCHAR(200) NOT NULL,
  KEY (area_id), CONSTRAINT fk_brewery_area FOREIGN KEY (area_id) REFERENCES areas(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS brands (
  id INT NOT NULL PRIMARY KEY, seq INT NULL, brewery_id INT NOT NULL,
  name VARCHAR(200) NOT NULL, zh VARCHAR(200) NOT NULL,
  KEY (brewery_id), CONSTRAINT fk_brand_brewery FOREIGN KEY (brewery_id) REFERENCES breweries(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 人工整理的銘柄補充；與 Sakenowa 欄位分開，每月更新不會蓋掉
CREATE TABLE IF NOT EXISTS brand_extras (
  brand_id INT NOT NULL PRIMARY KEY, seq INT NOT NULL,
  image VARCHAR(500) NOT NULL DEFAULT '', image_credit VARCHAR(300) NOT NULL DEFAULT '',
  description MEDIUMTEXT NOT NULL, source VARCHAR(500) NOT NULL DEFAULT '',
  tw_price VARCHAR(100) NOT NULL DEFAULT '', tw_avail VARCHAR(30) NOT NULL DEFAULT ''
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS flavor_tags (
  id INT NOT NULL PRIMARY KEY, seq INT NULL, tag VARCHAR(100) NOT NULL, zh VARCHAR(100) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS flavor_charts (
  brand_id INT NOT NULL PRIMARY KEY, seq INT NULL,
  f1 DOUBLE NOT NULL, f2 DOUBLE NOT NULL, f3 DOUBLE NOT NULL, f4 DOUBLE NOT NULL, f5 DOUBLE NOT NULL, f6 DOUBLE NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 標籤順序有意義（API 只取前幾個），用 pos 保留；brand_tag_lists 記錄「有列入但沒有標籤」的銘柄
CREATE TABLE IF NOT EXISTS brand_tag_lists (
  brand_id INT NOT NULL PRIMARY KEY, seq INT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS brand_flavor_tags (
  brand_id INT NOT NULL, pos INT NOT NULL, tag_id INT NOT NULL, PRIMARY KEY (brand_id, pos), KEY (tag_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- area_id = -1：全國榜；其他為各地區榜。逐月累積，不覆蓋舊月份
CREATE TABLE IF NOT EXISTS rankings (
  ym CHAR(6) NOT NULL, area_id INT NOT NULL, seq INT NOT NULL,
  rank_no INT NOT NULL, brand_id INT NOT NULL, score DOUBLE NOT NULL,
  PRIMARY KEY (ym, area_id, seq), UNIQUE KEY uq_rank_brand (ym, area_id, brand_id), KEY (brand_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS ranking_areas (
  ym CHAR(6) NOT NULL, area_id INT NOT NULL, seq INT NOT NULL, PRIMARY KEY (ym, area_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS awards (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, seq INT NOT NULL,
  year INT NULL, competition VARCHAR(100) NOT NULL, award VARCHAR(200) NOT NULL,
  brand VARCHAR(200) NOT NULL DEFAULT '', brand_zh VARCHAR(200) NOT NULL DEFAULT '',
  brewery VARCHAR(200) NOT NULL DEFAULT '', brewery_zh VARCHAR(200) NOT NULL DEFAULT '',
  prefecture VARCHAR(50) NOT NULL DEFAULT '', brand_id INT NULL,
  product VARCHAR(300) NOT NULL DEFAULT '', category VARCHAR(200) NOT NULL DEFAULT '',
  source VARCHAR(500) NOT NULL DEFAULT '', note VARCHAR(1000) NOT NULL DEFAULT '', KEY (year), KEY (brand_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sakes (
  id VARCHAR(10) NOT NULL PRIMARY KEY, seq INT NOT NULL, brand_id INT NOT NULL, name VARCHAR(200) NOT NULL, -- 編號：銘柄 6 位＋流水號 3 位（例 003338-001）
  jan VARCHAR(14) NOT NULL DEFAULT '', -- JAN 條碼（選填）
  grade VARCHAR(30) NOT NULL DEFAULT '', score INT NULL, polish INT NULL, price VARCHAR(100) NOT NULL DEFAULT '',
  tasted_on VARCHAR(10) NOT NULL DEFAULT '', featured TINYINT(1) NOT NULL DEFAULT 0,
  notes MEDIUMTEXT NOT NULL, image VARCHAR(500) NOT NULL DEFAULT '', video VARCHAR(500) NOT NULL DEFAULT '',
  abv VARCHAR(10) NOT NULL DEFAULT '', ml INT NULL, rice VARCHAR(100) NOT NULL DEFAULT '', -- 酒精度（例 15、15-16）、容量、使用米
  summary VARCHAR(300) NOT NULL DEFAULT '',                                                -- 簡易描述（酒款卡與酒款頁共用）
  comment VARCHAR(300) NOT NULL DEFAULT '', comment_on TINYINT(1) NOT NULL DEFAULT 0,       -- 毛哥評論：有寫且打開才公開
  status VARCHAR(10) NOT NULL DEFAULT 'live', seen INT NOT NULL DEFAULT 0,                 -- pending＝拍酒標辨識自動建的草稿，覆核後才上架；seen＝被拍到幾次
  smv VARCHAR(10) NOT NULL DEFAULT '', acidity VARCHAR(10) NOT NULL DEFAULT '', yeast VARCHAR(100) NOT NULL DEFAULT '', -- 日本酒度、酸度、酵母
  taste VARCHAR(200) NOT NULL DEFAULT '',                                                   -- 味道 7 軸（酒結び估算，JSON）
  source VARCHAR(10) NOT NULL DEFAULT '', source_id VARCHAR(20) NOT NULL DEFAULT ''        -- 資料來源：空白＝自建、musubi＝酒結び（CC BY 4.0）
  , edited_at DATETIME NULL, touched_at DATETIME NULL, batch VARCHAR(100) NOT NULL DEFAULT '', name_ja VARCHAR(200) NOT NULL DEFAULT '', image_by VARCHAR(10) NOT NULL DEFAULT ''                                      -- 後台：最近人工編輯、最近匯入異動
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 店家：review_status 是審核狀態，enabled 是上下架，兩者都通過才公開
CREATE TABLE IF NOT EXISTS shops (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, seq INT NOT NULL,
  review_status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  review_lock VARCHAR(300) NOT NULL DEFAULT '',            -- 有內容＝鎖住，不能通過（例：地址衝突）
  reviewed_by VARCHAR(100) NOT NULL DEFAULT '', reviewed_at DATETIME NULL, review_note VARCHAR(1000) NOT NULL DEFAULT '',
  enabled TINYINT(1) NOT NULL DEFAULT 0, date_from DATE NULL, date_until DATE NULL,
  name VARCHAR(200) NOT NULL, type VARCHAR(30) NOT NULL, city VARCHAR(20) NOT NULL, district VARCHAR(30) NOT NULL DEFAULT '',
  address VARCHAR(300) NOT NULL DEFAULT '', address_key VARCHAR(191) NOT NULL,   -- 比對用：台／臺統一、去空白
  url VARCHAR(500) NOT NULL DEFAULT '', phone VARCHAR(50) NOT NULL DEFAULT '',
  phone_public TINYINT(1) NOT NULL DEFAULT 1,              -- 手機預設 0：不輸出到網站、API、LINE
  note VARCHAR(1000) NOT NULL DEFAULT '', lat DECIMAL(9,6) NULL, lng DECIMAL(9,6) NULL,
  geo_text VARCHAR(60) NOT NULL DEFAULT '', geo_source VARCHAR(100) NOT NULL DEFAULT '', geo_checked_at DATETIME NULL,
  tier ENUM('免費','推薦','精選') NOT NULL DEFAULT '免費', sort_order INT NULL,
  intro VARCHAR(300) NOT NULL DEFAULT '', image VARCHAR(500) NOT NULL DEFAULT '',
  source VARCHAR(50) NOT NULL DEFAULT '', source_url VARCHAR(500) NOT NULL DEFAULT '', confidence VARCHAR(10) NOT NULL DEFAULT '',
  verification_status VARCHAR(200) NOT NULL DEFAULT '', desk_checked_at DATE NULL, last_verified_at DATE NULL,
  brands_raw VARCHAR(1000) NOT NULL DEFAULT '',
  UNIQUE KEY uq_shop_address (address_key), KEY (review_status, enabled),
  CONSTRAINT ck_locked_not_approved CHECK (review_lock = '' OR review_status <> 'approved')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 庫存、價格只供內部使用，不輸出到網站、API、LINE
CREATE TABLE IF NOT EXISTS shop_brands (
  shop_id INT NOT NULL, brand_id INT NOT NULL, pos INT NOT NULL,
  stock_status ENUM('unknown','in_stock','out_of_stock') NOT NULL DEFAULT 'unknown', price VARCHAR(100) NOT NULL DEFAULT '', checked_at DATETIME NULL,
  sort_order INT NULL, sponsored TINYINT(1) NOT NULL DEFAULT 0,   -- 這支酒的店家順序（小的在前）、是否贊助；舊資料庫由後台「哪裡買排序」自動補上
  PRIMARY KEY (shop_id, brand_id), CONSTRAINT fk_sb_shop FOREIGN KEY (shop_id) REFERENCES shops(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 新檔案與現有資料不同、或需要人判斷的地方：不自動覆蓋，由審核者選擇
CREATE TABLE IF NOT EXISTS shop_suggestions (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, shop_id INT NOT NULL, field VARCHAR(30) NOT NULL,
  current_value VARCHAR(1000) NOT NULL DEFAULT '', proposed_value VARCHAR(1000) NOT NULL DEFAULT '', reason VARCHAR(300) NOT NULL DEFAULT '',
  status ENUM('open','accepted','dismissed') NOT NULL DEFAULT 'open', decided_by VARCHAR(100) NOT NULL DEFAULT '', decided_at DATETIME NULL,
  UNIQUE KEY uq_suggestion (shop_id, field), CONSTRAINT fk_ss_shop FOREIGN KEY (shop_id) REFERENCES shops(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS guides (
  id VARCHAR(64) NOT NULL PRIMARY KEY, slug VARCHAR(191) NOT NULL, title VARCHAR(300) NOT NULL,
  category VARCHAR(20) NOT NULL DEFAULT 'guide', status ENUM('draft','published') NOT NULL DEFAULT 'draft',
  publish_at VARCHAR(40) NOT NULL DEFAULT '', date_text VARCHAR(40) NOT NULL DEFAULT '', updated_text VARCHAR(40) NOT NULL DEFAULT '',
  summary TEXT NOT NULL, cover VARCHAR(500) NOT NULL DEFAULT '', cover_alt VARCHAR(500) NOT NULL DEFAULT '', body MEDIUMTEXT NOT NULL,
  ranking TINYINT(1) NOT NULL DEFAULT 0, seo_title VARCHAR(300) NOT NULL DEFAULT '', seo_description TEXT NOT NULL, author VARCHAR(100) NOT NULL DEFAULT '',
  KEY (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS guide_faqs (
  guide_id VARCHAR(64) NOT NULL, pos INT NOT NULL, q VARCHAR(500) NOT NULL, a TEXT NOT NULL, PRIMARY KEY (guide_id, pos),
  CONSTRAINT fk_gf FOREIGN KEY (guide_id) REFERENCES guides(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS guide_brands (
  guide_id VARCHAR(64) NOT NULL, pos INT NOT NULL, brand_id INT NOT NULL, PRIMARY KEY (guide_id, pos),
  CONSTRAINT fk_gb FOREIGN KEY (guide_id) REFERENCES guides(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS guide_related (
  guide_id VARCHAR(64) NOT NULL, pos INT NOT NULL, related_id VARCHAR(64) NOT NULL, PRIMARY KEY (guide_id, pos),
  CONSTRAINT fk_gr FOREIGN KEY (guide_id) REFERENCES guides(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS guide_slug_history (
  old_slug VARCHAR(191) NOT NULL PRIMARY KEY, guide_id VARCHAR(64) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 網站設定（社群、LINE、GA）
CREATE TABLE IF NOT EXISTS settings (
  k VARCHAR(50) NOT NULL PRIMARY KEY, v MEDIUMTEXT NOT NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS admin_users (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, username VARCHAR(100) NOT NULL UNIQUE, password_hash VARCHAR(255) NOT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS login_attempts (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, username VARCHAR(100) NOT NULL, KEY (username, at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS audit_log (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, username VARCHAR(100) NOT NULL,
  action VARCHAR(50) NOT NULL, target VARCHAR(100) NOT NULL, before_json MEDIUMTEXT NULL, after_json MEDIUMTEXT NULL, KEY (target)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 唯一的公開出口：網站、API、LINE 都只能讀這個 view。待審核、退回、下架、鎖住的店與不公開的手機都不會出現
CREATE OR REPLACE SQL SECURITY INVOKER VIEW public_shops AS
SELECT id, seq, date_from, date_until, name, type, city, address, url,
  CASE WHEN phone_public = 1 THEN phone ELSE '' END AS phone,
  note, geo_text, tier, sort_order, intro, image
FROM shops WHERE review_status = 'approved' AND enabled = 1 AND review_lock = '';
