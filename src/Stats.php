<?php

declare(strict_types=1);

/**
 * All read queries for the panel: dashboard counters, page listings and the
 * chart datasets. Time series are gap-filled here so the charts always show
 * a continuous axis.
 *
 * Totals, top lists and charts come from the summary tables kept by
 * StatsRollup (daily_stats, path_stats, ip_stats); only the paged row
 * listings read the `downloads` log itself, 50 rows at a time.
 */
final class Stats
{
    /** A transfer without a finish ping older than this is shown as "unknown". */
    public const LIVE_WINDOW_HOURS = 24;

    // ---- dashboard -----------------------------------------------------------

    public static function overview(): array
    {
        $today = date('Y-m-d 00:00:00');
        $week  = date('Y-m-d 00:00:00', strtotime('-' . (date('N') - 1) . ' days'));
        $month = date('Y-m-01 00:00:00');

        $downloadsSince = static fn (string $since): int => (int) Database::value(
            'SELECT COUNT(*) FROM downloads WHERE counted = 1 AND requested_at >= ?',
            [$since]
        );

        return [
            'total_downloads' => (int) Database::value('SELECT COUNT(*) FROM downloads WHERE counted = 1'),
            'downloads_today' => $downloadsSince($today),
            'downloads_week'  => $downloadsSince($week),
            'downloads_month' => $downloadsSince($month),
            'total_files'     => (int) Database::value('SELECT COUNT(*) FROM files WHERE missing = 0'),
            'total_requests'  => self::dailyTotal('requests'),
            'requests_404'    => self::dailyTotal('not_found'),
            'bot_requests'    => self::dailyTotal('bots'),
        ];
    }

    /**
     * All-time sum of one daily_stats column. $column is always one of the
     * fixed names below, never user input.
     */
    private static function dailyTotal(string $column): int
    {
        if (!in_array($column, ['requests', 'downloads', 'not_found', 'bots', 'suspicious', 'bot_or_suspicious'], true)) {
            throw new InvalidArgumentException('Unknown daily_stats column: ' . $column);
        }
        return (int) Database::value("SELECT COALESCE(SUM($column), 0) FROM daily_stats");
    }

    public static function recentActivity(int $limit = 15): array
    {
        return Database::fetchAll(
            'SELECT * FROM downloads ORDER BY id DESC LIMIT ' . (int) $limit
        );
    }

    // ---- listings --------------------------------------------------------------

    /**
     * Downloads running right now on the download node, with progress and
     * speed, one row per download (parallel segments of one link combined).
     * Each row: requested_at, filename, path, ip, file_size, done, percent,
     * rate, segments, started.
     *
     * @throws RuntimeException when the node cannot be asked
     */
    public static function liveNodeDownloads(StorageNode $node): array
    {
        $byId = [];
        foreach ($node->liveTransfers() as $t) {
            $id = (int) ($t['d'] ?? 0);
            if ($id > 0) {
                $byId[$id][] = $t;
            }
        }
        if ($byId === []) {
            return [];
        }

        $ids  = array_keys($byId);
        $rows = Database::fetchAll(
            'SELECT id, requested_at, filename, path, ip, file_size, bytes_sent FROM downloads
              WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
            $ids
        );

        $out = [];
        foreach ($rows as $r) {
            $segments = $byId[(int) $r['id']];
            $size     = (int) $r['file_size'];
            $live     = array_sum(array_map(static fn (array $t): int => (int) $t['bytes'], $segments));
            $rate     = array_sum(array_map(static fn (array $t): int => (int) $t['rate'], $segments));
            $started  = min(array_map(static fn (array $t): float => (float) $t['started'], $segments));

            // Finished segments of this link are already in bytes_sent. A single
            // resumed segment (Range: bytes=N-) continues from N.
            $done = (int) $r['bytes_sent'] + $live;
            if (count($segments) === 1 && (int) $r['bytes_sent'] === 0) {
                $done = (int) $segments[0]['range_start'] + $live;
            }
            $done = $size > 0 ? min($done, $size) : $done;

            $out[] = $r + [
                'done'     => $done,
                'percent'  => $size > 0 ? round($done / $size * 100, 1) : null,
                'rate'     => $rate,
                'segments' => count($segments),
                'started'  => date('Y-m-d H:i:s', (int) $started),
            ];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($b['started'], $a['started']));
        return $out;
    }

    /** Downloads that started but have not finished yet (storage = local). */
    public static function liveDownloads(): array
    {
        $since = date('Y-m-d H:i:s', time() - self::LIVE_WINDOW_HOURS * 3600);
        return Database::fetchAll(
            'SELECT * FROM downloads
              WHERE is_download = 1 AND finished_at IS NULL AND requested_at >= ?
              ORDER BY id DESC LIMIT 100',
            [$since]
        );
    }

    /** Visitors who currently have the home page open (see Heartbeat::ping()). */
    public static function liveVisitors(): array
    {
        $since = date('Y-m-d H:i:s', time() - Heartbeat::LIVE_WINDOW_SECONDS);
        return Database::fetchAll(
            'SELECT * FROM heartbeats WHERE last_seen >= ? ORDER BY first_seen DESC LIMIT 100',
            [$since]
        );
    }

    /** @return array{0: array, 1: int} rows + total */
    public static function recentDownloads(int $limit, int $offset): array
    {
        $total = (int) Database::value('SELECT COUNT(*) FROM downloads WHERE is_download = 1');
        $rows  = Database::fetchAll(
            'SELECT * FROM downloads WHERE is_download = 1
              ORDER BY id DESC LIMIT ' . (int) $limit . ' OFFSET ' . (int) $offset
        );
        return [$rows, $total];
    }

    public static function topFiles(int $limit = 100): array
    {
        return Database::fetchAll(
            'SELECT * FROM files ORDER BY total_downloads DESC, filename ASC LIMIT ' . (int) $limit
        );
    }

    public static function topIps(int $limit = 100): array
    {
        return Database::fetchAll(
            'SELECT ip, downloads, requests, last_seen
               FROM ip_stats
              ORDER BY downloads DESC, requests DESC
              LIMIT ' . (int) $limit
        );
    }

    /** @return array{0: array, 1: int} */
    public static function botRequests(string $filter, int $limit, int $offset): array
    {
        [$where, $column] = match ($filter) {
            'known'      => ['is_bot = 1', 'bots'],
            'suspicious' => ['is_suspicious = 1', 'suspicious'],
            default      => ['(is_bot = 1 OR is_suspicious = 1)', 'bot_or_suspicious'],
        };
        $total = self::dailyTotal($column);
        $rows  = Database::fetchAll(
            "SELECT * FROM downloads WHERE $where
              ORDER BY id DESC LIMIT " . (int) $limit . ' OFFSET ' . (int) $offset
        );
        return [$rows, $total];
    }

    /** @return array{0: array, 1: int} */
    public static function notFoundRequests(int $limit, int $offset): array
    {
        $total = self::dailyTotal('not_found');
        $rows  = Database::fetchAll(
            'SELECT * FROM downloads WHERE status = 404
              ORDER BY id DESC LIMIT ' . (int) $limit . ' OFFSET ' . (int) $offset
        );
        return [$rows, $total];
    }

    public static function topMissingPaths(int $limit = 10): array
    {
        return Database::fetchAll(
            'SELECT path, hits, last_seen FROM path_stats ORDER BY hits DESC LIMIT ' . (int) $limit
        );
    }

    /**
     * Search on filename/path, IP (prefix: "77.166" finds 77.166.x.x, using
     * the ip index), date range and request type. No exact total: counting
     * all matches can mean reading the whole log, so this returns whether
     * there is a next page instead.
     * @return array{0: array, 1: bool} rows + has more
     */
    public static function search(array $f, int $limit, int $offset): array
    {
        $where  = [];
        $params = [];

        if ($f['filename'] !== '') {
            $like = '%' . addcslashes($f['filename'], '%_\\') . '%';
            $where[]  = '(filename LIKE ? OR path LIKE ?)';
            $params[] = $like;
            $params[] = $like;
        }
        if ($f['ip'] !== '') {
            $where[]  = 'ip LIKE ?';
            $params[] = addcslashes($f['ip'], '%_\\') . '%';
        }
        if ($f['from'] !== '') {
            $where[]  = 'requested_at >= ?';
            $params[] = $f['from'] . ' 00:00:00';
        }
        if ($f['to'] !== '') {
            $where[]  = 'requested_at <= ?';
            $params[] = $f['to'] . ' 23:59:59';
        }
        switch ($f['type']) {
            case 'downloads':  $where[] = 'is_download = 1';   break;
            case '404':        $where[] = 'status = 404';      break;
            case 'bots':       $where[] = 'is_bot = 1';        break;
            case 'suspicious': $where[] = 'is_suspicious = 1'; break;
        }

        $sql  = $where !== [] ? ' WHERE ' . implode(' AND ', $where) : '';
        $rows = Database::fetchAll(
            'SELECT * FROM downloads' . $sql .
            ' ORDER BY id DESC LIMIT ' . ((int) $limit + 1) . ' OFFSET ' . (int) $offset,
            $params
        );
        $hasMore = count($rows) > $limit;
        return [array_slice($rows, 0, $limit), $hasMore];
    }

    // ---- chart data --------------------------------------------------------------

    public static function downloadsPerDay(int $days = 30): array
    {
        return self::perDay('downloads', $days);
    }

    public static function notFoundPerDay(int $days = 30): array
    {
        return self::perDay('not_found', $days);
    }

    public static function knownBotsPerDay(int $days = 30): array
    {
        return self::perDay('bots', $days);
    }

    public static function suspiciousPerDay(int $days = 30): array
    {
        return self::perDay('suspicious', $days);
    }

    public static function downloadsPerMonth(int $months = 12): array
    {
        $start = new DateTimeImmutable(date('Y-m-01'));
        $start = $start->modify('-' . ($months - 1) . ' months');

        $rows = Database::fetchAll(
            "SELECT DATE_FORMAT(day, '%Y-%m') AS m, SUM(downloads) AS c
               FROM daily_stats
              WHERE day >= ?
              GROUP BY DATE_FORMAT(day, '%Y-%m')",
            [$start->format('Y-m-d')]
        );
        $byMonth = array_column($rows, 'c', 'm');

        $labels = $counts = [];
        for ($i = 0; $i < $months; $i++) {
            $month    = $start->modify('+' . $i . ' months');
            $labels[] = $month->format('M Y');
            $counts[] = (int) ($byMonth[$month->format('Y-m')] ?? 0);
        }
        return ['labels' => $labels, 'counts' => $counts];
    }

    public static function chartTopFiles(int $limit = 10): array
    {
        $rows = Database::fetchAll(
            'SELECT filename, total_downloads FROM files
              WHERE total_downloads > 0
              ORDER BY total_downloads DESC LIMIT ' . (int) $limit
        );
        return [
            'labels' => array_map(
                static fn (array $r): string => mb_strlen($r['filename']) > 30
                    ? mb_substr($r['filename'], 0, 27) . '...'
                    : $r['filename'],
                $rows
            ),
            'counts' => array_map(static fn (array $r): int => (int) $r['total_downloads'], $rows),
        ];
    }

    public static function chartTopIps(int $limit = 10): array
    {
        $rows = Database::fetchAll(
            'SELECT ip, downloads AS c FROM ip_stats
              WHERE downloads > 0 ORDER BY downloads DESC, requests DESC LIMIT ' . (int) $limit
        );
        return [
            'labels' => array_column($rows, 'ip'),
            'counts' => array_map(static fn (array $r): int => (int) $r['c'], $rows),
        ];
    }

    /** One daily_stats column per day for the last $days days, gap-filled. */
    private static function perDay(string $column, int $days): array
    {
        if (!in_array($column, ['downloads', 'not_found', 'bots', 'suspicious'], true)) {
            throw new InvalidArgumentException('Unknown daily_stats column: ' . $column);
        }
        $start = new DateTimeImmutable(date('Y-m-d', strtotime('-' . ($days - 1) . ' days')));

        $rows = Database::fetchAll(
            "SELECT day AS d, $column AS c FROM daily_stats WHERE day >= ?",
            [$start->format('Y-m-d')]
        );
        $byDay = array_column($rows, 'c', 'd');

        $labels = $counts = [];
        for ($i = 0; $i < $days; $i++) {
            $day      = $start->modify('+' . $i . ' days');
            $labels[] = $day->format('M j');
            $counts[] = (int) ($byDay[$day->format('Y-m-d')] ?? 0);
        }
        return ['labels' => $labels, 'counts' => $counts];
    }
}
