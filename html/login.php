<?php
ini_set('session.cookie_path', '/');
ini_set('session.cookie_httponly', 1);
ini_set('session.cookie_secure', isset($_SERVER['HTTPS']) ? 1 : 0);
session_start();
error_reporting(0);
ini_set('display_errors', 0);

require 'db.php';

if (isset($_SESSION['username'])) {
    header("Location: chat.php");
    exit;
}

$error_msg = '';

// Rate limiting: max 5 percobaan per IP per 15 menit (disimpan di database)
$ip = $_SERVER['REMOTE_ADDR'];
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS login_attempts (
        ip VARCHAR(45) PRIMARY KEY,
        attempts INT DEFAULT 0,
        last_attempt INT DEFAULT 0
    )");
    $stmt = $pdo->prepare("SELECT attempts, last_attempt FROM login_attempts WHERE ip = ?");
    $stmt->execute([$ip]);
    $rate = $stmt->fetch();
    if (!$rate || (time() - $rate['last_attempt']) > 900) {
        $pdo->prepare("INSERT INTO login_attempts (ip, attempts, last_attempt) VALUES (?, 0, ?) ON DUPLICATE KEY UPDATE attempts=0, last_attempt=?")->execute([$ip, time(), time()]);
        $rate = ['attempts' => 0, 'last_attempt' => time()];
    }
} catch (PDOException $e) {
    $rate = ['attempts' => 0, 'last_attempt' => time()];
}

// Generate CSRF token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    // Validasi CSRF
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $error_msg = "Request tidak valid.";
    } elseif ($rate['attempts'] >= 5) {
        $error_msg = "Terlalu banyak percobaan login. Coba lagi dalam 15 menit.";
    } else {
        $email    = trim($_POST['email']);
        $password = $_POST['password'];

        try {
            $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ? OR username = ?");
            $stmt->execute([$email, $email]);
            $user = $stmt->fetch();

            if (!$user) {
                $pdo->prepare("INSERT INTO login_attempts (ip, attempts, last_attempt) VALUES (?, 1, ?) ON DUPLICATE KEY UPDATE attempts=attempts+1, last_attempt=?")->execute([$ip, time(), time()]);
                $error_msg = "Akun dengan email/username tersebut tidak ditemukan.";
            } elseif (!password_verify($password, $user['password'])) {
                $pdo->prepare("INSERT INTO login_attempts (ip, attempts, last_attempt) VALUES (?, 1, ?) ON DUPLICATE KEY UPDATE attempts=attempts+1, last_attempt=?")->execute([$ip, time(), time()]);
                $error_msg = "Kata sandi salah. Silakan coba lagi.";
            } elseif (!$user['email_verified']) {
                $error_msg = "Email belum diverifikasi. Cek inbox Anda untuk link verifikasi.";
            } else {
                $pdo->prepare("UPDATE login_attempts SET attempts=0 WHERE ip=?")->execute([$ip]);
                $_SESSION['username'] = $user['username'];
                $_SESSION['role']     = $user['role'] ?? 'user';
                header("Location: chat.php");
                exit;
            }
        } catch (PDOException $e) {
            error_log("Login DB error: " . $e->getMessage());
            $error_msg = "Terjadi kesalahan sistem. Silakan coba lagi.";
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Login - Sapaklien</title>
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
            <p style="font-size: 13px; color: #64748b; margin: 0; font-weight: 500;">
                Asisten Sapa Klien Otomatis
            </p>
        </div>

        <?php if ($error_msg): ?>
            <div style="color: var(--danger); font-size: 13px; font-weight: 500; margin-bottom: 20px; padding: 12px; background: #fef2f2; border-radius: var(--radius-sm); border: 1px solid #fecaca; word-break: break-word;">
                <i class="fa-solid fa-triangle-exclamation"></i> <?= htmlspecialchars($error_msg); ?>
            </div>
        <?php endif; ?>

        <h2 style="font-size: 20px; font-weight: 700; margin-bottom: 5px; color: var(--text-main);">Selamat Datang Kembali</h2>
        <p style="font-size: 14px; color: var(--text-muted); margin-bottom: 25px;">Silakan masuk ke akun Anda</p>

        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']); ?>">
            <input type="email" name="email" class="auth-input" placeholder="Masukkan Email Anda" required autofocus>

            <div class="input-wrap" style="position: relative; display: flex; align-items: center; margin-bottom: 8px;">
                <input type="password" id="loginPass" name="password" class="auth-input" placeholder="Masukkan Password" style="margin-bottom:0; width:100%; padding-right: 40px;" required>
                <i class="fa-solid fa-eye-slash" onclick="togglePass('loginPass', this)" style="position: absolute; right: 15px; color: var(--text-muted); cursor: pointer;"></i>
            </div>

            <div style="text-align: right; margin-bottom: 16px;">
                <a href="forgot-password.php" style="font-size: 13px; color: var(--primary); text-decoration: none; font-weight: 500;">Lupa password?</a>
            </div>

            <button type="submit" class="auth-btn">Masuk ke Dashboard</button>
        </form>

        <p style="margin-top: 25px; font-size: 14px; color: var(--text-muted);">
            Belum punya akun? <a href="register.php" style="color: var(--primary); text-decoration: none; font-weight: 600;">Daftar sekarang</a>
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
