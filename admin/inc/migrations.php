<?php
declare(strict_types=1);

/**
 * Versioned schema migrations for TruckPaper.
 *
 * Unlike schema.sql — a one-shot baseline that docker-compose and deploy tooling
 * apply to a brand-new database — migrations are a persistent, run-anytime
 * upgrade path: every step is recorded in `_migrations` and never reapplied, so
 * an existing database can be brought up to date with `php admin/inc/migrate.php`
 * and the same command is a no-op once current.
 *
 * Steps are plain PHP callables guarded by information_schema checks rather than
 * vendor-specific `ADD COLUMN IF NOT EXISTS`, so the same steps run on MariaDB
 * (docker-compose, local dev) and managed MySQL (Render/Aiven/PlanetScale).
 *
 * Usage (CLI):  php admin/inc/migrate.php [--fresh]
 * from code:    tp_migrations()->apply($pdo);  (tests drive this directly)
 */

/** Table existence check. */
function tp_tbl(PDO $db, string $table): bool
{
    $st = $db->prepare(
        'SELECT 1 FROM information_schema.tables
          WHERE table_schema = DATABASE() AND table_name = ?'
    );
    $st->execute([$table]);
    return $st->fetchColumn() !== false;
}

/** Column existence check. */
function tp_col(PDO $db, string $table, string $column): bool
{
    $st = $db->prepare(
        'SELECT 1 FROM information_schema.columns
          WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?'
    );
    $st->execute([$table, $column]);
    return $st->fetchColumn() !== false;
}

/** Index existence check (index_name given by our DDL). */
function tp_idx(PDO $db, string $table, string $index): bool
{
    $st = $db->prepare(
        'SELECT 1 FROM information_schema.statistics
          WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?'
    );
    $st->execute([$table, $index]);
    return $st->fetchColumn() !== false;
}

/** English-ish slug for URLs; mirrors the frontend slugify in js/app.js. */
function tp_slugify(string $raw): string
{
    static $tr = null;
    if ($tr === null) {
        $tr = [
            'À' => 'A', 'Á' => 'A', 'Â' => 'A', 'Ã' => 'A', 'Ä' => 'A', 'Å' => 'A', 'Ç' => 'C',
            'È' => 'E', 'É' => 'E', 'Ê' => 'E', 'Ë' => 'E', 'Ì' => 'I', 'Í' => 'I', 'Î' => 'I',
            'Ï' => 'I', 'Ñ' => 'N', 'Ò' => 'O', 'Ó' => 'O', 'Ô' => 'O', 'Õ' => 'O', 'Ö' => 'O',
            'Ø' => 'O', 'Ù' => 'U', 'Ú' => 'U', 'Û' => 'U', 'Ü' => 'U', 'Ý' => 'Y', 'ß' => 'ss',
            'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'ç' => 'c',
            'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ì' => 'i', 'í' => 'i', 'î' => 'i',
            'ï' => 'i', 'ñ' => 'n', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
            'ø' => 'o', 'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'ÿ' => 'y',
            'Œ' => 'oe', 'œ' => 'oe', 'Æ' => 'ae', 'æ' => 'ae', '&' => 'and',
        ];
    }
    $s = strtolower(strtr(html_entity_decode((string) $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $tr));
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    $s = trim((string) $s, '-');
    return $s === '' ? 'listing' : substr($s, 0, 200);
}

/** True if `slug` is claimed by another row in `table` (excluding $ignoreId). */
function tp_slug_taken(PDO $db, string $slug, ?int $ignoreId, string $table = 'listings'): bool
{
    if ($ignoreId === null) {
        $st = $db->prepare("SELECT 1 FROM `$table` WHERE slug = ? LIMIT 1");
        $st->execute([$slug]);
    } else {
        $st = $db->prepare("SELECT 1 FROM `$table` WHERE slug = ? AND id <> ? LIMIT 1");
        $st->execute([$slug, $ignoreId]);
    }
    return $st->fetchColumn() !== false;
}

final class TpMigrations
{
    /** @var array<int, array{id:string, label:string, run:callable}> */
    private array $steps = [];

    public function __construct()
    {
        $this->register();
    }

    private function step(string $id, string $label, callable $run): void
    {
        $this->steps[] = ['id' => $id, 'label' => $label, 'run' => $run];
    }

    /** Ordered upgrade steps. Each step may perform many guarded DDL changes. */
    private function register(): void
    {
        /* ————————————————— 001 — baseline ————————————————— */
        $this->step('001_baseline', 'Base tables (admin_users, listings, site_meta, users, password_resets)', function (PDO $db): void {
            $db->exec("CREATE TABLE IF NOT EXISTS admin_users (
              id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              username      VARCHAR(64)  NOT NULL UNIQUE,
              name          VARCHAR(128) NOT NULL DEFAULT '',
              email         VARCHAR(191) NOT NULL DEFAULT '',
              password_hash VARCHAR(255) NOT NULL,
              created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
              last_login    DATETIME NULL
            ) ENGINE=InnoDB");

            $db->exec("CREATE TABLE IF NOT EXISTS listings (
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
            ) ENGINE=InnoDB");

            $db->exec("CREATE TABLE IF NOT EXISTS site_meta (
              meta_key   VARCHAR(64) PRIMARY KEY,
              meta_value MEDIUMTEXT NOT NULL
            ) ENGINE=InnoDB");

            $db->exec("CREATE TABLE IF NOT EXISTS users (
              id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              first_name      VARCHAR(64)   NOT NULL DEFAULT '',
              last_name       VARCHAR(64)   NOT NULL DEFAULT '',
              email           VARCHAR(191)  NOT NULL UNIQUE,
              password_hash   VARCHAR(255)  NOT NULL,
              failed_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
              locked_until    DATETIME NULL,
              created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
              last_login      DATETIME NULL
            ) ENGINE=InnoDB");

            $db->exec("CREATE TABLE IF NOT EXISTS password_resets (
              id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              user_id    INT UNSIGNED NOT NULL,
              token_hash CHAR(64)     NOT NULL,
              expires_at DATETIME     NOT NULL,
              used       TINYINT(1)   NOT NULL DEFAULT 0,
              created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
              INDEX idx_token (token_hash),
              INDEX idx_user (user_id),
              CONSTRAINT fk_resets_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB");
        });

        /* ————————————————— 002 — listing search-support columns ————————————————— */
        $this->step('002_listing_search_columns', 'Searchable listing columns (slug, status, seller, specs mirrors, moderation)', function (PDO $db): void {
            $addCol = function (string $col, string $ddl) use ($db): void {
                if (!tp_col($db, 'listings', $col)) {
                    $db->exec("ALTER TABLE listings ADD COLUMN $col $ddl");
                }
            };
            $addCol('slug', "VARCHAR(220) NOT NULL DEFAULT '' AFTER id");
            $addCol('status', "VARCHAR(20) NOT NULL DEFAULT 'published' AFTER slug");
            $addCol('seller_id', 'INT UNSIGNED NULL AFTER status');
            $addCol('is_sold', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER seller_id');
            $addCol('mileage', 'INT NULL AFTER year');
            $addCol('horsepower', 'INT NULL AFTER mileage');
            $addCol('hours', 'INT NULL AFTER horsepower');
            $addCol('engine', "VARCHAR(120) NOT NULL DEFAULT '' AFTER hours");
            $addCol('transmission', "VARCHAR(120) NOT NULL DEFAULT '' AFTER engine");
            $addCol('fuel_type', "VARCHAR(60) NOT NULL DEFAULT '' AFTER transmission");
            $addCol('drive', "VARCHAR(60) NOT NULL DEFAULT '' AFTER fuel_type");
            $addCol('axle', "VARCHAR(40) NOT NULL DEFAULT '' AFTER drive");
            $addCol('weight_rating', "VARCHAR(80) NOT NULL DEFAULT '' AFTER axle");
            $addCol('approved_at', 'DATETIME NULL AFTER weight_rating');
            $addCol('reviewed_by', 'INT UNSIGNED NULL AFTER approved_at');

            /* Backfill slugs for rows created before the slug column existed.
             * Runs only while empty slugs remain and the unique index is absent,
             * so a retry after a mid-step failure converges safely. */
            if (!tp_idx($db, 'listings', 'idx_slug') && tp_col($db, 'listings', 'slug')) {
                $rows = $db->query('SELECT id, title, manufacturer, model, year FROM listings WHERE slug = \'\' OR slug IS NULL')->fetchAll();
                if ($rows) {
                    $taken = [];
                    foreach ($db->query('SELECT slug FROM listings WHERE slug <> \'\'') as $r) {
                        $taken[$r['slug']] = true;
                    }
                    $up = $db->prepare('UPDATE listings SET slug = ? WHERE id = ?');
                    $db->beginTransaction();
                    foreach ($rows as $r) {
                        $base = tp_slugify($r['title']);
                        if ($base === 'listing') {
                            $base = tp_slugify($r['manufacturer'] . '-' . $r['model'] . '-' . $r['year']);
                        }
                        $candidate = $base;
                        if (isset($taken[$candidate])) {
                            $candidate = $base . '-' . $r['id'];
                        }
                        $taken[$candidate] = true;
                        $up->execute([$candidate, $r['id']]);
                    }
                    $db->commit();
                }
            }

            if (!tp_idx($db, 'listings', 'idx_slug')) {
                $db->exec('CREATE UNIQUE INDEX idx_slug ON listings (slug)');
            }
            if (!tp_idx($db, 'listings', 'idx_status')) {
                $db->exec('CREATE INDEX idx_status ON listings (status)');
            }
            if (!tp_idx($db, 'listings', 'idx_seller')) {
                $db->exec('CREATE INDEX idx_seller ON listings (seller_id)');
            }
            if (!tp_idx($db, 'listings', 'idx_listing_sort')) {
                $db->exec('CREATE INDEX idx_listing_sort ON listings (status, price, created_at, id)');
            }
            if (!tp_idx($db, 'listings', 'idx_mileage')) {
                $db->exec('CREATE INDEX idx_mileage ON listings (mileage)');
            }
            if (!tp_idx($db, 'listings', 'idx_horsepower')) {
                $db->exec('CREATE INDEX idx_horsepower ON listings (horsepower)');
            }

            /* Customer accounts now carry a role: 'customer', 'seller', or
             * 'moderator' (staff that moderate without touching admin_users). */
            if (!tp_col($db, 'users', 'role')) {
                $db->exec("ALTER TABLE users ADD COLUMN role VARCHAR(16) NOT NULL DEFAULT 'customer' AFTER password_hash");
            }
        });

        /* ————————————————— 003 — marketplace tables ————————————————— */
        $this->step('003_marketplace_tables', 'Marketplace tables (dealers, images, inquiries, categories, makes, models, favorites, reports, audit, rate limits, app logs)', function (PDO $db): void {
            $db->exec("CREATE TABLE IF NOT EXISTS dealers (
              id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              user_id       INT UNSIGNED NULL,
              name          VARCHAR(200) NOT NULL,
              slug          VARCHAR(220) NOT NULL,
              phone         VARCHAR(64)  NOT NULL DEFAULT '',
              website       VARCHAR(255) NOT NULL DEFAULT '',
              email_contact VARCHAR(191) NOT NULL DEFAULT '',
              logo          VARCHAR(255) NOT NULL DEFAULT '',
              city          VARCHAR(120) NOT NULL DEFAULT '',
              state         VARCHAR(60)  NOT NULL DEFAULT '',
              bio           TEXT NULL,
              featured      TINYINT(1) NOT NULL DEFAULT 0,
              approved      TINYINT(1) NOT NULL DEFAULT 1,
              created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
              updated_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              UNIQUE KEY idx_dealer_slug (slug),
              KEY idx_dealer_user (user_id),
              CONSTRAINT fk_dealer_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB");

            $db->exec("CREATE TABLE IF NOT EXISTS listing_images (
              id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              listing_id BIGINT UNSIGNED NOT NULL,
              url        VARCHAR(600) NOT NULL,
              source     VARCHAR(16) NOT NULL DEFAULT 'remote',
              position   INT NOT NULL DEFAULT 0,
              is_main    TINYINT(1) NOT NULL DEFAULT 0,
              created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
              KEY idx_img_listing (listing_id),
              CONSTRAINT fk_img_listing FOREIGN KEY (listing_id) REFERENCES listings(id) ON DELETE CASCADE
            ) ENGINE=InnoDB");

            $db->exec("CREATE TABLE IF NOT EXISTS inquiries (
              id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              listing_id BIGINT UNSIGNED NOT NULL,
              dealer_id  INT UNSIGNED NULL,
              name       VARCHAR(120) NOT NULL,
              email      VARCHAR(191) NOT NULL,
              phone      VARCHAR(64)  NOT NULL DEFAULT '',
              message    TEXT NOT NULL,
              status     VARCHAR(20) NOT NULL DEFAULT 'new',
              ip_hash    CHAR(64) NOT NULL DEFAULT '',
              created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
              KEY idx_inq_listing (listing_id),
              KEY idx_inq_dealer (dealer_id),
              CONSTRAINT fk_inq_listing FOREIGN KEY (listing_id) REFERENCES listings(id) ON DELETE CASCADE
            ) ENGINE=InnoDB");

            $db->exec("CREATE TABLE IF NOT EXISTS categories (
              id   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              slug VARCHAR(120) NOT NULL,
              name VARCHAR(120) NOT NULL,
              ord  INT NOT NULL DEFAULT 0,
              UNIQUE KEY idx_cat_slug (slug)
            ) ENGINE=InnoDB");

            $db->exec("CREATE TABLE IF NOT EXISTS makes (
              id   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              slug VARCHAR(120) NOT NULL,
              name VARCHAR(120) NOT NULL,
              ord  INT NOT NULL DEFAULT 0,
              UNIQUE KEY idx_make_slug (slug)
            ) ENGINE=InnoDB");

            $db->exec("CREATE TABLE IF NOT EXISTS models (
              id      INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              make_id INT UNSIGNED NOT NULL,
              name    VARCHAR(120) NOT NULL,
              ord     INT NOT NULL DEFAULT 0,
              UNIQUE KEY idx_model_make_name (make_id, name),
              CONSTRAINT fk_model_make FOREIGN KEY (make_id) REFERENCES makes(id) ON DELETE CASCADE
            ) ENGINE=InnoDB");

            $db->exec("CREATE TABLE IF NOT EXISTS favorites (
              id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              user_id    INT UNSIGNED NOT NULL,
              listing_id BIGINT UNSIGNED NOT NULL,
              created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
              UNIQUE KEY idx_fav_user_listing (user_id, listing_id),
              KEY idx_fav_listing (listing_id),
              CONSTRAINT fk_fav_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
              CONSTRAINT fk_fav_listing FOREIGN KEY (listing_id) REFERENCES listings(id) ON DELETE CASCADE
            ) ENGINE=InnoDB");

            $db->exec("CREATE TABLE IF NOT EXISTS reports (
              id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              listing_id     BIGINT UNSIGNED NOT NULL,
              reporter_email VARCHAR(191) NOT NULL DEFAULT '',
              reason         VARCHAR(120) NOT NULL DEFAULT '',
              detail         TEXT NULL,
              status         VARCHAR(20) NOT NULL DEFAULT 'new',
              created_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
              KEY idx_rpt_listing (listing_id),
              KEY idx_rpt_status (status),
              CONSTRAINT fk_rpt_listing FOREIGN KEY (listing_id) REFERENCES listings(id) ON DELETE CASCADE
            ) ENGINE=InnoDB");

            $db->exec("CREATE TABLE IF NOT EXISTS audit_log (
              id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              actor_type  VARCHAR(16) NOT NULL DEFAULT 'admin',
              actor_id    INT UNSIGNED NULL,
              action      VARCHAR(64) NOT NULL,
              target_type VARCHAR(40) NOT NULL DEFAULT '',
              target_id   VARCHAR(64) NOT NULL DEFAULT '',
              detail      TEXT NULL,
              created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
              KEY idx_audit_target (target_type, target_id),
              KEY idx_audit_actor (actor_type, actor_id)
            ) ENGINE=InnoDB");

            $db->exec("CREATE TABLE IF NOT EXISTS rate_limits (
              bucket       VARCHAR(96) PRIMARY KEY,
              window_start BIGINT NOT NULL,
              count_       INT UNSIGNED NOT NULL DEFAULT 0,
              KEY idx_rate_window (window_start)
            ) ENGINE=InnoDB");

            $db->exec("CREATE TABLE IF NOT EXISTS app_logs (
              id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              level      VARCHAR(12) NOT NULL DEFAULT 'error',
              route      VARCHAR(255) NOT NULL DEFAULT '',
              message    TEXT NULL,
              created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
              KEY idx_applog_created (created_at)
            ) ENGINE=InnoDB");
        });

        /* ————————————————— 004 — listings.id auto-increment ———————————————————
         * The original listings table keyed rows by the upstream feed id and so
         * declared `id BIGINT UNSIGNED PRIMARY KEY` without AUTO_INCREMENT.
         * Seller-submitted listings have no upstream id, so inserts failed with
         * "Field 'id' doesn't have a default value". Make the column generate
         * its own id; pre-existing rows keep their explicit ids. */
        $this->step('004_listings_auto_increment', "Make listings.id AUTO_INCREMENT so new listings can be created", function (PDO $db): void {
            if (!tp_col($db, 'listings', 'id')) {
                return;
            }
            $extra = $db->query(
                "SELECT EXTRA FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'listings' AND COLUMN_NAME = 'id'"
            )->fetchColumn();
            if (is_string($extra) && stripos($extra, 'auto_increment') !== false) {
                return;
            }

            /* MariaDB refuses to modify a column that a foreign key references,
             * so temporarily drop the child constraints, change the column, and
             * put the constraints back exactly as they were. */
            $rows = $db->query(
                "SELECT kcu.TABLE_NAME, kcu.CONSTRAINT_NAME, kcu.COLUMN_NAME,
                        kcu.REFERENCED_COLUMN_NAME, rc.UPDATE_RULE, rc.DELETE_RULE
                   FROM information_schema.KEY_COLUMN_USAGE kcu
                   JOIN information_schema.REFERENTIAL_CONSTRAINTS rc
                     ON rc.CONSTRAINT_SCHEMA = kcu.CONSTRAINT_SCHEMA
                    AND rc.CONSTRAINT_NAME   = kcu.CONSTRAINT_NAME
                  WHERE kcu.TABLE_SCHEMA = DATABASE()
                    AND kcu.REFERENCED_TABLE_NAME = 'listings'
                  ORDER BY kcu.TABLE_NAME, kcu.CONSTRAINT_NAME, kcu.ORDINAL_POSITION"
            )->fetchAll();

            $fks = [];
            foreach ($rows as $r) {
                $k = $r['TABLE_NAME'] . '|' . $r['CONSTRAINT_NAME'];
                $fks[$k]['table']    = $r['TABLE_NAME'];
                $fks[$k]['name']     = $r['CONSTRAINT_NAME'];
                $fks[$k]['cols'][]   = $r['COLUMN_NAME'];
                $fks[$k]['refs'][]   = $r['REFERENCED_COLUMN_NAME'];
                $fks[$k]['delete']   = (string) $r['DELETE_RULE'];
                $fks[$k]['update']   = (string) $r['UPDATE_RULE'];
            }
            foreach ($fks as $fk) {
                $db->exec("ALTER TABLE `{$fk['table']}` DROP FOREIGN KEY `{$fk['name']}`");
            }

            $db->exec('ALTER TABLE listings MODIFY id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT');

            foreach ($fks as $fk) {
                $cols = '`' . implode('`, `', $fk['cols']) . '`';
                $refs = '`' . implode('`, `', $fk['refs']) . '`';
                $db->exec(
                    "ALTER TABLE `{$fk['table']}`
                       ADD CONSTRAINT `{$fk['name']}`
                       FOREIGN KEY ($cols) REFERENCES `listings` ($refs)
                       ON DELETE {$fk['delete']} ON UPDATE {$fk['update']}"
                );
            }
        });
    }

    /** @return list<string> step ids in order */
    public function ids(): array
    {
        return array_column($this->steps, 'id');
    }

    /** @return array{applied:list<string>,skipped:list<string>,pending:list<string>} */
    public function applied(PDO $db): array
    {
        if (!tp_tbl($db, '_migrations')) {
            return [];
        }
        return array_map('strval', $db->query('SELECT step_id FROM _migrations ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Apply every pending migration (each roughly atomically, but the whole
     * batch is NOT wrapped in one transaction — DDL commits implicitly on
     * MySQL/MariaDB anyway). Records each step in _migrations when done.
     *
     * @return array{applied:list<string>,already_applied:list<string>}
     */
    public function apply(PDO $db): array
    {
        $db->exec('CREATE TABLE IF NOT EXISTS _migrations (
            id        INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            step_id   VARCHAR(64) NOT NULL UNIQUE,
            applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB');

        $done = $this->applied($db);
        $applied = [];
        $already = [];
        foreach ($this->steps as $step) {
            if (in_array($step['id'], $done, true)) {
                $already[] = $step['id'];
                continue;
            }
            ($step['run'])($db);
            $st = $db->prepare('INSERT INTO _migrations (step_id) VALUES (?)');
            $st->execute([$step['id']]);
            $applied[] = $step['id'];
        }
        return ['applied' => $applied, 'already_applied' => $already];
    }

    /**
     * Drop every application table (used by the test harness on its throwaway
     * database and by `--fresh` locally). Never call against a live database.
     */
    public function dropAll(PDO $db): void
    {
        $db->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach (['_migrations', 'app_logs', 'rate_limits', 'audit_log', 'reports',
                  'favorites', 'models', 'makes', 'categories', 'inquiries',
                  'listing_images', 'dealers', 'password_resets', 'users',
                  'site_meta', 'listings', 'admin_users'] as $t) {
            if (tp_tbl($db, $t)) {
                $db->exec('DROP TABLE IF EXISTS `' . $t . '`');
            }
        }
        $db->exec('SET FOREIGN_KEY_CHECKS = 1');
    }
}

/** Shared singleton accessor. */
function tp_migrations(): TpMigrations
{
    static $m = null;
    return $m ??= new TpMigrations();
}