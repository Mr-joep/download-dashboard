<?php

declare(strict_types=1);

/** Shared bootstrap for all panel pages. No login required. */

$config = require dirname(__DIR__, 3) . '/src/bootstrap.php';

Auth::start();

// Bring the summary tables (totals, top lists, charts) up to date with the
// requests logged since the last panel visit. Usually a few ms; capped so a
// huge backlog never stalls a page (the rest is done on the next load).
StatsRollup::catchUp(20000, 3.0);

require_once __DIR__ . '/layout.php';
