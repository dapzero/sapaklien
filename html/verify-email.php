<?php
ini_set('session.cookie_path', '/');
session_start();
require 'db.php';

$msg   = '';
$type  = 'error';
$token = trim($_GET['token'] ?? '');

if ($token) {
    $stmt = $pdo->prepare("SELECT id, email_verified FROM users WHERE verification_token = ?");
    $stmt->execute([$token]);
    $user = $stmt->fetch();

    if (!$user) {
        $msg = "Token tidak valid atau sudah digunakan.";
    } elseif ($user['email_verified']) {
        $msg  = "Email sudah terverifikasi sebelumnya. Silakan login.";
        $type = 'success';
    } else {
        $pdo->prepare("UPDATE users SET email_verified = 1, verification_token = NULL WHERE id = ?")
            ->execute([$user['id']]);
        $msg  = "Email berhasil diverifikasi! Silakan login.";
        $type = 'success';
    }
} else {
    $msg = "Token tidak ditemukan.";
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Verifikasi Email - Sapaklien</title>
    <link rel="icon" href="logo.png" type="image/png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="style.css?v=<?= time() ?>">
</head>
<body>
    <div class="auth-container" style="text-align: center;">
        <a href="index.php" style="display: flex; align-items: center; justify-content: center; gap: 12px; margin-bottom: 25px; text-decoration: none;">
            <img src="logo.png?v=2" style="width: 45px; height: 45px; object-fit: contain;">
            <h1 style="font-size: 32px; font-weight: 800; margin: 0; color: #334155; letter-spacing: -0.5px;">
                <span style="color: #1a73e8;">Sapa</span>klien
            </h1>
        </a>

        <?php if ($type === 'success'): ?>
            <div style="font-size: 48px; margin-bottom: 16px;">✅</div>
            <h2 style="color: #15803d; font-size: 20px; font-weight: 700; margin-bottom: 10px;">Verifikasi Berhasil</h2>
            <p style="color: var(--text-muted); font-size: 14px; margin-bottom: 25px;"><?= htmlspecialchars($msg) ?></p>
            <a href="login.php" class="auth-btn" style="display: inline-block; text-decoration: none;">Masuk Sekarang</a>
        <?php else: ?>
            <div style="font-size: 48px; margin-bottom: 16px;">❌</div>
            <h2 style="color: var(--danger); font-size: 20px; font-weight: 700; margin-bottom: 10px;">Verifikasi Gagal</h2>
            <p style="color: var(--text-muted); font-size: 14px; margin-bottom: 25px;"><?= htmlspecialchars($msg) ?></p>
            <a href="register.php" style="color: var(--primary); text-decoration: none; font-weight: 600;">Daftar ulang</a>
        <?php endif; ?>
    </div>
</body>
</html>
