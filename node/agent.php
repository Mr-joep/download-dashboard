<?php

declare(strict_types=1);

/**
 * Download node agent (runs on speedtest.mr-joep.nl, not on the main server).
 *
 * The node stores the files and nginx serves them directly (signed links,
 * see nginx-speedtest.conf). PHP is only involved for two things:
 *
 *   POST /_u            chunk uploads straight from the panel's browser tab,
 *                       authorised by a ticket the main server signed.
 *   POST /api/<action>  file management for the main server (list, stat,
 *                       delete, rename), on a LAN-only listener and signed
 *                       with HMAC-SHA256.
 *
 * Any request that fails authentication gets HTTP 403, which nginx turns
 * into a dropped connection (444) so the node looks like nothing is there.
 * No database: the main server owns all bookkeeping.
 */

$config = require __DIR__ . '/config.php';

$filesDir = rtrim((string) $config['files_dir'], '/');
$secret   = (string) $config['api_secret'];
if (strlen($secret) < 32 || !is_dir($filesDir)) {
    http_response_code(403);
    exit;
}

$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

if ($path === '/_u') {
    handle_upload($config, $filesDir, $secret);
} elseif (str_starts_with($path, '/api/')) {
    handle_api(substr($path, 5), $filesDir, $secret);
} else {
    http_response_code(403);
}
exit;

// ---------------------------------------------------------------------------
// Uploads
// ---------------------------------------------------------------------------

/**
 * One chunk of a browser upload. The ticket (minted by the main server's
 * api.php?action=upload_ticket) fixes the file name, total size, chunk size,
 * overwrite flag and an upload id; the browser only supplies the chunk.
 * Chunks are written at their own offset into a hidden .part file, so the
 * file is never copied a second time over the network share, and a retried
 * chunk simply overwrites itself.
 */
function handle_upload(array $config, string $filesDir, string $secret): void
{
    $ticket = verify_ticket((string) ($_POST['ticket'] ?? ''), $secret);
    if ($ticket === null) {
        http_response_code(403);
        return;
    }

    // From here on the caller is a real panel user: answer with JSON and
    // the CORS header, so the browser can show the actual error.
    header('Access-Control-Allow-Origin: ' . $config['allowed_origin']);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    $name      = $ticket['name'];
    $size      = $ticket['size'];
    $chunk     = $ticket['chunk'];
    $uid       = $ticket['uid'];
    $overwrite = $ticket['overwrite'];

    $index = filter_var($_POST['chunk_index'] ?? '', FILTER_VALIDATE_INT);
    $total = filter_var($_POST['total_chunks'] ?? '', FILTER_VALIDATE_INT);
    $expectedTotal = max(1, (int) ceil($size / $chunk));

    if ($index === false || $total !== $expectedTotal || $index < 0 || $index >= $total) {
        json_out(['success' => false, 'error' => 'Invalid chunk request.']);
        return;
    }

    $target = $filesDir . '/' . $name;
    $part   = $filesDir . '/.up-' . $uid . '.part';
    $log    = $filesDir . '/.up-' . $uid . '.chunks';

    if ($index === 0) {
        cleanup_stale($filesDir);
        if (is_file($target) && !$overwrite) {
            json_out(['success' => false, 'error' => 'A file named "' . $name . '" already exists. Tick "Overwrite" to replace it.']);
            return;
        }
        $free = @disk_free_space($filesDir);
        if ($free !== false && $size > $free) {
            json_out(['success' => false, 'error' => 'Not enough free space on the download server.']);
            return;
        }
    }

    $err = $_FILES['chunk']['error'] ?? UPLOAD_ERR_NO_FILE;
    if (is_array($err) || (int) $err !== UPLOAD_ERR_OK) {
        json_out(['success' => false, 'error' => 'Chunk ' . $index . ' did not arrive (PHP upload error ' . (int) (is_array($err) ? -1 : $err) . ').']);
        return;
    }

    // Retry of a last chunk whose reply got lost: the file is already in place.
    if ($index === $total - 1 && !is_file($part) && !is_file($log)
        && is_file($target) && (int) filesize($target) === $size && $total > 1) {
        json_out(['success' => true, 'done' => true, 'name' => $name, 'size' => $size]);
        return;
    }

    $tmp       = (string) $_FILES['chunk']['tmp_name'];
    $chunkLen  = (int) filesize($tmp);
    $wantLen   = $index === $total - 1 ? $size - $index * $chunk : $chunk;
    if ($chunkLen !== $wantLen) {
        json_out(['success' => false, 'error' => 'Chunk ' . $index . ' has the wrong size (' . $chunkLen . ' instead of ' . $wantLen . ' bytes).']);
        return;
    }

    $in  = fopen($tmp, 'rb');
    $out = fopen($part, 'c');
    if ($in === false || $out === false) {
        json_out(['success' => false, 'error' => 'Could not open the upload file on the download server.']);
        return;
    }
    fseek($out, $index * $chunk);
    $copied = stream_copy_to_stream($in, $out);
    fclose($in);
    fclose($out);
    if ($copied !== $chunkLen) {
        json_out(['success' => false, 'error' => 'Could not write chunk ' . $index . ' to storage.']);
        return;
    }
    file_put_contents($log, $index . "\n", FILE_APPEND);

    if ($index < $total - 1) {
        json_out(['success' => true]);
        return;
    }

    // Last chunk: every chunk must be on record before the file goes live.
    $seen = array_unique(array_map('intval', file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []));
    clearstatcache(true, $part);
    if (count($seen) !== $total || (int) filesize($part) !== $size) {
        json_out(['success' => false, 'error' => 'Upload incomplete: ' . count($seen) . ' of ' . $total . ' chunks arrived.']);
        return;
    }
    if (is_file($target) && !$overwrite) {
        @unlink($part);
        @unlink($log);
        json_out(['success' => false, 'error' => 'A file named "' . $name . '" already exists. Tick "Overwrite" to replace it.']);
        return;
    }
    if (!@rename($part, $target)) {
        // Some SMB servers refuse to rename over an existing file.
        @unlink($target);
        if (!@rename($part, $target)) {
            json_out(['success' => false, 'error' => 'Could not move the finished upload into place.']);
            return;
        }
    }
    @unlink($log);
    json_out(['success' => true, 'done' => true, 'name' => $name, 'size' => $size]);
}

/**
 * Ticket = base64url(json) . "." . hex(hmac_sha256("ticket." . base64url(json))).
 * Returns the decoded, validated payload or null.
 */
function verify_ticket(string $ticket, string $secret): ?array
{
    $parts = explode('.', $ticket);
    if (count($parts) !== 2) {
        return null;
    }
    [$body, $sig] = $parts;
    if (!hash_equals(hash_hmac('sha256', 'ticket.' . $body, $secret), $sig)) {
        return null;
    }
    $data = json_decode((string) base64_decode(strtr($body, '-_', '+/'), true), true);
    if (!is_array($data)
        || !isset($data['name'], $data['size'], $data['chunk'], $data['uid'], $data['exp'])
        || !is_string($data['name']) || !is_int($data['size']) || !is_int($data['chunk'])
        || !is_string($data['uid']) || !is_int($data['exp'])
        || $data['exp'] < time()
        || $data['size'] < 0 || $data['chunk'] < 1024 * 1024
        || preg_match('/^[A-Za-z0-9_-]{16,64}$/', $data['uid']) !== 1
        || safe_rel($data['name']) === null || str_contains($data['name'], '/')) {
        return null;
    }
    $data['overwrite'] = !empty($data['overwrite']);
    return $data;
}

/** Remove .part files of uploads abandoned more than two days ago. */
function cleanup_stale(string $filesDir): void
{
    foreach (glob($filesDir . '/.up-*') ?: [] as $f) {
        if (is_file($f) && filemtime($f) < time() - 2 * 86400) {
            @unlink($f);
        }
    }
}

// ---------------------------------------------------------------------------
// LAN API for the main server
// ---------------------------------------------------------------------------

/**
 * Request: POST JSON body, headers
 *   X-Node-Ts:  unix time (must be within 60 s)
 *   X-Node-Sig: hex(hmac_sha256("api.<ts>.<action>.<body>"))
 */
function handle_api(string $action, string $filesDir, string $secret): void
{
    $ts   = (string) ($_SERVER['HTTP_X_NODE_TS'] ?? '');
    $sig  = (string) ($_SERVER['HTTP_X_NODE_SIG'] ?? '');
    $body = (string) file_get_contents('php://input');

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
        || !ctype_digit($ts) || abs(time() - (int) $ts) > 60
        || !hash_equals(hash_hmac('sha256', 'api.' . $ts . '.' . $action . '.' . $body, $secret), $sig)) {
        http_response_code(403);
        return;
    }

    $in = json_decode($body, true);
    $in = is_array($in) ? $in : [];
    header('Content-Type: application/json; charset=utf-8');

    switch ($action) {
        case 'list':
            json_out(['ok' => true, 'files' => list_files($filesDir), 'free' => @disk_free_space($filesDir)]);
            return;

        case 'live':
            // Written every second by node/dl-live.py (dlnode-live service).
            $raw  = @file_get_contents('/run/dlnode/live.json');
            $live = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($live) || !isset($live['updated'], $live['transfers'])) {
                json_out(['ok' => false, 'error' => 'Live monitor (dlnode-live) is not running on the download server.']);
            } elseif (time() - (float) $live['updated'] > 10) {
                json_out(['ok' => false, 'error' => 'Live monitor (dlnode-live) on the download server stopped updating.']);
            } else {
                json_out(['ok' => true, 'transfers' => $live['transfers']]);
            }
            return;

        case 'stat':
            $full = existing_file($filesDir, (string) ($in['name'] ?? ''));
            json_out($full === null
                ? ['ok' => true, 'exists' => false]
                : ['ok' => true, 'exists' => true, 'size' => (int) filesize($full), 'mtime' => (int) filemtime($full)]);
            return;

        case 'delete':
            $full = existing_file($filesDir, (string) ($in['name'] ?? ''));
            if ($full === null) {
                json_out(['ok' => false, 'error' => 'File not found.']);
            } elseif (!@unlink($full)) {
                json_out(['ok' => false, 'error' => 'Could not delete the file on the download server.']);
            } else {
                json_out(['ok' => true]);
            }
            return;

        case 'rename':
            $full  = existing_file($filesDir, (string) ($in['name'] ?? ''));
            $toRel = safe_rel((string) ($in['new_name'] ?? ''));
            if ($full === null) {
                json_out(['ok' => false, 'error' => 'File not found.']);
            } elseif ($toRel === null || str_contains($toRel, '/')) {
                json_out(['ok' => false, 'error' => 'Invalid new file name.']);
            } elseif (file_exists($filesDir . '/' . $toRel)) {
                json_out(['ok' => false, 'error' => 'A file with that name already exists.']);
            } elseif (!@rename($full, $filesDir . '/' . $toRel)) {
                json_out(['ok' => false, 'error' => 'Could not rename the file on the download server.']);
            } else {
                json_out(['ok' => true]);
            }
            return;

        default:
            http_response_code(403);
    }
}

/** All visible files below files_dir: [relative path => size]. */
function list_files(string $filesDir): array
{
    $root  = realpath($filesDir);
    $found = [];
    if ($root === false) {
        return $found;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            // Skip dotfiles and dot-directories (.up-* partial uploads, etc).
            static fn (SplFileInfo $f): bool => !str_starts_with($f->getFilename(), '.')
        )
    );
    foreach ($iterator as $entry) {
        if ($entry->isFile()) {
            $found[substr($entry->getPathname(), strlen($root) + 1)] = (int) $entry->getSize();
        }
    }
    ksort($found);
    return $found;
}

/**
 * Validate a relative path: no "..", no backslashes or NUL, no hidden
 * segments, no PHP extensions. Same rules as FileRepository::resolve() on
 * the main server. Returns the cleaned path or null.
 */
function safe_rel(string $rel): ?string
{
    $rel = trim($rel, '/');
    if ($rel === '' || strlen($rel) > 255 || str_contains($rel, "\0") || str_contains($rel, '\\') || str_contains($rel, '..')) {
        return null;
    }
    foreach (explode('/', $rel) as $segment) {
        if ($segment === '' || $segment[0] === '.') {
            return null;
        }
    }
    if (preg_match('/\.(php\d?|phtml|phar)(\.|$)/i', $rel) === 1) {
        return null;
    }
    return $rel;
}

/** Absolute path of an existing file inside files_dir, or null. */
function existing_file(string $filesDir, string $rel): ?string
{
    $rel  = safe_rel($rel);
    $root = realpath($filesDir);
    if ($rel === null || $root === false) {
        return null;
    }
    $full = realpath($root . '/' . $rel);
    if ($full === false || !is_file($full) || !str_starts_with($full, $root . '/')) {
        return null;
    }
    return $full;
}

function json_out(array $data): void
{
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}
