<?php

declare(strict_types=1);

/**
 * Fill the panel's summary tables from the request log (see src/StatsRollup.php).
 *
 *   php bin/rebuild-stats.php           catch up on everything not counted yet
 *   php bin/rebuild-stats.php --reset   empty the summaries and rebuild from scratch
 *
 * Safe to run while the site is live: request logging is never blocked, and
 * panel pages skip their own catch-up while this runs.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$config = require dirname(__DIR__) . '/src/bootstrap.php';
set_time_limit(0);

if (in_array('--reset', $argv, true)) {
    StatsRollup::reset();
    echo "Summary tables emptied.\n";
}

$started = microtime(true);
$lastShown = 0.0;
$done = StatsRollup::catchUp(50000, INF, static function (int $done, int $last, int $upper) use (&$lastShown, $started): void {
    if (microtime(true) - $lastShown >= 2 || $last === $upper) {
        $lastShown = microtime(true);
        printf("  up to id %d of %d  (%d rows, %.0fs)\n", $last, $upper, $done, microtime(true) - $started);
    }
});

if ($done === 0 && (int) Database::value('SELECT IS_USED_LOCK(?) IS NOT NULL', ['dow_rollup']) === 1) {
    echo "Another rollup is running right now; nothing done.\n";
    exit(1);
}
printf("Done: %d log ids rolled up in %.1fs. Watermark: %s\n",
    $done, microtime(true) - $started,
    (string) Database::value("SELECT value FROM settings WHERE name = 'rollup_last_id'"));
