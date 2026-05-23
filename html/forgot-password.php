<?php
ini_set('session.cookie_path', '/');
session_start();
require 'db.php';
require 'mailer.php';

if (isset($_SESSION['username'])) {
    header("Location: chat.php");
    exit;
}

$error_msg   = '';
$success_msg = '';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $error_msg = "Request tidak valid.";
    } else {
    $email = trim($_POST['email']);

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error_msg = "Format email tidak valid.";
    } else {
        $stmt = $pdo->prepare("SELECT id, username FROM users WHERE email = ?");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user) {
            $error_msg = "Email tersebut belum terdaftar di sistem kami.";
        } else {
            $success_msg = "Link reset password telah dikirim ke email Anda.";
            $token   = bin2hex(random_bytes(32));
            $expires = date('Y-m-d H:i:s', time() + 3600); // 1 hour

            $pdo->prepare("UPDATE users SET reset_token = ?, reset_token_expires = ? WHERE id = ?")
                ->execute([$token, $expires, $user['id']]);

            $appUrl = (isset($_SERVER['HTTPS']) ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'];
            $link   = "$appUrl/reset-password.php?token=$token";
            $name   = htmlspecialchars($user['username']);
            $body   = "
            <div style='font-family:Inter,Arial,sans-serif;max-width:560px;margin:0 auto;background:#ffffff;border-radius:12px;overflow:hidden;border:1px solid #e2e8f0;'>
                <div style='background:linear-gradient(135deg,#1a73e8,#0f4fa8);padding:36px 32px;text-align:center;'>
                    <h1 style='color:#ffffff;margin:0;font-size:26px;font-weight:800;letter-spacing:-0.5px;'>🔐 Permintaan Reset Password</h1>
                    <p style='color:#bfdbfe;margin:8px 0 0;font-size:14px;'>Kami menerima permintaan untuk mengatur ulang kata sandi Anda</p>
                </div>
                <div style='padding:36px 32px;'>
                    <p style='font-size:16px;color:#1e293b;margin:0 0 12px;'>Halo, <strong>$name</strong>! 👋</p>
                    <p style='font-size:14px;color:#475569;line-height:1.7;margin:0 0 16px;'>
                        Kami menerima permintaan untuk mereset kata sandi akun <strong>Sapaklien</strong> Anda. Jangan khawatir, ini adalah hal yang wajar dan kami siap membantu Anda mendapatkan kembali akses ke akun Anda.
                    </p>
                    <p style='font-size:14px;color:#475569;line-height:1.7;margin:0 0 24px;'>
                        Klik tombol di bawah ini untuk membuat kata sandi baru. Tautan ini hanya berlaku selama <strong>1 jam</strong> demi keamanan akun Anda.
                    </p>
                    <div style='text-align:center;margin:28px 0;'>
                        <a href='$link' style='background:#1a73e8;color:#ffffff;padding:14px 32px;border-radius:8px;text-decoration:none;display:inline-block;font-size:15px;font-weight:700;letter-spacing:0.3px;'>🔑 Reset Password Saya</a>
                    </div>
                    <p style='font-size:13px;color:#64748b;line-height:1.6;margin:0 0 8px;'>
                        Atau salin dan tempel tautan berikut ke browser Anda:
                    </p>
                    <p style='font-size:12px;color:#94a3b8;word-break:break-all;background:#f8fafc;padding:10px 14px;border-radius:6px;border:1px solid #e2e8f0;margin:0 0 24px;'>$link</p>
                    <hr style='border:none;border-top:1px solid #e2e8f0;margin:24px 0;'>
                    <p style='font-size:13px;color:#94a3b8;line-height:1.6;margin:0;'>
                        🛡️ Jika Anda <strong>tidak</strong> meminta reset password ini, abaikan email ini. Kata sandi Anda tidak akan berubah dan akun Anda tetap aman. Jika Anda merasa ada aktivitas mencurigakan, segera hubungi tim kami.
                    </p>
                </div>
                <div style='background:#f8fafc;padding:20px 32px;text-align:center;border-top:1px solid #e2e8f0;'>
                    <p style='font-size:12px;color:#94a3b8;margin:0;'>© " . date('Y') . " Sapaklien · Dikirim otomatis, mohon tidak membalas email ini.</p>
                </div>
            </div>
            ";
            sendMail($email, $user['username'], 'Reset Password - Sapaklien', $body);
        }
    }
    } // end else csrf
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Lupa Password - Sapaklien</title>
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

        <h2 style="font-size: 20px; font-weight: 700; margin-bottom: 5px; color: var(--text-main);">Lupa Password</h2>
        <p style="font-size: 14px; color: var(--text-muted); margin-bottom: 25px;">Masukkan email untuk menerima link reset password</p>

        <?php if (!$success_msg): ?>
        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
            <input type="email" name="email" class="auth-input" placeholder="Masukkan Email Anda" required autofocus>
            <button type="submit" class="auth-btn">Kirim Link Reset</button>
        </form>
        <?php endif; ?>

        <p style="margin-top: 25px; font-size: 14px; color: var(--text-muted);">
            <a href="login.php" style="color: var(--primary); text-decoration: none; font-weight: 600;">← Kembali ke Login</a>
        </p>
    </div>
</body>
</html>
