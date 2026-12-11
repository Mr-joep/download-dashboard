<?php

declare(strict_types=1);

/**
 * Keeps the summary tables (daily_stats, path_stats, ip_stats) in step with
 * the `downloads` log, so the panel's totals and "top X" lists never have to
 * read the whole log (millions of rows, mostly scanner 404s).
 *
 * Incremental: only rows with id > settings.rollup_last_id are aggregated
 * and added to the summaries, then the watermark moves up. Every field used
 * (time, status, flags, ip, path) is fixed when a row is inserted, so the
 * sums are exact. Nothing extra happens while a visitor's request is logged;
 * the work is done when the panel is opened (a few ms for the rows since the
 * last visit) or by bin/rebuild-stats.php.
 */
final class StatsRollup
{
    private const LOCK = 'dow_rollup';

    /** Rows younger than this are left for the next run (their insert may not be committed yet). */
    private const SETTLE_SECONDS = 10;

    /**
     * Roll up everything not yet counted, in id batches, each in its own
     * transaction together with the watermark (a crash never double counts).
     * Returns the number of log ids processed. Skips silently when another
     * process is already rolling up.
     *
     * @param ?callable(int $done, int $last, int $upper): void $progress
     */
    public static function catchUp(int $batch = 20000, float $maxSeconds = INF, ?callable $progress = null): int
    {
        if ((int) Database::value('SELECT GET_LOCK(?, 0)', [self::LOCK]) !== 1) {
            return 0;
        }
        try {
            $last = Database::value("SELECT value FROM settings WHERE name = 'rollup_last_id'");
            if ($last === null) {
                return 0; // migrations/003_rollups.sql not run yet
            }
            $last  = (int) $last;
            $upper = (int) Database::value(
                'SELECT MAX(id) FROM downloads WHERE id > ? AND requested_at < ?',
                [$last, date('Y-m-d H:i:s', time() - self::SETTLE_SECONDS)]
            );

            $start = microtime(true);
            $done  = 0;
            while ($last < $upper && microtime(true) - $start < $maxSeconds) {
                $to = min($last + $batch, $upper);
                self::rollRange($last, $to);
                $done += $to - $last;
                $last  = $to;
                if ($progress !== null) {
                    $progress($done, $last, $upper);
                }
            }
            return $done;
        } finally {
            Database::value('SELECT RELEASE_LOCK(?)', [self::LOCK]);
        }
    }

    /** Empty the summaries and the watermark (bin/rebuild-stats.php --reset). */
    public static function reset(): void
    {
        if ((int) Database::value('SELECT GET_LOCK(?, 30)', [self::LOCK]) !== 1) {
            throw new RuntimeException('Another rollup is running; try again in a moment.');
        }
        try {
            $pdo = Database::pdo();
            $pdo->beginTransaction();
            Database::run('DELETE FROM daily_stats');
            Database::run('DELETE FROM path_stats');
            Database::run('DELETE FROM ip_stats');
            Database::run("UPDATE settings SET value = '0' WHERE name = 'rollup_last_id'");
            $pdo->commit();
        } finally {
            Database::value('SELECT RELEASE_LOCK(?)', [self::LOCK]);
        }
    }

    /** Add log rows $from < id <= $to to the summaries and move the watermark to $to. */
    private static function rollRange(int $from, int $to): void
    {
        // Plain SELECTs are consistent reads: no locks on `downloads`, so
        // request logging never waits on a rollup.
        $daily = Database::fetchAll(
            'SELECT DATE(requested_at)              AS day,
                    COUNT(*)                        AS requests,
                    SUM(counted)                    AS downloads,
                    SUM(status = 404)               AS not_found,
                    SUM(is_bot)                     AS bots,
                    SUM(is_suspicious)              AS suspicious,
                    SUM(is_bot = 1 OR is_suspicious = 1) AS bot_or_suspicious
               FROM downloads WHERE id > ? AND id <= ?
              GROUP BY DATE(requested_at)',
            [$from, $to]
        );
        $paths = Database::fetchAll(
            'SELECT path, COUNT(*) AS hits, MAX(requested_at) AS last_seen
               FROM downloads WHERE id > ? AND id <= ? AND status = 404
              GROUP BY path',
            [$from, $to]
        );
        $ips = Database::fetchAll(
            'SELECT ip, COUNT(*) AS requests, SUM(counted) AS downloads, MAX(requested_at) AS last_seen
               FROM downloads WHERE id > ? AND id <= ?
              GROUP BY ip',
            [$from, $to]
        );

        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            self::upsert(
                'daily_stats',
                ['day', 'requests', 'downloads', 'not_found', 'bots', 'suspicious', 'bot_or_suspicious'],
                $daily,
                'requests = requests + VALUES(requests), downloads = downloads + VALUES(downloads),
                 not_found = not_found + VALUES(not_found), bots = bots + VALUES(bots),
                 suspicious = suspicious + VALUES(suspicious),
                 bot_or_suspicious = bot_or_suspicious + VALUES(bot_or_suspicious)'
            );
            self::upsert(
                'path_stats',
                ['path', 'hits', 'last_seen'],
                $paths,
                'hits = hits + VALUES(hits), last_seen = GREATEST(last_seen, VALUES(last_seen))'
            );
            self::upsert(
                'ip_stats',
                ['ip', 'requests', 'downloads', 'last_seen'],
                $ips,
                'requests = requests + VALUES(requests), downloads = downloads + VALUES(downloads),
                 last_seen = GREATEST(last_seen, VALUES(last_seen))'
            );
            Database::run("UPDATE settings SET value = ? WHERE name = 'rollup_last_id'", [(string) $to]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Multi-row INSERT ... ON DUPLICATE KEY UPDATE, 500 rows per statement. Row keys must follow $cols. */
    private static function upsert(string $table, array $cols, array $rows, string $onDuplicate): void
    {
        $tuple = '(' . implode(', ', array_fill(0, count($cols), '?')) . ')';
        foreach (array_chunk($rows, 500) as $chunk) {
            $params = [];
            foreach ($chunk as $row) {
                foreach ($cols as $col) {
                    $params[] = $row[$col];
                }
            }
            Database::run(
                'INSERT INTO ' . $table . ' (' . implode(', ', $cols) . ') VALUES '
                . implode(', ', array_fill(0, count($chunk), $tuple))
                . ' ON DUPLICATE KEY UPDATE ' . $onDuplicate,
                $params
            );
        }
    }
}
