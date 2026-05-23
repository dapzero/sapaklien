<?php
/**
 * tripay_callback.php
 * URL ini didaftarkan di dashboard Tripay sebagai Callback URL.
 * Tripay akan POST ke sini setiap kali status transaksi berubah.
 */
require_once __DIR__ . '/db.php';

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

$privateKey  = getenv('TRIPAY_PRIVATE_KEY') ?: '';
$rawBody     = file_get_contents('php://input');
$callbackSig = $_SERVER['HTTP_X_CALLBACK_SIGNATURE'] ?? '';

// Verifikasi signature
$expectedSig = hash_hmac('sha256', $rawBody, $privateKey);
if (!hash_equals($expectedSig, $callbackSig)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid signature']);
    exit;
}

$data = json_decode($rawBody, true);
if (!$data) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid JSON']);
    exit;
}

$reference = $data['reference']     ?? '';
$status    = $data['status']        ?? '';
$paidAt    = $data['paid_at']       ?? null;

// Update status di tabel payments
$stmt = $pdo->prepare("UPDATE payments SET status=?, paid_at=? WHERE reference=?");
$stmt->execute([$status, $paidAt ? date('Y-m-d H:i:s', $paidAt) : null, $reference]);

// Jika PAID, aktifkan plan user
if ($status === 'PAID') {
    $row = $pdo->prepare("SELECT username, plan FROM payments WHERE reference=?");
    $row->execute([$reference]);
    $payment = $row->fetch();

    if ($payment) {
        $username = $payment['username'];
        $plan     = $payment['plan'];

        $quotaMap = ['starter' => 500, 'pro' => 2000, 'business' => -1];
        $quota    = $quotaMap[$plan] ?? 50;
        $expires  = date('Y-m-d H:i:s', strtotime('+30 days'));

        $pdo->prepare("UPDATE users SET plan=?, plan_expires_at=?, broadcast_quota=? WHERE username=?")
            ->execute([$plan, $expires, $quota, $username]);
    }
}

echo json_encode(['success' => true]);
