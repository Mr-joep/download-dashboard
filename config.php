<?php
return [
    'db_dsn'  => 'mysql:host=localhost;dbname=dow;charset=utf8mb4',
    'db_user' => 'dow', //user from the DB
    'db_pass' => 'Urs4HSXXuJf0KJ6LVvr7o5jlF', // password for the database user in the database server (this is a example password, you should change it to a secure one)

    'files_dir'    => '/home/dow/public_html/files',
    'serve_method' => 'xaccel',
    'xaccel_prefix' => '/_protected',
    'public_base_url' => 'https://dow.mr-joep.nl',
    'base_path' => '',

    'upload_enabled' => true,

    // ---- download node (speedtest.mr-joep.nl) -----------------------------
    // 'node': files live on the download node and are served from there via
    // signed links; 'local': files_dir on this server (old behaviour / dev).
    'storage'          => 'node',
    'node_public_url'  => 'https://speedtest.mr-joep.nl:81',
    'node_api_url'     => 'http://192.168.11.17:8081',  // LAN-only listener on the node
    'node_ip'          => '192.168.11.17',              // completion callbacks come from here
    // Secrets: copy from the node's /root/dlnode-secrets.txt. Keep them out of git.
    'node_link_secret'  => '',  // signs download links (node nginx secure_link)
    'node_api_secret'   => '',  // signs upload tickets + LAN API (node/config.php api_secret)
    'node_callback_key' => '',  // node -> /_node/complete (node nginx X-Node-Key)
    'node_chunk_size'   => 64 * 1024 * 1024,           // must fit the node's PHP post_max_size (74M)
    'default_link_ttl'  => 86400,                      // for files without their own setting

    'timezone' => 'Europe/Amsterdam',
    'trust_forwarded_for' => false,
    'rate_window' => 60,
    'rate_max' => 40,
];
