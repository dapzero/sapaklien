<?php
ini_set('session.cookie_path', '/');
session_start();
require 'db.php';

if (isset($_SESSION['username'])) {
    header("Location: chat.php");
    exit;
}

$error_msg   = '';
$success_msg = '';
$token       = trim($_GET['token'] ?? $_POST['token'] ?? '');

// Validate token
$user = null;
if ($token) {
    $stmt = $pdo->prepare("SELECT id, username FROM users WHERE reset_token = ? AND reset_token_expires > NOW()");
    $stmt->execute([$token]);
    $user = $stmt->fetch();
}

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    if (!$user) {
        $error_msg = "Token tidak valid atau sudah kedaluwarsa.";
    } else {
        $password = $_POST['password'];
        $confirm  = $_POST['confirm_password'];

        if (strlen($password) < 6) {
            $error_msg = "Password minimal 6 karakter.";
        } elseif ($password !== $confirm) {
            $error_msg = "Konfirmasi password tidak cocok.";
        } else {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $pdo->prepare("UPDATE users SET password = ?, reset_token = NULL, reset_token_expires = NULL WHERE id = ?")
                ->execute([$hash, $user['id']]);
            $success_msg = "Password berhasil diubah! Silakan login.";
            $user = null; // hide form
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Reset Password - Sapaklien</title>
    <link rel="icon" href="logo.png" type="image/png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="style.css?v=<?= time() ?>">
</head>
<body>
    <div class="auth-container">
        <div style="text-align: center; margin-bottom: 25px;">
            <a href="index.php" style="display: flex; align-items: center; justify-content: center; gap: 12px; margin-bottom: 5px; text-decoration: none;">
                <img src="logo.png?v=2" style="width: 45px; height: 45px; object-fit: contain; flex-shrink: 0;">
                <h1 style="font-size: 32px; font-weight: 800; margin: 0; color: #334155; letter-spacing: -0.5px; line-height: 1;">
                    <span style="color: #1a73e8;">Sapa</span>klien
                </h1>
            </a>
            <p style="font-size: 13px; color: #64748b; margin: 0; font-weight: 500;">Asisten Sapa Klien Otomatis</p>
        </div>

        <?php if ($error_msg): ?>
            <div style="color: var(--danger); font-size: 13px; font-weight: 500; margin-bottom: 20px; padding: 12px; background: #fef2f2; border-radius: var(--radius-sm); border: 1px solid #fecaca;">
                <i class="fa-solid fa-triangle-exclamation"></i> <?= htmlspecialchars($error_msg) ?>
            </div>
        <?php endif; ?>
        <?php if ($success_msg): ?>
            <div style="color: #15803d; font-size: 13px; font-weight: 500; margin-bottom: 20px; padding: 12px; background: #f0fdf4; border-radius: var(--radius-sm); border: 1px solid #bbf7d0;">
                <i class="fa-solid fa-circle-check"></i> <?= htmlspecialchars($success_msg) ?>
            </div>
        <?php endif; ?>

        <h2 style="font-size: 20px; font-weight: 700; margin-bottom: 5px; color: var(--text-main);">Reset Password</h2>
        <p style="font-size: 14px; color: var(--text-muted); margin-bottom: 25px;">Buat password baru untuk akun Anda</p>

        <?php if ($user && !$success_msg): ?>
        <form method="POST">
            <input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">

            <div class="input-wrap" style="position: relative; display: flex; align-items: center; margin-bottom: 16px;">
                <input type="password" id="newPass" name="password" class="auth-input" placeholder="Password Baru" style="margin-bottom:0; width:100%; padding-right: 40px;" required minlength="6">
                <i class="fa-solid fa-eye-slash" onclick="togglePass('newPass', this)" style="position: absolute; right: 15px; color: var(--text-muted); cursor: pointer;"></i>
            </div>

            <div class="input-wrap" style="position: relative; display: flex; align-items: center; margin-bottom: 16px;">
                <input type="password" id="confirmPass" name="confirm_password" class="auth-input" placeholder="Konfirmasi Password Baru" style="margin-bottom:0; width:100%; padding-right: 40px;" required minlength="6">
                <i class="fa-solid fa-eye-slash" onclick="togglePass('confirmPass', this)" style="position: absolute; right: 15px; color: var(--text-muted); cursor: pointer;"></i>
            </div>

            <button type="submit" class="auth-btn">Simpan Password Baru</button>
        </form>
        <?php elseif (!$user && !$success_msg): ?>
            <p style="color: var(--danger); font-size: 14px;">Token tidak valid atau sudah kedaluwarsa.</p>
            <a href="forgot-password.php" style="color: var(--primary); text-decoration: none; font-weight: 600;">Minta link baru</a>
        <?php endif; ?>

        <p style="margin-top: 25px; font-size: 14px; color: var(--text-muted);">
            <a href="login.php" style="color: var(--primary); text-decoration: none; font-weight: 600;">← Kembali ke Login</a>
        </p>
    </div>

    <script>
        function togglePass(inputId, icon) {
            const input = document.getElementById(inputId);
            if (input.type === 'password') {
                input.type = 'text';
                icon.classList.replace('fa-eye-slash', 'fa-eye');
                icon.style.color = 'var(--primary)';
            } else {
                input.type = 'password';
                icon.classList.replace('fa-eye', 'fa-eye-slash');
                icon.style.color = 'var(--text-muted)';
            }
        }
    </script>
</body>
</html>
