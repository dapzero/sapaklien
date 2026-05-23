<?php
session_start();
require 'db.php';

if (!isset($_SESSION['username'])) { header("Location: login.php"); exit; }

$merchantRef = $_GET['ref'] ?? '';
$username    = $_SESSION['username'];

$row = $pdo->prepare("SELECT plan, status, amount, created_at FROM payments WHERE merchant_ref=? AND username=?");
$row->execute([$merchantRef, $username]);
$payment = $row->fetch();

if (!$payment) { header("Location: pricing.php"); exit; }

$isPaid = ($payment['status'] === 'PAID');
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Status Pembayaran - Sapaklien</title>
<link rel="stylesheet" href="style.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
body { background:var(--bg-main); display:flex; align-items:center; justify-content:center; min-height:100vh; }
.status-card { background:var(--surface); border-radius:var(--radius-lg); padding:48px 40px; text-align:center; max-width:420px; width:100%; box-shadow:var(--shadow); }
.status-icon { font-size:56px; margin-bottom:20px; }
.status-title { font-size:22px; font-weight:700; margin-bottom:8px; }
.status-sub { color:var(--text-muted); font-size:14px; margin-bottom:28px; }
.btn-back { display:inline-block; background:var(--primary); color:white; padding:12px 28px; border-radius:var(--radius-md); text-decoration:none; font-weight:600; font-size:14px; }
</style>
</head>
<body>
<div class="status-card">
    <?php if ($isPaid): ?>
        <div class="status-icon">🎉</div>
        <div class="status-title" style="color:#10b981;">Pembayaran Berhasil!</div>
        <div class="status-sub">
            Paket <strong><?= ucfirst($payment['plan']) ?></strong> Anda sudah aktif selama 30 hari.<br>
            Selamat menikmati fitur premium Sapaklien!
        </div>
    <?php else: ?>
        <div class="status-icon">⏳</div>
        <div class="status-title" style="color:#f59e0b;">Menunggu Pembayaran</div>
        <div class="status-sub">
            Paket <strong><?= ucfirst($payment['plan']) ?></strong> akan aktif otomatis setelah pembayaran dikonfirmasi.<br>
            Halaman ini akan diperbarui otomatis.
        </div>
        <script>
            // Cek status setiap 5 detik
            setInterval(async () => {
                const res = await fetch('controller.php?ajax=check_payment&ref=<?= htmlspecialchars($merchantRef) ?>');
                const d = await res.json();
                if (d.paid) location.reload();
            }, 5000);
        </script>
    <?php endif; ?>
    <a href="chat.php" class="btn-back"><i class="fa-solid fa-arrow-left"></i> Ke Dashboard</a>
</div>
</body>
</html>
