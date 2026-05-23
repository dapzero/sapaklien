<?php
session_start();
$logged_in = isset($_SESSION['username']);
$login_url = $logged_in ? 'chat.php' : 'login.php';
$register_url = $logged_in ? 'chat.php' : 'register.php';
?>
<!DOCTYPE html>
<html lang="id" xml:lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sapaklien - Otomatisasi WhatsApp Cerdas dengan AI untuk Bisnis</title>

    <!-- SEO Meta Tags -->
    <meta name="description" content="Sapaklien adalah platform otomatisasi WhatsApp berbasis AI (Gemini) untuk bisnis. Fitur: balasan AI otomatis, pencari leads, broadcast masal, dan manajemen kontak CRM.">
    <meta name="keywords" content="otomatisasi whatsapp, whatsapp bot, whatsapp marketing, broadcast whatsapp, leads whatsapp, AI whatsapp, sapaklien, chatbot whatsapp indonesia">
    <meta name="author" content="Adi Prayogo">
    <meta name="robots" content="index, follow">
    <meta name="theme-color" content="#1a73e8">
    <link rel="canonical" href="https://sapaklien.my.id/">

    <!-- hreflang -->
    <link rel="alternate" hreflang="id" href="https://sapaklien.my.id/">
    <link rel="alternate" hreflang="x-default" href="https://sapaklien.my.id/">

    <!-- Preload critical resources -->
    <link rel="preload" as="image" href="banner.webp" type="image/webp">
    <link rel="preload" as="style" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap">

    <!-- Open Graph -->
    <meta property="og:type" content="website">
    <meta property="og:url" content="https://sapaklien.my.id/">
    <meta property="og:title" content="Sapaklien - Otomatisasi WhatsApp Cerdas dengan AI untuk Bisnis">
    <meta property="og:description" content="Otomatisasi WhatsApp bisnis Anda dengan AI Gemini. Balas pesan otomatis, cari leads, broadcast masal, dan kelola kontak CRM dalam satu platform.">
    <meta property="og:image" content="https://sapaklien.my.id/banner.webp">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:image:alt" content="Sapaklien - Platform Otomatisasi WhatsApp dengan AI">
    <meta property="og:locale" content="id_ID">
    <meta property="og:site_name" content="Sapaklien">

    <!-- Twitter Card -->
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:site" content="@sapaklien">
    <meta name="twitter:title" content="Sapaklien - Otomatisasi WhatsApp Cerdas dengan AI untuk Bisnis">
    <meta name="twitter:description" content="Otomatisasi WhatsApp bisnis Anda dengan AI Gemini. Balas pesan otomatis, cari leads, broadcast masal, dan kelola kontak CRM dalam satu platform.">
    <meta name="twitter:image" content="https://sapaklien.my.id/banner.webp">
    <meta name="twitter:image:alt" content="Sapaklien - Platform Otomatisasi WhatsApp dengan AI">

    <!-- JSON-LD Structured Data -->
    <script type="application/ld+json">
    {
      "@context": "https://schema.org",
      "@graph": [
        {
          "@type": "WebSite",
          "@id": "https://sapaklien.my.id/#website",
          "url": "https://sapaklien.my.id/",
          "name": "Sapaklien",
          "description": "Platform otomatisasi WhatsApp berbasis AI untuk bisnis Indonesia",
          "inLanguage": "id-ID",
          "potentialAction": {
            "@type": "SearchAction",
            "target": "https://sapaklien.my.id/?s={search_term_string}",
            "query-input": "required name=search_term_string"
          }
        },
        {
          "@type": "SoftwareApplication",
          "@id": "https://sapaklien.my.id/#app",
          "name": "Sapaklien",
          "url": "https://sapaklien.my.id/",
          "description": "Sapaklien adalah asisten pintar yang mencari leads, membalas pesan dengan AI Gemini, dan mengirim broadcast masal secara otomatis langsung dari nomor WhatsApp Anda.",
          "applicationCategory": "BusinessApplication",
          "operatingSystem": "Web",
          "offers": {"@type":"Offer","name":"Gratis","price":"0","priceCurrency":"IDR","description":"Semua fitur gratis tanpa batas"},
          "aggregateRating": {
            "@type": "AggregateRating",
            "ratingValue": "4.9",
            "reviewCount": "87",
            "bestRating": "5",
            "worstRating": "1"
          },
          "featureList": [
            "Balasan AI otomatis dengan Gemini",
            "Pencari leads WhatsApp",
            "Broadcast masal aman",
            "Manajemen kontak CRM",
            "Multi API Key Failover",
            "Akses multi-perangkat"
          ],
          "author": {"@id": "https://sapaklien.my.id/#person"}
        },
        {
          "@type": "Person",
          "@id": "https://sapaklien.my.id/#person",
          "name": "Adi Prayogo",
          "url": "https://sapaklien.my.id/",
          "sameAs": [
            "https://www.instagram.com/itsme.adipra",
            "https://www.threads.net/@itsme.adipra"
          ]
        },
        {
          "@type": "BreadcrumbList",
          "itemListElement": [
            {"@type":"ListItem","position":1,"name":"Beranda","item":"https://sapaklien.my.id/"}
          ]
        },
        {
          "@type": "FAQPage",
          "mainEntity": [
            {
              "@type": "Question",
              "name": "Apa itu Sapaklien?",
              "acceptedAnswer": {"@type":"Answer","text":"Sapaklien adalah platform otomatisasi WhatsApp berbasis AI (Google Gemini) untuk bisnis. Fitur utamanya meliputi balasan AI otomatis, pencari leads, broadcast masal, dan manajemen kontak CRM."}
            },
            {
              "@type": "Question",
              "name": "Apakah Sapaklien aman digunakan?",
              "acceptedAnswer": {"@type":"Answer","text":"Ya. Sapaklien menggunakan pengaturan jeda pengiriman cerdas pada fitur broadcast untuk menjaga nomor WhatsApp Anda tetap aman dari pemblokiran."}
            },
            {
              "@type": "Question",
              "name": "Berapa harga Sapaklien?",
              "acceptedAnswer": {"@type":"Answer","text":"Sapaklien tersedia mulai dari gratis. Paket berbayar mulai Rp 99.000/bulan (Starter), Rp 249.000/bulan (Pro), hingga Rp 599.000/bulan (Business)."}
            },
            {
              "@type": "Question",
              "name": "Apakah perlu install aplikasi untuk menggunakan Sapaklien?",
              "acceptedAnswer": {"@type":"Answer","text":"Tidak perlu. Sapaklien berbasis web dan dapat diakses dari browser di PC maupun smartphone. Cukup scan QR atau gunakan pairing code untuk menghubungkan WhatsApp Anda."}
            },
            {
              "@type": "Question",
              "name": "AI apa yang digunakan Sapaklien?",
              "acceptedAnswer": {"@type":"Answer","text":"Sapaklien menggunakan Google Gemini sebagai mesin AI untuk membalas pesan secara otomatis. Anda cukup memasukkan API Key Gemini gratis dari Google AI Studio."}
            }
          ]
        }
      ]
    }
    </script>

    <link rel="icon" href="logo.png" type="image/png">
    <link rel="apple-touch-icon" href="logo.png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <style>
        :root {
            --primary: #1a73e8;
            --primary-hover: #1557b0;
            --dark: #0f172a;
            --text-main: #334155;
            --text-muted: #64748b;
            --bg-light: #f8fafc;
            --white: #ffffff;
            --border: #e2e8f0;
            --radius-md: 12px;
            --radius-lg: 16px;
        }


        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Inter', sans-serif; -webkit-font-smoothing: antialiased; }
        body { background-color: var(--white); color: var(--text-main); line-height: 1.6; overflow-x: hidden; width: 100%; }
        a { text-decoration: none; transition: 0.3s; }
        img { max-width: 100%; height: auto; }

        /* Global Section Padding */
        section { padding: 80px 5%; width: 100%; }

        /* N A V B A R */
        nav { display: flex; justify-content: space-between; align-items: center; padding: 15px 5%; background: var(--white); border-bottom: 1px solid var(--border); position: sticky; top: 0; z-index: 100; width: 100%; }
        .logo { display: flex; align-items: center; gap: 10px; font-size: 24px; font-weight: 800; color: var(--text-main); letter-spacing: -0.5px; }
        .logo img { height: 32px; width: auto; object-fit: contain; }
        .nav-links { display: flex; gap: 25px; align-items: center; }
        .nav-links a { color: var(--text-muted); font-weight: 500; font-size: 15px; }
        .nav-links a:hover { color: var(--primary); }
        .nav-buttons { display: flex; align-items: center; gap: 10px; }
        .btn-login { color: var(--text-main); font-weight: 600; font-size: 15px; }
        .btn-register { background: var(--primary); color: var(--white); padding: 10px 22px; border-radius: 8px; font-weight: 600; font-size: 15px; }
        .btn-register:hover { background: var(--primary-hover); }
        .nav-buttons .btn-login:hover { color: var(--primary); }

        /* H E R O   S E C T I O N */
        .hero { text-align: center; position: relative; padding: 100px 5%; overflow: hidden; }
        .hero::before { content: ''; position: absolute; inset: 0; background: url('banner.webp') center top/cover no-repeat; filter: blur(4px); transform: scale(1.05); z-index: 0; }
        .hero::after { content: ''; position: absolute; inset: 0; background: linear-gradient(rgba(240,247,255,0.45) 0%, rgba(255,255,255,0.7) 60%, rgba(255,255,255,1) 100%); z-index: 1; }
        .hero > * { position: relative; z-index: 2; }
        .hero h1 { font-size: 46px; font-weight: 800; color: #000; margin-bottom: 20px; letter-spacing: -1px; line-height: 1.2; max-width: 850px; margin-inline: auto; text-shadow: 0 2px 8px rgba(0,0,0,0.25); }
        .hero p { font-size: 18px; color: #111; margin-bottom: 40px; max-width: 650px; margin-inline: auto; font-weight: 500; text-shadow: 0 1px 4px rgba(0,0,0,0.2); }
        .hero .cta-group { display: flex; justify-content: center; gap: 15px; flex-wrap: wrap; }
        .btn-large { padding: 16px 32px; font-size: 16px; font-weight: 600; border-radius: var(--radius-md); display: inline-flex; align-items: center; gap: 10px; }
        .btn-primary { background: var(--primary); color: var(--white); box-shadow: 0 4px 15px rgba(26, 115, 232, 0.2); }
        .btn-primary:hover { background: var(--primary-hover); transform: translateY(-2px); }
        .btn-outline { border: 2px solid var(--primary); color: var(--primary); background: var(--white); }
        .btn-outline:hover { border-color: var(--primary); color: var(--primary); background: #f0f7ff; }

        /* F E A T U R E S */
        .features { background: var(--white); }
        .section-title { text-align: center; font-size: 34px; font-weight: 800; color: var(--dark); margin-bottom: 12px; letter-spacing: -0.5px; width: 100%; }
        .section-subtitle { text-align: center; color: var(--text-muted); margin-bottom: 60px; font-size: 16px; font-weight: 500; max-width: 600px; margin-inline: auto; width: 100%; }
        
        .grid-features { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 30px; max-width: 1200px; margin: 0 auto; width: 100%; }
        .feature-card { padding: 35px; border-radius: var(--radius-lg); background: var(--bg-light); border: 1px solid var(--border); width: 100%; }
        .feature-card:hover { transform: translateY(-5px); box-shadow: 0 15px 40px rgba(0,0,0,0.04); border-color: var(--primary); }
        .feature-icon { width: 52px; height: 52px; border-radius: 14px; background: #eff6ff; color: var(--primary); display: flex; justify-content: center; align-items: center; font-size: 26px; margin-bottom: 25px; }
        .feature-card h3 { font-size: 20px; color: var(--dark); margin-bottom: 12px; font-weight: 700; letter-spacing: -0.3px; }
        .feature-card p { color: var(--text-muted); font-size: 14px; line-height: 1.7; font-weight: 500; }

        /* H O W   I T   W O R K S */
        .steps { background: var(--dark); color: var(--white); text-align: center; }
        .steps .section-title { color: var(--white); }
        .steps .section-subtitle { color: #94a3b8; margin-bottom: 70px; }
        .steps-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 50px; max-width: 1100px; margin: 0 auto; width: 100%; }
        .step-item { position: relative; width: 100%; }
        .step-number { width: 64px; height: 64px; background: var(--primary); color: var(--white); border-radius: 50%; font-size: 26px; font-weight: 800; display: flex; justify-content: center; align-items: center; margin: 0 auto 25px; border: 4px solid rgba(255,255,255,0.1); }
        .step-item h3 { font-size: 19px; margin-bottom: 12px; font-weight: 700; }
        .step-item p { color: #94a3b8; font-size: 15px; line-height: 1.6; }

        /* A B O U T   M E   S E C T I O N */
        .about { background: var(--bg-light); }
        .about-container { max-width: 950px; margin: 0 auto; background: var(--white); padding: 50px; border-radius: var(--radius-lg); border: 1px solid var(--border); box-shadow: 0 4px 20px rgba(0,0,0,0.02); display: flex; gap: 50px; align-items: center; }
        
        .about-profile { flex-shrink: 0; text-align: center; width: 220px; }
        .about-avatar { width: 130px; height: 130px; border-radius: 50%; background: #f1f5f9; border: 3px solid var(--border); margin: 0 auto 15px; display: flex; justify-content: center; align-items: center; overflow: hidden; position: relative; }
        .about-avatar i { font-size: 45px; color: #cbd5e1; }
        .about-avatar img { width: 100%; height: 100%; object-fit: cover; position: absolute; top: 0; left: 0; }
        .about-profile h3 { font-size: 22px; color: var(--dark); font-weight: 700; margin-bottom: 15px; letter-spacing: -0.3px; }
        
        .about-socials { display: flex; justify-content: center; gap: 12px; }
        .about-socials a { width: 38px; height: 38px; border-radius: 50%; background: #eff6ff; color: var(--primary); display: flex; justify-content: center; align-items: center; font-size: 18px; }
        .about-socials a:hover { background: var(--primary); color: var(--white); transform: translateY(-2px); }
        
        .about-content { flex: 1; }
        .about-content h2 { font-size: 28px; color: var(--dark); margin-bottom: 15px; font-weight: 800; letter-spacing: -0.5px; }
        .about-content p { color: var(--text-main); font-size: 15px; line-height: 1.8; margin-bottom: 15px; text-align: justify; }

        /* F A Q */
        .faq { background: var(--white); }
        .faq-list { max-width: 800px; margin: 0 auto; display: flex; flex-direction: column; gap: 12px; }
        .faq-item { border: 1px solid var(--border); border-radius: var(--radius-md); overflow: hidden; }
        .faq-q { width: 100%; background: none; border: none; padding: 20px 24px; text-align: left; font-size: 15px; font-weight: 600; color: var(--dark); cursor: pointer; display: flex; justify-content: space-between; align-items: center; gap: 12px; }
        .faq-q:hover { background: var(--bg-light); }
        .faq-q i { flex-shrink: 0; color: var(--primary); transition: transform 0.3s; }
        .faq-item.open .faq-q i { transform: rotate(180deg); }
        .faq-a { display: none; padding: 0 24px 20px; color: var(--text-muted); font-size: 14px; line-height: 1.7; }
        .faq-item.open .faq-a { display: block; }

        /* C T A   B O T T O M */
        .cta-bottom { text-align: center; background: #eff6ff; padding-top: 100px; padding-bottom: 100px; }
        .cta-bottom h2 { font-size: 34px; font-weight: 800; color: var(--dark); margin-bottom: 20px; letter-spacing: -0.5px; }
        .cta-bottom p { color: var(--text-muted); margin-bottom: 40px; font-size: 17px; font-weight: 500; }

        /* F O O T E R */
        footer { padding: 35px 5%; background: var(--white); border-top: 1px solid var(--border); text-align: center; color: var(--text-muted); font-size: 14px; font-weight: 500; }

        /* Responsive Optimizations */
        @media (max-width: 1024px) {
            nav { padding: 12px 5%; }
            .nav-links { gap: 15px; }
            .nav-links a { font-size: 14px; }
            .hero h1 { font-size: 38px; }
            section { padding: 70px 5%; }
            .section-title { font-size: 30px; }
            .about-container { gap: 35px; padding: 40px; }
        }

        @media (max-width: 767px) {
            nav { padding: 10px 5%; }
            .logo { font-size: 21px; gap: 8px; }
            .logo img { height: 28px; }
            .nav-links { display: none; }
            .btn-register { padding: 9px 18px; font-size: 14px; }
            .btn-login { font-size: 14px; margin-right: 10px; }
            
            section { padding: 60px 6%; }
            .hero { padding: 80px 6%; }
            
            .hero h1 { font-size: 28px; letter-spacing: -0.5px; line-height: 1.3; margin-bottom: 15px; }
            .hero p { font-size: 16px; margin-bottom: 35px; }
            
            .hero .cta-group { flex-direction: column; align-items: center; gap: 12px; }
            .btn-large { width: 100%; justify-content: center; max-width: 340px; padding: 15px; font-size: 15px; }

            .section-title { font-size: 26px; }
            .section-subtitle { font-size: 15px; margin-bottom: 50px; }

            .grid-features { grid-template-columns: 1fr; gap: 20px; }
            .feature-card { padding: 25px; }
            
            .steps-grid { grid-template-columns: 1fr; gap: 35px; }
            .step-number { width: 58px; height: 58px; font-size: 24px; margin-bottom: 15px; }

            /* Mobile Stacked About Container */
            .about-container { flex-direction: column; padding: 35px 25px; gap: 30px; text-align: center; }
            .about-profile { width: 100%; }
            .about-content h2 { text-align: center; }
            .about-content p { text-align: center; text-align-last: center; }
            
            .cta-bottom h2 { font-size: 26px; }
            .cta-bottom p { font-size: 15px; }
        }

        @media (max-width: 480px) {
            .logo { font-size: 19px; }
            .btn-login { font-size: 13px; margin-right: 6px; }
            .btn-register { padding: 8px 14px; font-size: 13px; }
            .hero h1 { font-size: 26px; }
            .btn-large { font-size: 14px; }
            .feature-card h3 { font-size: 18px; }
        }
    </style>
</head>
<body>

    <nav>
        <div class="logo">
            <img src="logo.png?v=2" alt="Logo Sapaklien - Platform Otomatisasi WhatsApp" loading="lazy" onerror="this.outerHTML='<i class=\'fa-brands fa-whatsapp\' style=\'color: var(--primary);\'></i>'">
            <div><span style="color: var(--primary);">Sapa</span>klien</div>
        </div>
        <div class="nav-links">
            <a href="#fitur">Fitur</a>
            <a href="#cara-kerja">Cara Kerja</a>
            <a href="#tentang-saya">Tentang Saya</a>
            <a href="#faq">FAQ</a>
        </div>
        <div class="nav-buttons">
            <a href="<?= $login_url ?>" class="btn-login">Log in</a>
            <a href="<?= $register_url ?>" class="btn-register">Sign up</a>
        </div>
    </nav>

    <header class="hero">
        <h1>Otomatisasi WhatsApp Cerdas untuk Bisnis Anda</h1>
        <p>Sapaklien adalah asisten pintar yang mencari leads, membalas pesan dengan AI, dan mengirim broadcast masal secara otomatis langsung dari nomor WhatsApp Anda.</p>
        <div class="cta-group">
            <a href="<?= $register_url ?>" class="btn-large btn-primary"><i class="fa-solid fa-rocket"></i> Buat Akun Sekarang</a>
            <a href="#fitur" class="btn-large btn-outline">Pelajari Fitur</a>
        </div>
    </header>

    <section id="fitur" class="features">
        <h2 class="section-title">Semua yang Anda Butuhkan</h2>
        <p class="section-subtitle">Sistem all-in-one untuk mempermudah marketing & customer service.</p>
        
        <div class="grid-features">
            <div class="feature-card">
                <div class="feature-icon"><i class="fa-solid fa-robot"></i></div>
                <h3>Balasan AI Cerdas (Gemini)</h3>
                <p>Tidak perlu repot membalas satu per satu. Bot AI kami akan membaca konteks, mengingat histori chat, dan membalas prospek layaknya CS manusia berdasarkan instruksi Anda.</p>
            </div>
            
            <div class="feature-card">
                <div class="feature-icon"><i class="fa-solid fa-shuffle"></i></div>
                <h3>Pencari Leads PRO</h3>
                <p>Cukup masukkan awalan nomor, sistem akan mencari target WhatsApp yang aktif. Tersedia "Mode Brutal" untuk promo langsung, atau "Mode Ramah" untuk pendekatan organik.</p>
            </div>

            <div class="feature-card">
                <div class="feature-icon"><i class="fa-solid fa-bullhorn"></i></div>
                <h3>Broadcast Masal Aman</h3>
                <p>Kirim pesan promosi teks beserta gambar ke ribuan database kontak Anda dengan pengaturan jeda pengiriman yang cerdas agar nomor tetap aman dari pemblokiran.</p>
            </div>

            <div class="feature-card">
                <div class="feature-icon"><i class="fa-solid fa-address-book"></i></div>
                <h3>Manajemen Kontak & CRM</h3>
                <p>Simpan setiap prospek baru dengan rapi. Import ribuan kontak dari file CSV sekaligus atau export data pelanggan Anda dengan satu klik untuk keperluan retargeting.</p>
            </div>
            
            <div class="feature-card">
                <div class="feature-icon"><i class="fa-solid fa-key"></i></div>
                <h3>Multi API Key Failover</h3>
                <p>Dilengkapi teknologi pemindah otomatis (Failover). Jika API Key AI Anda mencapai limit, sistem akan langsung menggunakan API Key cadangan tanpa ada chat yang terputus.</p>
            </div>

            <div class="feature-card">
                <div class="feature-icon"><i class="fa-solid fa-laptop"></i></div>
                <h3>Akses Multi-Perangkat</h3>
                <p>Pantau dan balas pesan kapan saja melalui dashboard web Sapaklien yang responsif, baik dari PC maupun Smartphone Anda secara real-time.</p>
            </div>

            <div class="feature-card">
                <div class="feature-icon"><i class="fa-solid fa-mobile-screen-button"></i></div>
                <h3>Responsif di Semua Perangkat</h3>
                <p>Seluruh elemen tata letak halaman telah dioptimalkan secara presisi untuk kenyamanan akses penuh di berbagai macam resolusi layar monitor PC desktop, tablet, hingga smartphone portrait.</p>
            </div>
        </div>
    </section>

    <section id="cara-kerja" class="steps">
        <h2 class="section-title">Cara Kerja Sapaklien</h2>
        <p class="section-subtitle">Tiga langkah mudah untuk otomatisasi penuh.</p>
        
        <div class="steps-grid">
            <div class="step-item">
                <div class="step-number">1</div>
                <h3>Tautkan WhatsApp</h3>
                <p>Scan kode QR atau gunakan kode tautan (Pairing Code) tanpa perlu aplikasi tambahan.</p>
            </div>
            <div class="step-item">
                <div class="step-number">2</div>
                <h3>Atur AI & Instruksi</h3>
                <p>Masukkan API Key Gemini Anda dan beri tahu AI bagaimana cara menjual produk Anda.</p>
            </div>
            <div class="step-item">
                <div class="step-number">3</div>
                <h3>Jalankan Otomatisasi</h3>
                <p>Tinggal tidur! Sapaklien akan mencari leads, mengirim broadcast, dan membalas chat 24/7.</p>
            </div>
        </div>
    </section>

    <section id="tentang-saya" class="about">
        <div class="about-container">
            
            <div class="about-profile">
<div class="about-avatar">
                    <picture>
                        <source srcset="foto-adi.webp" type="image/webp">
                        <img src="foto-adi.png" alt="Foto Adi Prayogo - Pendiri Sapaklien" loading="lazy">
                    </picture>
                </div>
                <h3>Adi Prayogo</h3>
                <div class="about-socials">
                    <a href="https://www.instagram.com/itsme.adipra?igsh=a3lpbzhlam1mcWEw" target="_blank" title="Instagram"><i class="fa-brands fa-instagram"></i></a>
                    <a href="https://wa.me/6282219303924" target="_blank" title="WhatsApp"><i class="fa-brands fa-whatsapp"></i></a>
                    <a href="https://www.threads.net/@itsme.adipra" target="_blank" title="Threads"><i class="fa-brands fa-threads"></i></a>
                </div>
            </div>
            
<div class="about-content">
                <h2>Tentang Saya</h2>
                <p>Hai, saya Adi Prayogo, saya membangun Sapaklien ini karena komitmen mendalam untuk menghadirkan solusi teknologi pemasaran dan otomatisasi yang praktis bagi para pelaku usaha, desainer, freelancer, maupun instansi profesional dalam menjangkau klien secara efisien.</p>
                <p>Fokus utama platform ini adalah menjembatani interaksi bisnis yang cerdas, efisien, dan responsif tanpa hambatan teknis yang rumit. Dengan integrasi kecerdasan buatan, sistem manajemen basis data kontak, serta penataan sistem failover yang andal, Sapaklien dirancang khusus untuk memastikan bahwa setiap peluang konversi prospek bisnis Anda dapat terkelola secara otomatis dan optimal sepanjang waktu.</p>
            </div>
            
        </div>
    </section>

    <section id="faq" class="faq">
        <h2 class="section-title">Pertanyaan yang Sering Diajukan</h2>
        <p class="section-subtitle">Temukan jawaban atas pertanyaan umum tentang Sapaklien.</p>
        <div class="faq-list">
            <div class="faq-item">
                <button class="faq-q" aria-expanded="false">Apa itu Sapaklien? <i class="fa-solid fa-chevron-down"></i></button>
                <div class="faq-a">Sapaklien adalah platform otomatisasi WhatsApp berbasis AI (Google Gemini) untuk bisnis. Fitur utamanya meliputi balasan AI otomatis, pencari leads, broadcast masal, dan manajemen kontak CRM.</div>
            </div>
            <div class="faq-item">
                <button class="faq-q" aria-expanded="false">Apakah Sapaklien aman digunakan? <i class="fa-solid fa-chevron-down"></i></button>
                <div class="faq-a">Ya. Sapaklien menggunakan pengaturan jeda pengiriman cerdas pada fitur broadcast untuk menjaga nomor WhatsApp Anda tetap aman dari pemblokiran.</div>
            </div>
            <div class="faq-item">
                <button class="faq-q" aria-expanded="false">Berapa harga Sapaklien? <i class="fa-solid fa-chevron-down"></i></button>
                <div class="faq-a">Sapaklien sepenuhnya <strong>gratis</strong>! Semua fitur — AI reply, broadcast, leads finder, CRM kontak, dan lainnya — dapat digunakan tanpa biaya apapun.</div>
            </div>
            <div class="faq-item">
                <button class="faq-q" aria-expanded="false">Apakah perlu install aplikasi? <i class="fa-solid fa-chevron-down"></i></button>
                <div class="faq-a">Tidak perlu. Sapaklien berbasis web dan dapat diakses dari browser di PC maupun smartphone. Cukup scan QR atau gunakan pairing code untuk menghubungkan WhatsApp Anda.</div>
            </div>
            <div class="faq-item">
                <button class="faq-q" aria-expanded="false">AI apa yang digunakan Sapaklien? <i class="fa-solid fa-chevron-down"></i></button>
                <div class="faq-a">Sapaklien menggunakan Google Gemini sebagai mesin AI. Anda cukup memasukkan API Key Gemini gratis dari Google AI Studio — tidak ada biaya tambahan dari kami.</div>
            </div>
        </div>
    </section>

    <section class="cta-bottom">
        <h2>Siap Meningkatkan Konversi Leads Anda?</h2>
        <p>Bergabunglah dan ubah cara Anda berinteraksi dengan pelanggan.</p>
        <a href="<?= $register_url ?>" class="btn-large btn-primary">Daftar Sapaklien Sekarang <i class="fa-solid fa-arrow-right"></i></a>
    </section>

    <footer>
        <p>&copy; <?= date('Y'); ?> Sapaklien - Asisten Sapa Klien Otomatis. All rights reserved.</p>
    </footer>

    <script>
    document.querySelectorAll('.faq-q').forEach(btn => {
        btn.addEventListener('click', () => {
            const item = btn.closest('.faq-item');
            const isOpen = item.classList.contains('open');
            document.querySelectorAll('.faq-item.open').forEach(el => {
                el.classList.remove('open');
                el.querySelector('.faq-q').setAttribute('aria-expanded', 'false');
            });
            if (!isOpen) {
                item.classList.add('open');
                btn.setAttribute('aria-expanded', 'true');
            }
        });
    });
    </script>
</body>
</html>
