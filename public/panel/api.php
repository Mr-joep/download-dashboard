<?php

declare(strict_types=1);

/** JSON endpoints for the panel (live refresh, chart data, upload checks). */

$config = require dirname(__DIR__, 2) . '/src/bootstrap.php';

Auth::start();
header('Content-Type: application/json; charset=utf-8');

switch ($_GET['action'] ?? '') {
    case 'live':
        $rows = array_map(static fn (array $r): array => [
            'started' => $r['requested_at'],
            'ago'     => time_ago($r['requested_at']),
            'file'    => $r['filename'] ?? $r['path'],
            'ip'      => $r['ip'],
            'size'    => $r['file_size'] !== null ? format_bytes((int) $r['file_size']) : '',
        ], Stats::liveDownloads());
        $visitors = array_map(static fn (array $r): array => [
            'since' => $r['first_seen'],
            'ago'   => time_ago($r['first_seen']),
            'ip'    => $r['ip'],
            'ua'    => $r['user_agent'],
            'path'  => $r['path'],
        ], Stats::liveVisitors());
        echo json_encode(['rows' => $rows, 'visitors' => $visitors, 'updated' => date('H:i:s')]);
        break;

    case 'charts':
        StatsRollup::catchUp(20000, 3.0);
        $days = 30;
        echo json_encode([
            'daily'    => Stats::downloadsPerDay($days),
            'monthly'  => Stats::downloadsPerMonth(12),
            'topFiles' => Stats::chartTopFiles(10),
            'topIps'   => Stats::chartTopIps(10),
            'notFound' => Stats::notFoundPerDay($days),
            'bots'     => [
                'labels'     => Stats::knownBotsPerDay($days)['labels'],
                'known'      => Stats::knownBotsPerDay($days)['counts'],
                'suspicious' => Stats::suspiciousPerDay($days)['counts'],
            ],
        ]);
        break;

    case 'file_exists':
        $name = sanitize_filename((string) ($_GET['name'] ?? ''));
        try {
            $exists = (new FileRepository($config))->exists($name);
        } catch (RuntimeException $e) {
            $exists = false; // the upload itself will report the node being down
        }
        echo json_encode(['name' => $name, 'exists' => $exists]);
        break;

    // ---- uploads straight to the download node (storage = node) ------------
    // 1. upload_ticket: the browser gets a signed ticket for one file;
    // 2. it sends the chunks to the node itself (node/agent.php);
    // 3. upload_done: the file is registered here and the link handed out.
    case 'upload_ticket':
    case 'upload_done':
        Auth::validateCsrf($_POST['csrf'] ?? null);
        $repo = new FileRepository($config);
        $node = $repo->node();
        $name = sanitize_filename((string) ($_POST['name'] ?? ''));
        $out  = ['success' => false, 'error' => null, 'name' => $name];

        if ($node === null || empty($config['upload_enabled'])) {
            $out['error'] = 'Uploads to the download server are not enabled in config.php.';
        } elseif ($name === '') {
            $out['error'] = 'Invalid file name.';
        } elseif (preg_match('/\.(php\d?|phtml|phar)(\.|$)/i', $name) === 1) {
            $out['error'] = 'PHP files cannot be uploaded.';
        } elseif ($_GET['action'] === 'upload_ticket') {
            $size = filter_var($_POST['size'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($size === false) {
                $out['error'] = 'Invalid file size.';
            } else {
                $out = [
                    'success'    => true,
                    'name'       => $name,
                    'url'        => $node->uploadUrl(),
                    'chunk_size' => $node->chunkSize(),
                    'ticket'     => $node->uploadTicket($name, $size, ($_POST['overwrite'] ?? '') === '1'),
                ];
            }
        } else {
            $ttl = filter_var($_POST['link_ttl'] ?? '', FILTER_VALIDATE_INT);
            if ($ttl === false || !array_key_exists($ttl, StorageNode::TTL_OPTIONS)) {
                $ttl = StorageNode::defaultTtl($config);
            }
            try {
                $stat = $node->stat($name);
            } catch (RuntimeException $e) {
                $stat = null;
                $out['error'] = $e->getMessage();
            }
            if ($stat !== null) {
                $fileId = $repo->ensureRecord($name, $stat['size']);
                Database::run('UPDATE files SET uploaded_at = ?, link_ttl = ? WHERE id = ?', [now(), $ttl, $fileId]);
                $out = [
                    'success' => true,
                    'name'    => $name,
                    'size'    => format_bytes($stat['size']),
                    'link'    => rtrim((string) $config['public_base_url'], '/') . '/' . rawurlencode($name),
                ];
            } elseif ($out['error'] === null) {
                $out['error'] = 'The upload finished but the file is not on the download server.';
            }
        }
        echo json_encode($out);
        break;

    default:
        http_response_code(400);
        echo json_encode(['error' => 'Unknown action']);
}
