<?php

declare(strict_types=1);

/**
 * Maps request paths to real files and keeps the `files` table in sync with
 * the storage. No manual importing: rows are created the moment a file is
 * downloaded, uploaded or seen by syncFromDisk().
 *
 * Storage is either the local files_dir ('storage' => 'local') or the
 * download node ('storage' => 'node', see StorageNode). Pages go through the
 * methods here and do not need to know which one is in use.
 */
final class FileRepository
{
    private ?StorageNode $node = null;
    private ?string $lastError = null;

    public function __construct(private readonly array $config)
    {
        if (StorageNode::enabled($config)) {
            $this->node = new StorageNode($config);
        }
    }

    public function node(): ?StorageNode
    {
        return $this->node;
    }

    /** Last storage error swallowed by syncFromDisk(), for a panel warning. */
    public function lastError(): ?string
    {
        return $this->lastError;
    }

    public function filesDir(): string
    {
        return rtrim($this->config['files_dir'], '/\\');
    }

    /**
     * Resolve a URL path to a file inside files_dir.
     * Returns ['filename' => relative name, 'path' => absolute path, 'size' => bytes] or null.
     */
    public function resolve(string $urlPath): ?array
    {
        $rel = self::safeRelativePath($urlPath);
        if ($rel === null) {
            return null;
        }

        if ($this->node !== null) {
            // Throws RuntimeException when the node is down (serve.php shows a 503).
            $stat = $this->node->stat($rel);
            return $stat === null ? null : ['filename' => $rel, 'path' => null, 'size' => $stat['size']];
        }

        $root = realpath($this->filesDir());
        if ($root === false) {
            return null;
        }

        $full = realpath($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel));
        if ($full === false || !is_file($full)) {
            return null;
        }
        // Must stay inside the download directory.
        if (!str_starts_with($full, $root . DIRECTORY_SEPARATOR)) {
            return null;
        }

        return [
            'filename' => $rel,
            'path'     => $full,
            'size'     => (int) filesize($full),
        ];
    }

    /**
     * The request path as a relative file name, or null when it can never be
     * a download: empty, "..", backslashes, NUL, or hidden segments (dotfiles
     * and dot-directories are never served).
     */
    public static function safeRelativePath(string $urlPath): ?string
    {
        $rel = trim($urlPath, '/');
        if ($rel === '' || str_contains($rel, "\0") || str_contains($rel, '\\') || str_contains($rel, '..')) {
            return null;
        }
        foreach (explode('/', $rel) as $segment) {
            if ($segment === '' || $segment[0] === '.') {
                return null;
            }
        }
        return $rel;
    }

    /** Is there a file with this (top-level, sanitized) name? */
    public function exists(string $name): bool
    {
        if ($name === '') {
            return false;
        }
        if ($this->node !== null) {
            return $this->node->stat($name) !== null;
        }
        return is_file($this->filesDir() . DIRECTORY_SEPARATOR . $name);
    }

    /** Delete a resolved file. Returns null on success, or an error message. */
    public function delete(array $file): ?string
    {
        if ($this->node !== null) {
            try {
                return $this->node->delete($file['filename']);
            } catch (RuntimeException $e) {
                return $e->getMessage();
            }
        }
        return @unlink($file['path']) ? null : 'Could not delete the file. Check that the files directory is writable for PHP.';
    }

    /** Rename a resolved file to a top-level name. Returns null on success, or an error message. */
    public function rename(array $file, string $newName): ?string
    {
        if ($this->node !== null) {
            try {
                return $this->node->rename($file['filename'], $newName);
            } catch (RuntimeException $e) {
                return $e->getMessage();
            }
        }
        $target = $this->filesDir() . DIRECTORY_SEPARATOR . $newName;
        if (is_file($target)) {
            return 'A file named "' . $newName . '" already exists.';
        }
        return @rename($file['path'], $target) ? null : 'Could not rename the file. Check that the files directory is writable for PHP.';
    }

    /** Make sure a `files` row exists for this file; returns its id. */
    public function ensureRecord(string $filename, int $size): int
    {
        $row = Database::fetch('SELECT id FROM files WHERE filename = ?', [$filename]);
        if ($row !== null) {
            Database::run('UPDATE files SET size = ?, missing = 0 WHERE id = ?', [$size, $row['id']]);
            return (int) $row['id'];
        }
        Database::run(
            'INSERT INTO files (filename, size, first_seen) VALUES (?, ?, ?)',
            [$filename, $size, now()]
        );
        return Database::lastId();
    }

    /** Bump the download counters of a file. */
    public function recordDownload(int $fileId): void
    {
        Database::run(
            'UPDATE files
                SET total_downloads = total_downloads + 1,
                    first_download  = COALESCE(first_download, ?),
                    last_download   = ?
              WHERE id = ?',
            [now(), now(), $fileId]
        );
    }

    /**
     * Scan files_dir and sync the files table: new files get a row, files
     * that disappeared are flagged missing (history is kept). With ~20 files
     * this is cheap enough to run on every dashboard load.
     */
    public function syncFromDisk(): void
    {
        $found = $this->scanStorage();
        if ($found === null) {
            return; // storage unreachable: never mark everything missing because of that
        }

        foreach ($found as $rel => $size) {
            $this->ensureRecord($rel, $size);
        }
        foreach (Database::fetchAll('SELECT id, filename FROM files WHERE missing = 0') as $row) {
            if (!isset($found[$row['filename']])) {
                Database::run('UPDATE files SET missing = 1 WHERE id = ?', [$row['id']]);
            }
        }
    }

    /** [relative path => size] of every visible file, or null if the storage cannot be read. */
    private function scanStorage(): ?array
    {
        if ($this->node !== null) {
            try {
                return $this->node->listFiles();
            } catch (RuntimeException $e) {
                $this->lastError = $e->getMessage();
                return null;
            }
        }

        $root = realpath($this->filesDir());
        if ($root === false) {
            $this->lastError = 'files_dir does not exist.';
            return null;
        }

        $found = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $entry) {
            if (!$entry->isFile()) {
                continue;
            }
            $rel = str_replace('\\', '/', substr($entry->getPathname(), strlen($root) + 1));
            if (str_starts_with(basename($rel), '.')) {
                continue;
            }
            $found[$rel] = (int) $entry->getSize();
        }
        return $found;
    }
}
