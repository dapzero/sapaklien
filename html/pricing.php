<?php
session_start();
require 'db.php';

$logged_in = isset($_SESSION['username']);
$current_plan = 'free';
$plan_expires = null;

if ($logged_in) {
    $stmt = $pdo->prepare("SELECT plan, plan_expires_at FROM users WHERE username = ?");
    $stmt->execute([$_SESSION['username']]);
    $row = $stmt->fetch();
    $current_plan = $row['plan'] ?? 'free';
    $plan_expires = $row['plan_expires_at'];
    // Jika plan expired, reset ke free
    if ($plan_expires && strtotime($plan_expires) < time()) {
        $current_plan = 'free';
        $pdo->prepare("UPDATE users SET plan='free', broadcast_quota=50 WHERE username=?")->execute([$_SESSION['username']]);
    }
}

$plans = [
    'free'     => ['label'=>'Gratis',   'price'=>0,       'price_str'=>'Rp 0',        'color'=>'#64748b', 'quota'=>50,   'wa_numbers'=>1, 'ai_replies'=>'100/hari', 'leads'=>false, 'priority_support'=>false],
    'starter'  => ['label'=>'Starter',  'price'=>99000,   'price_str'=>'Rp 99.000',   'color'=>'#1877f2', 'quota'=>500,  'wa_numbers'=>1, 'ai_replies'=>'Unlimited', 'leads'=>false, 'priority_support'=>false],
    'pro'      => ['label'=>'Pro',       'price'=>249000,  'price_str'=>'Rp 249.000',  'color'=>'#7c3aed', 'quota'=>2000, 'wa_numbers'=>3, 'ai_replies'=>'Unlimited', 'leads'=>true,  'priority_support'=>false],
    'business' => ['label'=>'Business', 'price'=>599000,  'price_str'=>'Rp 599.000',  'color'=>'#059669', 'quota'=>-1,   'wa_numbers'=>10,'ai_replies'=>'Unlimited', 'leads'=>true,  'priority_support'=>true],
];

// Handle upgrade request — buat transaksi Tripay
if (isset($_GET['upgrade']) && $logged_in) {
    $plan_key = $_GET['upgrade'];
    if (isset($plans[$plan_key]) && $plan_key !== 'free') {
        header("Location: payment.php?plan=" . urlencode($plan_key));
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Harga & Paket - Sapaklien | Mulai Gratis, Upgrade Kapan Saja</title>
<meta name="description" content="Pilih paket Sapaklien sesuai kebutuhan bisnis Anda. Mulai gratis hingga Business Rp 599.000/bulan. Broadcast masal, AI reply unlimited, leads finder, dan lebih banyak lagi.">
<meta name="robots" content="index, follow">
<meta name="theme-color" content="#1a73e8">
<link rel="canonical" href="https://sapaklien.my.id/pricing.php">
<meta property="og:type" content="website">
<meta property="og:url" content="https://sapaklien.my.id/pricing.php">
<meta property="og:title" content="Harga & Paket Sapaklien - Mulai Gratis">
<meta property="og:description" content="Pilih paket otomatisasi WhatsApp AI terbaik untuk bisnis Anda. Gratis, Starter Rp 99rb, Pro Rp 249rb, Business Rp 599rb/bulan.">
<meta property="og:image" content="https://sapaklien.my.id/banner.webp">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<meta property="og:site_name" content="Sapaklien">
<meta property="og:locale" content="id_ID">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="Harga & Paket Sapaklien - Mulai Gratis">
<meta name="twitter:description" content="Pilih paket otomatisasi WhatsApp AI terbaik untuk bisnis Anda.">
<meta name="twitter:image" content="https://sapaklien.my.id/banner.webp">
<script type="application/ld+json">
{
  "@context": "https://schema.org",
  "@graph": [
    {
      "@type": "BreadcrumbList",
      "itemListElement": [
        {"@type":"ListItem","position":1,"name":"Beranda","item":"https://sapaklien.my.id/"},
        {"@type":"ListItem","position":2,"name":"Harga","item":"https://sapaklien.my.id/pricing.php"}
      ]
    },
    {
      "@type": "SoftwareApplication",
      "name": "Sapaklien",
      "url": "https://sapaklien.my.id/",
      "applicationCategory": "BusinessApplication",
      "operatingSystem": "Web",
      "offers": [
        {
          "@type": "Offer",
          "name": "Gratis",
          "price": "0",
          "priceCurrency": "IDR",
          "description": "50 broadcast/bulan, 1 nomor WA, 100 AI reply/hari",
          "url": "https://sapaklien.my.id/register.php"
        },
        {
          "@type": "Offer",
          "name": "Starter",
          "price": "99000",
          "priceCurrency": "IDR",
          "description": "500 broadcast/bulan, 1 nomor WA, AI reply unlimited",
          "url": "https://sapaklien.my.id/pricing.php?upgrade=starter"
        },
        {
          "@type": "Offer",
          "name": "Pro",
          "price": "249000",
          "priceCurrency": "IDR",
          "description": "2000 broadcast/bulan, 3 nomor WA, leads finder, AI unlimited",
          "url": "https://sapaklien.my.id/pricing.php?upgrade=pro"
        },
        {
          "@type": "Offer",
          "name": "Business",
          "price": "599000",
          "priceCurrency": "IDR",
          "description": "Broadcast unlimited, 10 nomor WA, semua fitur + priority support",
          "url": "https://sapaklien.my.id/pricing.php?upgrade=business"
        }
      ]
    }
  ]
}
</script>
<link rel="stylesheet" href="style.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
body { background: var(--bg-main); display: block; min-height: 100vh; }
.pricing-wrap { max-width: 1100px; margin: 0 auto; padding: 60px 20px; }
.pricing-header { text-align: center; margin-bottom: 50px; }
.pricing-header h1 { font-size: 36px; font-weight: 700; margin-bottom: 12px; }
.pricing-header p { color: var(--text-muted); font-size: 16px; }
.pricing-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 24px; overflow: visible; align-items: start; }
.plan-card { background: var(--surface); border-radius: var(--radius-lg); padding: 32px 28px; box-shadow: var(--shadow); border: 2px solid transparent; position: relative; transition: transform 0.2s, box-shadow 0.2s; }
.plan-card:hover { transform: translateY(-4px); box-shadow: 0 12px 40px rgba(0,0,0,0.1); }
.plan-card.popular { border-color: #7c3aed; background: linear-gradient(135deg, #faf5ff 0%, #f5f3ff 100%); transform: scale(1.04); box-shadow: 0 16px 48px rgba(124,58,237,0.18); z-index: 1; }
.plan-card.popular:hover { transform: scale(1.04) translateY(-4px); }
.plan-card.active-plan { border-color: var(--success); }
.plan-name { font-size: 18px; font-weight: 700; margin-bottom: 8px; }
.plan-price { font-size: 32px; font-weight: 700; margin-bottom: 4px; }
.plan-price span { font-size: 14px; font-weight: 400; color: var(--text-muted); }
.plan-period { font-size: 13px; color: var(--text-muted); margin-bottom: 24px; }
.plan-features { list-style: none; margin-bottom: 28px; display: flex; flex-direction: column; gap: 10px; }
.plan-features li { font-size: 14px; display: flex; align-items: center; gap: 8px; }
.plan-features li i { width: 16px; }
.feat-yes { color: var(--success); }
.feat-no  { color: #cbd5e1; }
.plan-btn { width: 100%; padding: 13px; border: none; border-radius: var(--radius-md); font-weight: 600; font-size: 14px; cursor: pointer; transition: 0.2s; text-decoration: none; display: block; text-align: center; }
.plan-btn:hover { opacity: 0.88; transform: translateY(-1px); }
.plan-btn-current { background: #e8f5e9; color: #16a34a; border: 2px solid #16a34a; cursor: default; }
.plan-btn-current:hover { transform: none; opacity: 1; }
.plan-btn-disabled { background: #f1f5f9; color: #94a3b8; border: 2px solid #e2e8f0; cursor: default; pointer-events: none; }
.popular-badge, .active-badge { position: absolute; top: -12px; left: 50%; transform: translateX(-50%); color: white; font-size: 12px; font-weight: 700; padding: 4px 14px; border-radius: 20px; white-space: nowrap; }
.nav-top { display: flex; align-items: center; justify-content: space-between; padding: 15px 5%; background: var(--surface); border-bottom: 1px solid var(--border); position: sticky; top: 0; z-index: 100; gap: 20px; }
.nav-top-logo { display: flex; align-items: center; gap: 10px; text-decoration: none; font-size: 22px; font-weight: 800; color: var(--text-main); letter-spacing: -0.5px; flex-shrink: 0; }
.nav-top-logo img { height: 30px; width: auto; object-fit: contain; }
.nav-top-links { display: flex; gap: 20px; align-items: center; }
.nav-top-links a { text-decoration: none; color: var(--text-muted); font-size: 14px; font-weight: 500; transition: color 0.2s; }
.nav-top-links a:hover { color: var(--primary); }
.nav-top-buttons { display: flex; align-items: center; gap: 10px; flex-shrink: 0; }
.nav-top-buttons a { text-decoration: none; font-size: 14px; font-weight: 600; }
.nav-btn-login { color: var(--text-main); }
.nav-btn-login:hover { color: var(--primary); }
.nav-btn-register { background: var(--primary); color: white !important; padding: 9px 18px; border-radius: var(--radius-md); }
.nav-btn-register:hover { opacity: 0.88; }
.nav-btn-dashboard { color: var(--primary); }
.nav-btn-logout { color: var(--text-muted); }
.expires-note { text-align: center; margin-top: 16px; font-size: 13px; color: var(--text-muted); }

@media(max-width: 640px) {
    .nav-top { padding: 12px 5%; gap: 12px; }
    .nav-top-logo { font-size: 18px; }
    .nav-top-logo img { height: 26px; }
    .nav-top-links { gap: 12px; }
    .nav-top-links a { font-size: 13px; }
    .nav-btn-register { padding: 8px 14px; font-size: 13px; }
    .nav-btn-login { font-size: 13px; }
}

@media(max-width: 420px) {
    .nav-top-links { display: none; }
    .nav-top { justify-content: space-between; }
}

/* Tablet: 2 kolom */
@media(max-width: 900px) {
    .pricing-grid { grid-template-columns: repeat(2, 1fr); gap: 16px; align-items: start; }
    .plan-card.popular { transform: none; box-shadow: 0 12px 40px rgba(124,58,237,0.18); }
    .plan-card.popular:hover { transform: translateY(-4px); }
    .pricing-wrap { padding: 40px 16px; }
    .pricing-header h1 { font-size: 28px; }
}

/* Mobile: 1 kolom */
@media(max-width: 560px) {
    .pricing-grid { grid-template-columns: 1fr; gap: 28px; }
    .plan-card.popular { transform: none; }
    .plan-card.popular:hover { transform: translateY(-4px); }
    .pricing-wrap { padding: 24px 12px; }
    .pricing-header { margin-bottom: 28px; }
    .pricing-header h1 { font-size: 22px; }
    .pricing-header p { font-size: 14px; }
    .plan-card { padding: 24px 20px; margin-top: 12px; }
    .plan-card.popular, .plan-card.active-plan { margin-top: 16px; }
    .plan-price { font-size: 26px; }
    .nav-top { padding: 12px 16px; }
    .plan-card:hover { transform: none; }
    .plan-btn { display: block; padding: 13px; font-size: 15px; }
}
</style>
</head>
<body>
<nav class="nav-top">
    <a href="index.php" class="nav-top-logo">
        <img src="logo.png?v=2" alt="Logo Sapaklien" loading="lazy">
        <span><span style="color:#1a73e8;">Sapa</span>klien</span>
    </a>
    <div class="nav-top-links">
        <a href="index.php#fitur">Fitur</a>
        <a href="index.php#cara-kerja">Cara Kerja</a>
        <a href="index.php#tentang-saya">Tentang Saya</a>
        <a href="pricing.php" style="color:var(--primary); font-weight:700;">Harga</a>
    </div>
    <div class="nav-top-buttons">
        <?php if ($logged_in): ?>
            <a href="chat.php" class="nav-btn-dashboard">Dashboard</a>
            <a href="logout.php" class="nav-btn-logout">Keluar</a>
        <?php else: ?>
            <a href="login.php" class="nav-btn-login">Log in</a>
            <a href="register.php" class="nav-btn-register">Sign up</a>
        <?php endif; ?>
    </div>
</nav>

<div class="pricing-wrap">
    <div class="pricing-header">
        <h1>Pilih Paket yang Tepat</h1>
        <p>Mulai gratis, upgrade kapan saja sesuai kebutuhan bisnis Anda</p>
    </div>

    <?php if ($logged_in && $current_plan !== 'free' && $plan_expires): ?>
    <p class="expires-note">
        <i class="fa-solid fa-clock"></i>
        Paket <strong><?= ucfirst($current_plan) ?></strong> Anda aktif hingga <strong><?= date('d M Y', strtotime($plan_expires)) ?></strong>
    </p>
    <?php endif; ?>

    <div class="pricing-grid" style="margin-top:32px;">
    <?php foreach ($plans as $key => $p):
        $is_active = ($current_plan === $key);
        $is_popular = ($key === 'pro');
        $quota_str = $p['quota'] === -1 ? 'Unlimited' : number_format($p['quota'], 0, ',', '.');
    ?>
    <div class="plan-card <?= $is_popular ? 'popular' : '' ?> <?= $is_active ? 'active-plan' : '' ?>">
        <?php if ($is_active): ?>
            <div class="active-badge" style="background:var(--success);"><i class="fa-solid fa-check"></i> Paket Aktif</div>
        <?php elseif ($is_popular): ?>
            <div class="popular-badge" style="background:#7c3aed;"><i class="fa-solid fa-star"></i> Paling Populer</div>
        <?php endif; ?>

        <div class="plan-name" style="color:<?= $p['color'] ?>"><?= $p['label'] ?></div>
        <div class="plan-price" style="color:<?= $p['color'] ?>"><?= $p['price_str'] ?> <span>/bulan</span></div>
        <div class="plan-period"><?= $key === 'free' ? 'Selamanya gratis' : 'Bayar bulanan' ?></div>

        <ul class="plan-features">
            <li><i class="fa-solid fa-bullhorn feat-yes"></i> Broadcast <strong><?= $quota_str ?></strong> kontak/bulan</li>
            <li><i class="fa-solid fa-mobile-screen feat-yes"></i> <strong><?= $p['wa_numbers'] ?></strong> nomor WhatsApp</li>
            <li><i class="fa-solid fa-robot feat-yes"></i> Balasan AI <strong><?= $p['ai_replies'] ?></strong></li>
            <li>
                <i class="fa-solid fa-magnifying-glass <?= $p['leads'] ? 'feat-yes' : 'feat-no' ?>"></i>
                <span style="<?= $p['leads'] ? '' : 'color:#94a3b8' ?>">Pencari Leads</span>
            </li>
            <li>
                <i class="fa-solid fa-headset <?= $p['priority_support'] ? 'feat-yes' : 'feat-no' ?>"></i>
                <span style="<?= $p['priority_support'] ? '' : 'color:#94a3b8' ?>">Priority Support</span>
            </li>
        </ul>

        <?php if ($is_active): ?>
            <span class="plan-btn plan-btn-current"><i class="fa-solid fa-check"></i> Paket Saat Ini</span>
        <?php elseif ($key === 'free'): ?>
            <?php if ($logged_in): ?>
                <span class="plan-btn plan-btn-disabled">Sudah Terdaftar</span>
            <?php else: ?>
                <a href="register.php" class="plan-btn" style="background:#1e293b;color:white;">Mulai Gratis</a>
            <?php endif; ?>
        <?php else: ?>
            <?php if ($logged_in): ?>
                <a href="pricing.php?upgrade=<?= $key ?>" class="plan-btn" style="background:<?= $p['color'] ?>;color:white;">
                    Upgrade ke <?= $p['label'] ?>
                </a>
            <?php else: ?>
                <a href="register.php" class="plan-btn" style="background:<?= $p['color'] ?>;color:white;">
                    Mulai <?= $p['label'] ?>
                </a>
            <?php endif; ?>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>
    </div>

    <p style="text-align:center;margin-top:40px;color:var(--text-muted);font-size:13px;">
        <i class="fa-solid fa-shield-halved"></i> Pembayaran aman via Tripay (QRIS, Transfer Bank, E-Wallet).
        Butuh bantuan? <a href="https://wa.me/6282219303924" target="_blank" style="color:var(--primary);">Hubungi kami</a>
    </p>
</div>

</body>
</html>
