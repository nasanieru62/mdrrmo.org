<?php
declare(strict_types=1);

// Copy this file to local.php and enter settings for your installation.
return [
    'base_url' => 'http://localhost/municipal-bayanihan/public',
    'dsn' => 'mysql:host=127.0.0.1;port=3306;dbname=mdrrmodb;charset=utf8mb4',
    'db_user' => 'root',
    'db_password' => '',
    'mail_mode' => 'log',
    'mail_from' => '',
    'gcash_details' => '',
    'bank_details' => '',
    // This puts private files beside htdocs for the standard XAMPP installation.
    'storage' => dirname(__DIR__, 3) . '/municipal-bayanihan-private',
];
