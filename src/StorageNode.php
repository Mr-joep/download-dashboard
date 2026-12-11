<?php

declare(strict_types=1);

/**
 * Talks to the download node (speedtest.mr-joep.nl), which stores the files
 * and serves them. Used when config 'storage' is 'node'.
 *
 * - Download links: signs URLs that the node's nginx checks with its
 *   secure_link module (node/nginx-speedtest.conf), so no PHP runs in the
 *   download path there.
 * - Upload tickets: let the panel's browser upload straight to the node.
 * - File management: a small HMAC-signed JSON API on the node's LAN-only
 *   listener (node/agent.php).
 */
final class StorageNode
{
    /** Signed-link lifetimes offered per file, in seconds (0 = never expires). */
    public const TTL_OPTIONS = [
        3600    => '1 hour',
        86400   => '24 hours',
        604800  => '1 week',
        2592000 => '1 month',
        0       => 'Never',
    ];

    /** "Never" still needs an expiry for nginx's secure_link: 2100-01-01. */
    private const NEVER_EXPIRES = 4102444800;

    public function __construct(private readonly array $config)
    {
        foreach (['node_public_url', 'node_api_url', 'node_link_secret', 'node_api_secret'] as $key) {
            if (empty($config[$key])) {
                throw new RuntimeException('config.php: "' . $key . '" must be set for storage = node.');
            }
        }
    }

    public static function enabled(array $config): bool
    {
        return ($config['storage'] ?? 'local') === 'node';
    }

    public static function ttlLabel(?int $ttl, array $config): string
    {
        $ttl ??= self::defaultTtl($config);
        return self::TTL_OPTIONS[$ttl] ?? (round($ttl / 3600, 1) . ' h');
    }

    public static function defaultTtl(array $config): int
    {
        $ttl = (int) ($config['default_link_ttl'] ?? 86400);
        return array_key_exists($ttl, self::TTL_OPTIONS) ? $ttl : 86400;
    }

    // ------------------------------------------------------------------ links

    /**
     * https://node/f/<file>?d=<dlid>&e=<expires>&s=<sig>
     * sig = base64url(md5("<e>/f/<file> <dlid> <secret>")), matching
     * secure_link_md5 in node/nginx-speedtest.conf (nginx hashes the
     * URL-decoded $uri, so the raw file name is hashed here).
     */
    public function signedDownloadUrl(string $filename, int $dlid, int $ttl): string
    {
        $expires = $ttl === 0 ? self::NEVER_EXPIRES : time() + $ttl;
        $uri     = '/f/' . $filename;
        $sig     = rtrim(strtr(base64_encode(
            md5($expires . $uri . ' ' . $dlid . ' ' . $this->config['node_link_secret'], true)
        ), '+/', '-_'), '=');

        return rtrim((string) $this->config['node_public_url'], '/')
            . '/f/' . implode('/', array_map('rawurlencode', explode('/', $filename)))
            . '?d=' . $dlid . '&e=' . $expires . '&s=' . $sig;
    }

    // ---------------------------------------------------------------- uploads

    public function chunkSize(): int
    {
        return (int) ($this->config['node_chunk_size'] ?? 64 * 1024 * 1024);
    }

    public function uploadUrl(): string
    {
        return rtrim((string) $this->config['node_public_url'], '/') . '/_u';
    }

    /** A ticket the node accepts for uploading exactly this file (see agent.php verify_ticket()). */
    public function uploadTicket(string $name, int $size, bool $overwrite): string
    {
        $body = rtrim(strtr(base64_encode((string) json_encode([
            'name'      => $name,
            'size'      => $size,
            'chunk'     => $this->chunkSize(),
            'overwrite' => $overwrite,
            'uid'       => bin2hex(random_bytes(12)),
            'exp'       => time() + 86400,
        ])), '+/', '-_'), '=');

        return $body . '.' . hash_hmac('sha256', 'ticket.' . $body, (string) $this->config['node_api_secret']);
    }

    // ------------------------------------------------------------- LAN API

    /** [relative path => size] of every file on the node. */
    public function listFiles(): array
    {
        $files = $this->call('list')['files'] ?? [];
        return is_array($files) ? array_map('intval', $files) : [];
    }

    /**
     * Downloads running on the node right now, one entry per connection
     * (segment): d, ip, started (unix time), range_start, bytes, rate (bytes/s).
     * Measured by node/dl-live.py from the kernel's TCP counters.
     */
    public function liveTransfers(): array
    {
        $res = $this->call('live');
        if (empty($res['ok'])) {
            throw new RuntimeException((string) ($res['error'] ?? 'Live data unavailable.'));
        }
        return is_array($res['transfers'] ?? null) ? $res['transfers'] : [];
    }

    /** ['size' => bytes] or null when the file does not exist. */
    public function stat(string $name): ?array
    {
        $res = $this->call('stat', ['name' => $name]);
        return !empty($res['exists']) ? ['size' => (int) $res['size']] : null;
    }

    /** Returns null on success, or an error message. */
    public function delete(string $name): ?string
    {
        $res = $this->call('delete', ['name' => $name]);
        return !empty($res['ok']) ? null : (string) ($res['error'] ?? 'Delete failed.');
    }

    /** Returns null on success, or an error message. */
    public function rename(string $name, string $newName): ?string
    {
        $res = $this->call('rename', ['name' => $name, 'new_name' => $newName]);
        return !empty($res['ok']) ? null : (string) ($res['error'] ?? 'Rename failed.');
    }

    /** @throws RuntimeException when the node cannot be reached or refuses the request. */
    private function call(string $action, array $payload = []): array
    {
        $body = (string) json_encode($payload);
        $ts   = (string) time();
        $sig  = hash_hmac('sha256', 'api.' . $ts . '.' . $action . '.' . $body, (string) $this->config['node_api_secret']);

        $ch = curl_init(rtrim((string) $this->config['node_api_url'], '/') . '/api/' . $action);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'X-Node-Ts: ' . $ts,
                'X-Node-Sig: ' . $sig,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => $action === 'list' ? 60 : 15,
        ]);
        $raw    = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error  = curl_error($ch);
        curl_close($ch);

        $data = is_string($raw) ? json_decode($raw, true) : null;
        if ($status !== 200 || !is_array($data)) {
            throw new RuntimeException('Download server not reachable (' . ($error !== '' ? $error : 'HTTP ' . $status) . ').');
        }
        return $data;
    }
}
