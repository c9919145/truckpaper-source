-- TruckPaper admin schema (MariaDB 10.4+, XAMPP).
--
-- This file is a plain SQL script, NOT PHP. Apply it with the mysql client:
--   /Applications/XAMPP/xamppfiles/bin/mysql --socket=/Users/macbook/.trucking-db/mysql.sock -u root < admin/inc/schema.sql
--
-- The CREATE DATABASE / USE pair below is deliberate and load-bearing:
-- docker-compose.yml mounts this file into /docker-entrypoint-initdb.d, and the
-- official MariaDB entrypoint pipes it to the client WITHOUT selecting a
-- database. Without these two lines the bootstrap would fail with
-- "No database selected".
--
-- CONSEQUENCE: the database name here must match TP_DB_NAME. They are kept in
-- sync by defaulting every environment variable to "truckpaper". If you rename
-- the database, change BOTH this file and TP_DB_NAME, otherwise the app will
-- connect to an empty database while the tables quietly land somewhere else.
CREATE DATABASE IF NOT EXISTS truckpaper CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE truckpaper;

CREATE TABLE IF NOT EXISTS admin_users (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username      VARCHAR(64)  NOT NULL UNIQUE,
  name          VARCHAR(128) NOT NULL DEFAULT '',
  email         VARCHAR(191) NOT NULL DEFAULT '',
  password_hash VARCHAR(255) NOT NULL,
  created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  last_login    DATETIME NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS listings (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  ord           INT NOT NULL DEFAULT 0,
  data          MEDIUMTEXT NOT NULL,
  title         VARCHAR(255)  NOT NULL DEFAULT '',
  category      VARCHAR(120)  NOT NULL DEFAULT 'Sleeper Trucks',
  manufacturer  VARCHAR(120)  NOT NULL DEFAULT '',
  model         VARCHAR(120)  NOT NULL DEFAULT '',
  year          VARCHAR(10)   NOT NULL DEFAULT '',
  price         DECIMAL(14,2) NULL,
  condition_name VARCHAR(40)  NOT NULL DEFAULT '',
  state_name    VARCHAR(60)   NOT NULL DEFAULT '',
  location      VARCHAR(200)  NOT NULL DEFAULT '',
  dealer        VARCHAR(200)  NOT NULL DEFAULT '',
  vin           VARCHAR(64)   NOT NULL DEFAULT '',
  updated       VARCHAR(80)   NOT NULL DEFAULT '',
  -- Provenance: what a row is, where it came from, and whether reuse is allowed.
  -- Rows that are not authorized never count toward the legitimate-listing goal.
  data_origin       VARCHAR(24)  NOT NULL DEFAULT 'unknown',
  source_name       VARCHAR(120) NOT NULL DEFAULT '',
  source_url        VARCHAR(600) NOT NULL DEFAULT '',
  source_authorized TINYINT(1)   NOT NULL DEFAULT 0,
  availability      VARCHAR(20)  NOT NULL DEFAULT 'available',
  imported_at       DATETIME NULL,
  last_seen_at      DATETIME NULL,
  expires_at        DATETIME NULL,
  dedupe_hash       CHAR(40)     NOT NULL DEFAULT '',
  isAT          TINYINT NULL,
  isEF          TINYINT NULL,
  isFeatured    TINYINT NULL,
  isPremium     TINYINT NULL,
  created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_category (category),
  INDEX idx_manufacturer (manufacturer),
  INDEX idx_title (title),
  INDEX idx_ord (ord)
) ENGINE=InnoDB;

-- Authorized data sources. The importer refuses rows unless the selected source
-- is marked authorized and carries a license/feed reference.
CREATE TABLE IF NOT EXISTS import_sources (
  id                   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name                 VARCHAR(160) NOT NULL,
  slug                 VARCHAR(180) NOT NULL,
  url                  VARCHAR(600) NOT NULL DEFAULT '',
  authorization_status VARCHAR(24)  NOT NULL DEFAULT 'unavailable',
  license_reference    VARCHAR(255) NOT NULL DEFAULT '',
  notes                TEXT NULL,
  active               TINYINT(1) NOT NULL DEFAULT 1,
  created_at           TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at           TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY idx_source_slug (slug)
) ENGINE=InnoDB;

-- One row per import attempt (dry runs included) so the dashboard can show
-- history, failures, and whether an import was authorized.
CREATE TABLE IF NOT EXISTS import_runs (
  id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  source_id        INT UNSIGNED NULL,
  source_name      VARCHAR(160) NOT NULL DEFAULT '',
  source_authorized TINYINT(1) NOT NULL DEFAULT 0,
  file_name        VARCHAR(255) NOT NULL DEFAULT '',
  file_hash        CHAR(64) NOT NULL DEFAULT '',
  file_format      VARCHAR(12) NOT NULL DEFAULT '',
  dry_run          TINYINT(1) NOT NULL DEFAULT 0,
  status           VARCHAR(20) NOT NULL DEFAULT 'running',
  total_rows       INT UNSIGNED NOT NULL DEFAULT 0,
  imported         INT UNSIGNED NOT NULL DEFAULT 0,
  updated          INT UNSIGNED NOT NULL DEFAULT 0,
  skipped_duplicate INT UNSIGNED NOT NULL DEFAULT 0,
  failed           INT UNSIGNED NOT NULL DEFAULT 0,
  missing_fields   INT UNSIGNED NOT NULL DEFAULT 0,
  notes            TEXT NULL,
  started_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  finished_at      DATETIME NULL,
  created_by       INT UNSIGNED NULL,
  KEY idx_run_started (started_at),
  KEY idx_run_status (status)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS import_errors (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  run_id       BIGINT UNSIGNED NOT NULL,
  row_number   INT UNSIGNED NOT NULL DEFAULT 0,
  external_id  VARCHAR(120) NOT NULL DEFAULT '',
  field_name   VARCHAR(80) NOT NULL DEFAULT '',
  message      VARCHAR(500) NOT NULL DEFAULT '',
  raw_data     MEDIUMTEXT NULL,
  created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  KEY idx_error_run (run_id),
  CONSTRAINT fk_import_error_run FOREIGN KEY (run_id) REFERENCES import_runs(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS site_meta (
  meta_key   VARCHAR(64) PRIMARY KEY,
  meta_value MEDIUMTEXT NOT NULL
) ENGINE=InnoDB;

-- Customer accounts for the public /api/auth/* seam (js/auth.js).
CREATE TABLE IF NOT EXISTS users (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  first_name      VARCHAR(64)   NOT NULL DEFAULT '',
  last_name       VARCHAR(64)   NOT NULL DEFAULT '',
  email           VARCHAR(191)  NOT NULL UNIQUE,
  password_hash   VARCHAR(255)  NOT NULL,
  failed_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  locked_until    DATETIME NULL,
  created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  last_login      DATETIME NULL
) ENGINE=InnoDB;

-- One-time password-reset tokens (stored hashed; never the raw token).
CREATE TABLE IF NOT EXISTS password_resets (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id    INT UNSIGNED NOT NULL,
  token_hash CHAR(64)     NOT NULL,
  expires_at DATETIME     NOT NULL,
  used       TINYINT(1)   NOT NULL DEFAULT 0,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_token (token_hash),
  INDEX idx_user (user_id),
  CONSTRAINT fk_resets_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;