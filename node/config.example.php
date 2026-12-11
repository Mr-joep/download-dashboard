<?php
// Download node (speedtest.mr-joep.nl) configuration.
// Copy to node/config.php (not committed) and fill in the secret.
return [
    // Where the downloadable files live (the NAS share).
    'files_dir' => '/mnt/download',

    // Shared with the main server's config.php 'node_api_secret'.
    // Signs upload tickets and the LAN API. Generate with: openssl rand -hex 32
    'api_secret' => '',

    // The panel's origin, allowed to upload straight to this node (CORS).
    'allowed_origin' => 'https://dow.mr-joep.nl',
];
