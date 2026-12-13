<?php
// Copy this file to config.php on the server and fill in real values.
// config.php is git-ignored: never commit database passwords or the setup key.
return [
    // InfinityFree / shared hosting: MySQL details from the control panel ("MySQL Databases").
    'db_driver' => 'mysql',
    'db_host' => 'sqlXXX.infinityfree.com',
    'db_name' => 'if0_XXXXXXX_kochat',
    'db_user' => 'if0_XXXXXXX',
    'db_pass' => 'CHANGE_ME',

    // Local development alternative:
    // 'db_driver' => 'sqlite',
    // Keep the database OUTSIDE the web root: `php -S` ignores .htaccess and would serve it.
    // 'sqlite_path' => dirname(__DIR__) . '/kochat-data/kochat.sqlite',

    // Long random string. Needed once by setup.php to create the owner account.
    'setup_key' => 'CHANGE_ME_TO_A_LONG_RANDOM_STRING',
];
