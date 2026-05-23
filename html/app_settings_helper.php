<?php
// app_settings_helper.php — include setelah db.php
// Baca setting dari DB, fallback ke .env

function get_app_setting(PDO $pdo, string $key, string $default = ''): string {
    static $cache = [];
    if (isset($cache[$key])) return $cache[$key];
    $s = $pdo->prepare("SELECT `value` FROM app_settings WHERE `key`=?");
    $s->execute([$key]);
    $r = $s->fetchColumn();
    $cache[$key] = $r !== false ? $r : $default;
    return $cache[$key];
}

function get_tripay_config(PDO $pdo): array {
    // Prioritas: DB → .env
    return [
        'api_key'       => get_app_setting($pdo, 'tripay_api_key')       ?: (getenv('TRIPAY_API_KEY')       ?: ''),
        'private_key'   => get_app_setting($pdo, 'tripay_private_key')   ?: (getenv('TRIPAY_PRIVATE_KEY')   ?: ''),
        'merchant_code' => get_app_setting($pdo, 'tripay_merchant_code') ?: (getenv('TRIPAY_MERCHANT_CODE') ?: ''),
        'api_url'       => get_app_setting($pdo, 'tripay_api_url')       ?: (getenv('TRIPAY_API_URL')       ?: 'https://tripay.co.id/api-sandbox'),
    ];
}
