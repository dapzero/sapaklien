<?php
session_start();
require 'db.php';
require 'app_settings_helper.php';

if (!isset($_SESSION['username'])) { header("Location: login.php"); exit; }

// Buat tabel payments jika belum ada
$pdo->exec("CREATE TABLE IF NOT EXISTS payments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(255) NOT NULL,
    plan VARCHAR(20) NOT NULL,
    reference VARCHAR(100) NOT NULL UNIQUE,
    merchant_ref VARCHAR(100) NOT NULL,
    amount INT NOT NULL,
    status VARCHAR(20) DEFAULT 'UNPAID',
    payment_url TEXT,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    paid_at DATETIME DEFAULT NULL
)");

$plans = [
    'starter'  => ['label' => 'Starter',  'price' => 99000],
    'pro'      => ['label' => 'Pro',       'price' => 249000],
    'business' => ['label' => 'Business', 'price' => 599000],
];

$plan_key = $_GET['plan'] ?? '';
if (!isset($plans[$plan_key])) { header("Location: pricing.php"); exit; }

$plan     = $plans[$plan_key];
$username = $_SESSION['username'];

// Ambil email user
$userRow = $pdo->prepare("SELECT email FROM users WHERE username=?");
$userRow->execute([$username]);
$userRow = $userRow->fetch();
$email   = $userRow['email'] ?? '';

$apiKey       = getenv('TRIPAY_API_KEY')       ?: '';
$privateKey   = getenv('TRIPAY_PRIVATE_KEY')   ?: '';
$merchantCode = getenv('TRIPAY_MERCHANT_CODE') ?: '';
$apiUrl       = getenv('TRIPAY_API_URL')       ?: 'https://tripay.co.id/api-sandbox';

if (!$apiKey || !$privateKey || !$merchantCode) {
    die('<p style="font-family:sans-serif;padding:40px;color:red;">Tripay belum dikonfigurasi. Isi TRIPAY_API_KEY, TRIPAY_PRIVATE_KEY, dan TRIPAY_MERCHANT_CODE di file .env</p>');
}

$merchantRef = 'INV-' . strtoupper($username) . '-' . time();
$amount      = $plan['price'];
$signature   = hash_hmac('sha256', $merchantCode . $merchantRef . $amount, $privateKey);
$appUrl      = (isset($_SERVER['HTTPS']) ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'];

$payload = [
    'method'         => 'QRIS',   // default QRIS, bisa diganti atau dibuat pilihan
    'merchant_ref'   => $merchantRef,
    'amount'         => $amount,
    'customer_name'  => $username,
    'customer_email' => $email,
    'customer_phone' => '',
    'order_items'    => [[
        'sku'      => $plan_key,
        'name'     => 'Sapaklien Paket ' . $plan['label'],
        'price'    => $amount,
        'quantity' => 1,
    ]],
    'callback_url'   => $appUrl . '/tripay_callback.php',
    'return_url'     => $appUrl . '/payment_status.php?ref=' . $merchantRef,
    'expired_time'   => time() + (24 * 60 * 60), // 24 jam
    'signature'      => $signature,
];

$ch = curl_init($apiUrl . '/transaction/create');
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    'Content-Type: application/json',
    'Authorization: Bearer ' . $apiKey,
]);
curl_setopt($ch, CURLOPT_TIMEOUT, 15);
$res  = curl_exec($ch);
$err  = curl_error($ch);
curl_close($ch);

if ($err) {
    die('<p style="font-family:sans-serif;padding:40px;color:red;">Gagal terhubung ke Tripay: ' . htmlspecialchars($err) . '</p>');
}

$result = json_decode($res, true);

if (!($result['success'] ?? false)) {
    $msg = $result['message'] ?? 'Gagal membuat transaksi.';
    die('<p style="font-family:sans-serif;padding:40px;color:red;">Error Tripay: ' . htmlspecialchars($msg) . '</p>');
}

$txData     = $result['data'];
$reference  = $txData['reference'];
$paymentUrl = $txData['checkout_url'];

// Simpan ke DB
$pdo->prepare("INSERT INTO payments (username, plan, reference, merchant_ref, amount, status, payment_url) VALUES (?,?,?,?,?,?,?)
    ON DUPLICATE KEY UPDATE status=status")
    ->execute([$username, $plan_key, $reference, $merchantRef, $amount, 'UNPAID', $paymentUrl]);

// Redirect ke halaman pembayaran Tripay
header("Location: $paymentUrl");
exit;
