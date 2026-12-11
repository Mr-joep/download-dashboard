# Download tracking system

Lightweight, self-hosted download tracker for an nginx download server.
Plain PHP 8 + MariaDB, Bootstrap 5 and Chart.js (both bundled locally),
no Composer, no frameworks, no external APIs.

**Existing download URLs keep working unchanged** (`https://domain/file.zip`).
Every request is logged *before* the file is served; the actual transfer is done
by nginx via `X-Accel-Redirect`, so even a 260 GB file never touches PHP memory.

## What it does

- Logs every request: downloads, 404s, unknown files, directory scans, suspicious requests.
- Tracks per file: first/last download, total downloads — the file list syncs
  automatically from disk, no manual importing.
- Detects known bots (Googlebot, Bingbot, AI crawlers, SEO tools, scanners — seeded
  in `schema.sql`) plus suspicious behaviour: directory brute forcing (`/wp-admin`,
  `/.env`, …), vulnerability-scanner user agents, high request rates. Logging only,
  no automatic banning.
- Marks a download **completed** when nginx reports that at least the whole file
  went out (`post_action` → `complete.php`); resumes/range segments are logged but
  not double-counted.
- Bootstrap dark dashboard: overview, live visitors (auto-refresh), recent
  downloads, top downloads (click "Downloads"/"Requests" to sort), top IPs,
  bots, 404s, search, Chart.js statistics, an upload manager with overwrite
  confirmation and download-link generator, and a Storage tab (rename,
  delete, permanently purge a deleted file's history). **No login** — anyone
  who can reach `/panel/` can use it.

## Layout as deployed on this server

```
/home/dow/public_html/
├── config.php            live configuration (db creds, files_dir, secrets)
├── config.example.php    documents every config.php option
├── schema.sql             database schema + seeded bot signatures
├── nginx-example.conf     original upstream example (kept for reference only —
│                          the live nginx config differs, see below)
├── dev-router.php         router for `php -S` local development
├── src/                   PHP classes (Database, BotDetector, FileRepository, ...)
├── public/                nginx docroot
│   ├── serve.php          entry point for ALL download traffic
│   ├── complete.php       nginx post_action callback (internal only)
│   └── panel/             dashboard (no login)
└── files/                 files_dir — the actual downloadable files live here
```

`config.php`, `schema.sql`, `src/`, and `.git` sit inside `public_html` but are
**never web-reachable**: nginx's `root` points at `public_html/public`, not
`public_html` itself, and `public/`'s catch-all (`location /` → `serve.php`)
never falls through to serving arbitrary static files, so those paths return
serve.php's own 404 regardless of what's actually on disk there.

To add a new download: drop the file into `/home/dow/public_html/files/` (or
upload it through the panel). It appears in the dashboard automatically, and
`https://domain/<filename>` starts working immediately — no config
changes, no restart.

## nginx

The live vhost is `/etc/nginx/sites-available/domain.conf`, generated
from `nginx-example.conf` but adapted for this Virtualmin-managed server:
root points at `public_html/public`, `/_protected/` (the X-Accel-Redirect
target) is aliased to `public_html/files/`, and the existing SSL cert paths /
webmail / admin subdomain redirects Virtualmin manages were preserved. A
backup of the pre-deploy config is at `/root/domain.conf.bak`.

`/phpmyadmin/` has its own `root /home/dow/public_html;` location block,
since the phpMyAdmin install lives at `public_html/phpmyadmin/`, outside the
app's `public/` docroot. If Virtualmin's "PHP script execution mode" toggle
is changed again in the UI, it may re-append its own generic `location ~
"\.php(/|$)"` block at the bottom of this file — that block has always been
broken (no `SCRIPT_FILENAME`, no `fastcgi_split_path_info`) and is redundant
with the explicit per-path blocks already here; delete it if it reappears.

Traffic normally arrives via Cloudflare (Zero Trust in front of `/panel/*`);
`/etc/nginx/conf.d/cloudflare-realip.conf` maps Cloudflare's `CF-Connecting-IP`
header back onto `$remote_addr` for connections that actually originate from
Cloudflare's published ranges, so IPs logged by the app (Top IPs, bot-rate
detection, etc.) are the real visitor IP, not Cloudflare's edge IP. The
origin's real IP is still directly reachable though (bypassing both
Cloudflare and Access) — see `/home/dow/questions.md`.

Reload after editing:

```
nginx -t && systemctl reload nginx
```

## Download node (speedtest.mr-joep.nl) — `storage => 'node'`

The files no longer live on the main server. They live on the **download
node** (`download-server`, 192.168.11.17, files on the NAS share
`/mnt/download`), which is also the only place the bytes are served from.
The main server keeps the landing page, panel, database, logging and the
shareable link `https://dow.mr-joep.nl/<file>`.

```
visitor ── https://dow.mr-joep.nl/file.zip ──► main: serve.php (log, bot checks)
        ◄── 302 https://speedtest.mr-joep.nl:81/f/file.zip?d=<dlid>&e=<expires>&s=<sig>
        ── GET (signed) ──────────────────────► node nginx: secure_link check, sendfile
                                                 └─ post_action ─► main /_node/complete?d=&b=  (LAN)
panel browser ── upload_ticket ──► main api.php
              ── chunks + ticket ─► node /_u (agent.php) → /mnt/download
              ── upload_done ─────► main api.php (registers file, returns link)
main panel ── list/stat/delete/rename (HMAC) ──► node 192.168.11.17:8081 (LAN only)
```

- **Stealth:** on port 81 everything except a correctly signed link (or a
  valid upload from the panel) gets the connection dropped without a reply
  (nginx `444`). Wrong/missing SNI → TLS handshake refused; plain HTTP → dropped.
- **Link lifetime per file** (Upload form, and changeable under Storage):
  1 hour / 24 hours / 1 week / 1 month / never (`files.link_ttl`). The dow
  link never expires; each click mints a node link valid that long, which is
  also how long a paused download can be resumed. A correctly signed but
  expired node link redirects back to the dow link for a fresh one.
- **Completion:** the node reports bytes per transfer; resumes/segments of
  one link add up (`RequestLogger::addTransfer`).
- Files copied onto the NAS share directly are picked up automatically, as before.
- **Live page:** progress and speed are measured on the node. nginx sends a
  start and an end event per download to `/run/dlnode/events.sock`. The
  `dlnode-live` service (`node/dl-live.py`) matches them to the kernel's TCP
  counters (`ss`, bytes the client acknowledged) every second, and the panel
  reads the result via the node API (`api/live`). This is why port 81 has no
  HTTP/2 and no keep-alive on `/f/`: one connection is one download.

Code: `src/StorageNode.php` (main side), `node/` (node side: `agent.php`,
`nginx-speedtest.conf`, `php-fpm-dlnode.conf`, `install.sh`).

### Setting it up

Node (this repo checked out on the node):

1. `sudo node/install.sh <main-server-LAN-IP>`. Re-run it after a `git pull`
   or an IP change. The first run writes `/root/dlnode-secrets.txt` and a temporary self-signed cert.
2. Let's Encrypt via the Cloudflare DNS challenge (port 81 can't do HTTP-01):
   put a Cloudflare API token (Zone → DNS → Edit, zone mr-joep.nl) in
   `/root/.secrets/cloudflare.ini` as `dns_cloudflare_api_token = …` (chmod 600), then
   `certbot certonly --dns-cloudflare --dns-cloudflare-credentials /root/.secrets/cloudflare.ini -d speedtest.mr-joep.nl --deploy-hook "systemctl reload nginx"`
   and run `node/install.sh <ip>` once more to switch to the real cert.
3. Router: forward external TCP 81 → 192.168.11.17:81 (not 8081).
   Cloudflare DNS: `speedtest` A record, **DNS only** (grey cloud).

Main server:

1. `git pull`, then `mysql -u dow -p dow < migrations/002_link_ttl.sql`.
2. In `config.php`, fill `node_link_secret`, `node_api_secret`,
   `node_callback_key` from the node's `/root/dlnode-secrets.txt`. PHP needs the
   curl extension.
3. Add the `location = /_node/complete` block from `nginx-example.conf` to the
   live vhost, above `location /`, and reload nginx.

`'storage' => 'local'` restores the old behaviour (files_dir + X-Accel-Redirect),
e.g. for local development.

## How a download flows (production, `storage => 'local'`)

1. Client requests `/file.zip`; nginx passes it to `public/serve.php`.
2. serve.php detects bots/suspicious patterns, upserts the `files` row and
   inserts a `downloads` row (`completed = 0`).
3. serve.php replies with `X-Accel-Redirect: /_protected/file.zip?dlid=<id>&tok=<hmac>`.
4. nginx streams the file (sendfile, ranges, resume — PHP is already done).
5. When the transfer ends, nginx's `post_action` calls `complete.php`, which
   marks the row `finished_at` / `bytes_sent` / `completed = 1` if the whole
   file went out.

**Note on step 5**, since it differs from a naive reading of `nginx-example.conf`:
nginx's `post_action` subrequest only ever sees the *original* client request
(`GET /file.zip`, no query string) — not the `dlid`/`tok` appended to the
X-Accel-Redirect target in step 3, and not any response header serve.php sets
either (X-Accel-Redirect discards the whole original response once the
internal redirect happens). So `complete.php` can't use the signed id at all;
instead it matches the open `downloads` row by **path + IP** (both of which
nginx *does* preserve for `post_action`), picking the most recent unfinished
one. Unambiguous at this app's scale (~20 files, a handful of downloads/day).
See `RequestLogger::finalizeByPathIp()`.

## Local development (no nginx)

For local testing, copy `config.example.php` to `config.php` and set
`files_dir` to a local `storage/` directory and `serve_method` to `'php'`
(PHP streams the file itself in 256 KB chunks — dev only, not what's running
in production here).

```
mysql -u root downtrack < schema.sql     # after creating the database
php -S 127.0.0.1:8080 -t public dev-router.php
```

- Download: `http://127.0.0.1:8080/yourfile.zip`
- Panel: `http://127.0.0.1:8080/panel/`

An `.htaccess` is included for testing under Apache/XAMPP instead; set
`base_path` in config.php to the subdirectory prefix (e.g. `/down/public`).

## Extending (future features)

The spec's future features (password protected downloads, temporary / one-time /
signed / expiring links) all hook into one place: the **access control hook**
marked in `public/serve.php`, right before the request is logged as a download.
The `settings` table is reserved for their configuration. Bot signatures can be
managed in the `bots` table without code changes.

## Summary tables (panel speed)

The `downloads` log keeps every request forever and is mostly scanner noise
(millions of 404s), so the panel never aggregates it directly. Totals, "top
missing paths", Top IPs and all charts come from `daily_stats`, `path_stats`
and `ip_stats`. `StatsRollup::catchUp()` keeps those up to date by adding up
only the log rows logged since the last run (watermark `settings.rollup_last_id`).
It runs on every panel page load (usually a few ms), so nothing extra happens
while a visitor's request is logged. The row listings still read the log, 50
rows per page. Search shows Newer/Older without an exact total, and the IP
filter matches IPs that *start with* the input, so it can use the index.

- First install / after restoring an old DB: `php bin/rebuild-stats.php`
- Numbers look off: `php bin/rebuild-stats.php --reset` (rebuilds from the full log, ~1–2 min)

## Notes

- `downloads` stores **all** requests (also 404s and probes), per the spec.
- All timestamps are stored in the timezone from `config.php` by PHP; the
  database's own timezone is never used.
- A download is *counted* once: Range requests that don't start at byte 0
  (resumes, download-manager segments) are logged but don't bump counters.
- Uploads are CSRF-protected and PHP file extensions are refused, but the
  panel itself has no authentication — see "What it does" above.
