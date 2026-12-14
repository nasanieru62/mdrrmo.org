<?php
declare(strict_types=1);

return [
    'name' => 'Municipal Bayanihan',
    'timezone' => 'Asia/Manila',
    'base_url' => rtrim((string) getenv('APP_BASE_URL'), '/'),
    'dsn' => getenv('DB_DSN') ?: 'mysql:host=127.0.0.1;port=3306;dbname=mdrrmodb;charset=utf8mb4',
    'db_user' => getenv('DB_USER') ?: 'root',
    'db_password' => getenv('DB_PASSWORD') === false ? '' : getenv('DB_PASSWORD'),
    'storage' => getenv('APP_STORAGE_PATH') ?: dirname(__DIR__) . '/uploads',
    'mail_mode' => getenv('APP_MAIL_MODE') ?: 'mail',
    'mail_from' => getenv('APP_MAIL_FROM') ?: '',
    'gcash_details' => getenv('APP_GCASH_DETAILS') ?: '',
    'bank_details' => getenv('APP_BANK_DETAILS') ?: '',
    'insecure_dev_cookies' => getenv('APP_INSECURE_DEV_COOKIES') === '1',
];
