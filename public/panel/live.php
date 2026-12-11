<?php

declare(strict_types=1);

require __DIR__ . '/inc/panel.php';

$live     = panel_live_downloads($config);
$visitors = Stats::liveVisitors();

panel_header('Live visitors', 'live');
?>
<p class="text-secondary small mb-3">
  Downloads that are running right now<?= $live['progress'] ? ', measured on the download server' : '' ?>. Refreshes every <?= $live['progress'] ? 2 : 5 ?> seconds
  <span id="live-updated"></span>
</p>
<div id="live-error" class="alert alert-warning<?= $live['error'] === null ? ' d-none' : '' ?>"><?= h($live['error'] ?? '') ?></div>
<div class="card mb-3">
  <div class="table-responsive">
    <table class="table table-sm align-middle mb-0" data-progress="<?= $live['progress'] ? '1' : '0' ?>">
      <thead>
        <?php if ($live['progress']): ?>
        <tr><th>Started</th><th>File</th><th>IP</th><th class="w-25">Progress</th><th>Speed</th></tr>
        <?php else: ?>
        <tr><th>Started</th><th>File</th><th>IP</th><th>Size</th><th></th></tr>
        <?php endif; ?>
      </thead>
      <tbody id="live-rows">
      <?php foreach ($live['rows'] as $r): ?>
        <tr>
          <td class="text-nowrap"><?= h($r['started']) ?> <span class="text-secondary small">(<?= h($r['ago']) ?>)</span></td>
          <td><span class="d-inline-block text-truncate mw-path"><?= h($r['file']) ?></span></td>
          <td class="text-nowrap"><?= h($r['ip']) ?></td>
          <?php if ($live['progress']): ?>
          <td>
            <div class="progress" style="height: 6px;"><div class="progress-bar bg-primary" style="width: <?= (float) ($r['percent'] ?? 0) ?>%"></div></div>
            <div class="small text-secondary mt-1"><?= h(($r['percent'] !== null ? $r['percent'] . '% - ' : '') . $r['done'] . ' of ' . $r['size'] . ($r['segments'] > 1 ? ' - ' . $r['segments'] . ' connections' : '')) ?></div>
          </td>
          <td class="text-nowrap"><?= h($r['speed']) ?> <span class="text-secondary small">(<?= h($r['mbit']) ?>)</span></td>
          <?php else: ?>
          <td class="text-nowrap"><?= h($r['size']) ?></td>
          <td><span class="badge text-bg-warning">In progress</span></td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
      <?php if ($live['rows'] === []): ?>
        <tr><td colspan="5" class="text-center text-secondary py-4">No active downloads.</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<p class="text-secondary small mb-3">Visitors with the home page or a 404 page (serve.php) open right now.</p>
<div class="card">
  <div class="table-responsive">
    <table class="table table-sm align-middle mb-0">
      <thead>
        <tr><th>Since</th><th>Page</th><th>IP</th><th>User agent</th></tr>
      </thead>
      <tbody id="live-visitor-rows">
      <?php foreach ($visitors as $v): ?>
        <tr>
          <td class="text-nowrap"><?= h($v['first_seen']) ?> <span class="text-secondary small">(<?= h(time_ago($v['first_seen'])) ?>)</span></td>
          <td><span class="d-inline-block text-truncate mw-path"><?= h($v['path']) ?></span></td>
          <td class="text-nowrap"><?= h($v['ip']) ?></td>
          <td><span class="d-inline-block text-truncate ua" title="<?= h($v['user_agent']) ?>"><?= h($v['user_agent']) ?></span></td>
        </tr>
      <?php endforeach; ?>
      <?php if ($visitors === []): ?>
        <tr><td colspan="4" class="text-center text-secondary py-4">Nobody has the home page or a 404 page open.</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php panel_footer();
