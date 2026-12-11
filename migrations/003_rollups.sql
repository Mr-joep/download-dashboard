-- Summary tables for the panel, so its totals and "top X" lists never have to
-- read the whole `downloads` log. Filled incrementally by StatsRollup::catchUp()
-- (every panel page load) and backfilled once with:  php bin/rebuild-stats.php
--
-- Run once on an existing database:
--   mysql -u dow -p dow < migrations/003_rollups.sql

-- One row per day: totals for the overview, pagination and all charts.
CREATE TABLE IF NOT EXISTS daily_stats (
    day               DATE            NOT NULL,
    requests          BIGINT UNSIGNED NOT NULL DEFAULT 0,
    downloads         BIGINT UNSIGNED NOT NULL DEFAULT 0,  -- counted = 1
    not_found         BIGINT UNSIGNED NOT NULL DEFAULT 0,  -- status = 404
    bots              BIGINT UNSIGNED NOT NULL DEFAULT 0,  -- is_bot = 1
    suspicious        BIGINT UNSIGNED NOT NULL DEFAULT 0,  -- is_suspicious = 1
    bot_or_suspicious BIGINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 404s per path ("most requested missing paths").
CREATE TABLE IF NOT EXISTS path_stats (
    path      VARCHAR(500)    NOT NULL,
    hits      BIGINT UNSIGNED NOT NULL DEFAULT 0,
    last_seen DATETIME        NOT NULL,
    PRIMARY KEY (path),
    KEY idx_hits (hits)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Requests and counted downloads per IP ("Top IPs").
CREATE TABLE IF NOT EXISTS ip_stats (
    ip        VARCHAR(45)     NOT NULL,
    requests  BIGINT UNSIGNED NOT NULL DEFAULT 0,
    downloads BIGINT UNSIGNED NOT NULL DEFAULT 0,
    last_seen DATETIME        NOT NULL,
    PRIMARY KEY (ip),
    KEY idx_top (downloads, requests)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Highest downloads.id already counted into the tables above.
INSERT IGNORE INTO settings (name, value) VALUES ('rollup_last_id', '0');

UPDATE settings SET value = '3' WHERE name = 'schema_version';
