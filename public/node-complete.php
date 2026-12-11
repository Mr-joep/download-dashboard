<?php

declare(strict_types=1);

/**
 * Called by the download node's nginx (post_action) when a transfer ends:
 *   GET /_node/complete?d=<download id>&b=<bytes sent>
 * with header X-Node-Key. Only reachable from the node's LAN IP (nginx
 * allow-list, checked again here). The node verifies the signed link before
 * calling, so d is always an id this server handed out itself.
 */

$config = require dirname(__DIR__) . '/src/bootstrap.php';

$key = (string) ($config['node_callback_key'] ?? '');
$ip  = (string) ($_SERVER['REMOTE_ADDR'] ?? '');

if (strlen($key) < 32
    || !hash_equals($key, (string) ($_SERVER['HTTP_X_NODE_KEY'] ?? ''))
    || $ip !== (string) ($config['node_ip'] ?? '')) {
    http_response_code(403);
    exit;
}

$dlid  = filter_var($_GET['d'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$bytes = filter_var($_GET['b'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
if ($dlid === false || $bytes === false) {
    http_response_code(400);
    exit;
}

RequestLogger::addTransfer($dlid, $bytes);
http_response_code(204);
