<?php
ini_set('session.cookie_path', '/');
ini_set('session.cookie_httponly', 1);
ini_set('session.cookie_secure', isset($_SERVER['HTTPS']) ? 1 : 0);
ini_set('session.gc_maxlifetime', 7200);
ini_set('session.cookie_lifetime', 7200);
session_start();
error_reporting(0);
ini_set('display_errors', 0);
require 'db.php';
require 'mailer.php';

if (isset($_SESSION['username'])) {
    header("Location: chat.php");
    exit;
}

// CSRF token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$error_msg = '';
$success_msg = '';

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    // Validasi CSRF
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $error_msg = "Request tidak valid.";
    } else {
        $username = trim($_POST['username']);
        $email    = trim($_POST['email']);
        $password = $_POST['password'];
        $confirm  = $_POST['confirm_password'];

        if (empty($username) || empty($email) || empty($password)) {
            $error_msg = "Semua field wajib diisi.";
        } elseif (!preg_match('/^[a-zA-Z0-9_]{3,30}$/', $username)) {
            $error_msg = "Username hanya boleh huruf, angka, underscore (3-30 karakter).";
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error_msg = "Format email tidak valid.";
        } elseif (strlen($password) < 6) {
            $error_msg = "Password minimal 6 karakter.";
        } elseif ($password !== $confirm) {
            $error_msg = "Konfirmasi password tidak cocok.";
        } else {
            try {
                $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ? OR username = ?");
                $stmt->execute([$email, $username]);
                if ($stmt->rowCount() > 0) {
                    // Pesan generik — tidak membocorkan apakah email atau username yang sudah ada
                    $error_msg = "Data pendaftaran tidak valid atau sudah digunakan.";
                } else {
                    $hash  = password_hash($password, PASSWORD_DEFAULT);
                    $token = bin2hex(random_bytes(32));

                    $pdo->prepare("INSERT INTO users (username, email, password, email_verified, verification_token) VALUES (?, ?, ?, 0, ?)")
                        ->execute([$username, $email, $hash, $token]);

                    $appUrl = (isset($_SERVER['HTTPS']) ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'];
                    $link   = "$appUrl/verify-email.php?token=$token";
                    $name   = htmlspecialchars($username);
                    $body   = "
                    <div style='font-family:Inter,Arial,sans-serif;max-width:560px;margin:0 auto;background:#ffffff;border-radius:12px;overflow:hidden;border:1px solid #e2e8f0;'>
                        <div style='background:linear-gradient(135deg,#1a73e8,#0f4fa8);padding:36px 32px;text-align:center;'>
                            <h1 style='color:#ffffff;margin:0;font-size:26px;font-weight:800;letter-spacing:-0.5px;'>🎉 Selamat Datang di Sapaklien!</h1>
                            <p style='color:#bfdbfe;margin:8px 0 0;font-size:14px;'>Satu langkah lagi untuk memulai perjalanan Anda</p>
                        </div>
                        <div style='padding:36px 32px;'>
                            <p style='font-size:16px;color:#1e293b;margin:0 0 12px;'>Halo, <strong>$name</strong>! 👋</p>
                            <p style='font-size:14px;color:#475569;line-height:1.7;margin:0 0 16px;'>
                                Terima kasih telah mendaftar di <strong>Sapaklien</strong> — platform otomatisasi WhatsApp yang akan membantu Anda menyapa klien dengan lebih cepat, cerdas, dan personal.
                            </p>
                            <p style='font-size:14px;color:#475569;line-height:1.7;margin:0 0 24px;'>
                                Untuk mengaktifkan akun Anda dan mulai menggunakan semua fitur, silakan verifikasi alamat email Anda dengan menekan tombol di bawah ini:
                            </p>
                            <div style='text-align:center;margin:28px 0;'>
                                <a href='$link' style='background:#1a73e8;color:#ffffff;padding:14px 32px;border-radius:8px;text-decoration:none;display:inline-block;font-size:15px;font-weight:700;letter-spacing:0.3px;'>✅ Verifikasi Email Saya</a>
                            </div>
                            <p style='font-size:13px;color:#64748b;line-height:1.6;margin:0 0 8px;'>
                                Atau salin dan tempel tautan berikut ke browser Anda:
                            </p>
                            <p style='font-size:12px;color:#94a3b8;word-break:break-all;background:#f8fafc;padding:10px 14px;border-radius:6px;border:1px solid #e2e8f0;margin:0 0 24px;'>$link</p>
                            <hr style='border:none;border-top:1px solid #e2e8f0;margin:24px 0;'>
                            <p style='font-size:13px;color:#94a3b8;line-height:1.6;margin:0;'>
                                ⏰ Tautan ini hanya berlaku selama <strong>24 jam</strong>. Jika Anda tidak merasa mendaftar di Sapaklien, Anda dapat mengabaikan email ini dengan aman — akun tidak akan diaktifkan.
                            </p>
                        </div>
                        <div style='background:#f8fafc;padding:20px 32px;text-align:center;border-top:1px solid #e2e8f0;'>
                            <p style='font-size:12px;color:#94a3b8;margin:0;'>© " . date('Y') . " Sapaklien · Dikirim otomatis, mohon tidak membalas email ini.</p>
                        </div>
                    </div>
                    ";
                    sendMail($email, $username, 'Verifikasi Email - Sapaklien', $body);
                    $success_msg = "Akun berhasil dibuat! Cek email Anda untuk verifikasi.";
                }
            } catch (PDOException $e) {
                error_log("Register DB error: " . $e->getMessage());
                $error_msg = "Terjadi kesalahan sistem. Silakan coba lagi.";
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Daftar - Sapaklien</title>
    <link rel="icon" href="logo.png" type="image/png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="style.css?v=<?= time(); ?>">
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

        <h2 style="font-size: 20px; font-weight: 700; margin-bottom: 5px; color: var(--text-main);">Buat Akun Baru</h2>
        <p style="font-size: 14px; color: var(--text-muted); margin-bottom: 25px;">Mulai otomatisasi WhatsApp Anda</p>

        <?php if (!$success_msg): ?>
        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
            <input type="text" name="username" class="auth-input" placeholder="Username (huruf, angka, _)" value="<?= htmlspecialchars($_POST['username'] ?? '') ?>" required autofocus>
            <input type="email" name="email" class="auth-input" placeholder="Masukkan Email Anda" value="<?= htmlspecialchars($_POST['email'] ?? '') ?>" required>

            <div class="input-wrap" style="position: relative; display: flex; align-items: center; margin-bottom: 16px;">
                <input type="password" id="regPass" name="password" class="auth-input" placeholder="Buat Password Baru" style="margin-bottom:0; width:100%; padding-right: 40px;" required minlength="6">
                <i class="fa-solid fa-eye-slash" onclick="togglePass('regPass', this)" style="position: absolute; right: 15px; color: var(--text-muted); cursor: pointer;"></i>
            </div>

            <div class="input-wrap" style="position: relative; display: flex; align-items: center; margin-bottom: 16px;">
                <input type="password" id="regConfirm" name="confirm_password" class="auth-input" placeholder="Konfirmasi Password" style="margin-bottom:0; width:100%; padding-right: 40px;" required minlength="6">
                <i class="fa-solid fa-eye-slash" onclick="togglePass('regConfirm', this)" style="position: absolute; right: 15px; color: var(--text-muted); cursor: pointer;"></i>
            </div>

            <button type="submit" class="auth-btn" style="background: #0f172a;">Daftar Akun</button>
        </form>
        <?php endif; ?>

        <p style="margin-top: 25px; font-size: 14px; color: var(--text-muted);">
            Sudah punya akun? <a href="login.php" style="color: var(--primary); text-decoration: none; font-weight: 600;">Masuk di sini</a>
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
