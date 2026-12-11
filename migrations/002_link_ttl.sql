-- Download node: per-file lifetime of the signed download link.
-- Run once on an existing database:
--   mysql -u dow -p dow < migrations/002_link_ttl.sql

ALTER TABLE files
    ADD COLUMN link_ttl INT UNSIGNED NULL AFTER missing;  -- seconds, 0 = never, NULL = config default_link_ttl

UPDATE settings SET value = '2' WHERE name = 'schema_version';
