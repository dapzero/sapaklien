<?php
session_start();
require 'db.php';

if (isset($_GET['action']) && $_GET['action'] == 'logout') {
    session_destroy(); 
    header("Location: index.php"); 
    exit;
}

if (!isset($_SESSION['username'])) { header("Location: index.php"); exit; }

$current_user = $_SESSION['username'];
$active_jid = isset($_GET['jid']) ? $_GET['jid'] : null;

$is_wa_linked = isset($_SESSION['wa_linked']) ? true : false;

// Cek status koneksi Telegram user account
$tg_row = $pdo->prepare("SELECT is_connected FROM tg_user_sessions WHERE username=? AND is_connected=1 LIMIT 1");
$tg_row->execute([$current_user]);
$is_tg_linked = (bool)$tg_row->fetch();

require_once 'plan_check.php';

$stmt_user = $pdo->prepare("SELECT email, role FROM users WHERE username = ?");
$stmt_user->execute([$current_user]);
$user_row = $stmt_user->fetch();
$current_email = $user_row['email'] ?? '';
$current_role  = $user_row['role']  ?? 'user';
$is_admin = ($current_role === 'admin');

// Handle POST au_action (admin anggota) — harus di atas sebelum output HTML
if ($is_admin && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['au_action'])) {
    $au_act = $_POST['au_action'];
    if ($au_act === 'edit') {
        $au_id   = (int)$_POST['au_id'];
        $au_user = trim($_POST['au_username']);
        $au_mail = trim($_POST['au_email']);
        $au_role = in_array($_POST['au_role'], ['admin','user']) ? $_POST['au_role'] : 'user';
        $au_pass = trim($_POST['au_new_password']);
        if ($au_pass !== '') {
            $pdo->prepare("UPDATE users SET username=?, email=?, role=?, password=? WHERE id=?")
                ->execute([$au_user, $au_mail, $au_role, password_hash($au_pass, PASSWORD_DEFAULT), $au_id]);
        } else {
            $pdo->prepare("UPDATE users SET username=?, email=?, role=? WHERE id=?")
                ->execute([$au_user, $au_mail, $au_role, $au_id]);
        }
        $_SESSION['flash_msg'] = "Anggota berhasil diperbarui.";
        $_SESSION['flash_type'] = 'success';
        header("Location: chat.php"); exit;
    } elseif ($au_act === 'delete') {
        $pdo->prepare("DELETE FROM users WHERE id=?")->execute([(int)$_POST['au_id']]);
        $_SESSION['flash_msg'] = "Anggota berhasil dihapus.";
        $_SESSION['flash_type'] = 'success';
        header("Location: chat.php"); exit;
    } elseif ($au_act === 'upload_apikey_pool') {
        // Upload file berisi daftar apikey (satu per baris)
        if (isset($_FILES['apikey_file']) && $_FILES['apikey_file']['error'] === UPLOAD_ERR_OK) {
            $lines = file($_FILES['apikey_file']['tmp_name'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            $count = 0;
            foreach ($lines as $line) {
                $key = trim($line);
                if ($key === '') continue;
                // Timpa jika sudah ada (reset assigned_to agar bebas kembali), insert jika belum ada
                $chk = $pdo->prepare("SELECT id FROM apikey_pool WHERE api_key=?");
                $chk->execute([$key]);
                if ($chk->rowCount() > 0) {
                    $pdo->prepare("UPDATE apikey_pool SET assigned_to=NULL WHERE api_key=?")->execute([$key]);
                } else {
                    $pdo->prepare("INSERT INTO apikey_pool (api_key) VALUES (?)")->execute([$key]);
                }
                $count++;
            }
            $_SESSION['flash_msg'] = "$count API Key berhasil diproses ke pool.";
            $_SESSION['flash_type'] = 'success';
        } else {
            $_SESSION['flash_msg'] = "Gagal upload file.";
            $_SESSION['flash_type'] = 'error';
        }
        header("Location: chat.php#page_anggota"); exit;

    } elseif ($au_act === 'set_quota') {
        $au_id    = (int)$_POST['au_id'];
        $au_quota = max(0, (int)$_POST['au_quota']);
        $pdo->prepare("UPDATE users SET apikey_quota=? WHERE id=?")->execute([$au_quota, $au_id]);

        $u = $pdo->prepare("SELECT username FROM users WHERE id=?");
        $u->execute([$au_id]);
        $u = $u->fetch();
        if ($u) {
            if ($au_quota === 0) {
                // Lepas semua key
                $pdo->prepare("UPDATE apikey_pool SET assigned_to=NULL WHERE assigned_to=?")->execute([$u['username']]);
                $pdo->prepare("UPDATE wa_bot_settings SET api_keys='' WHERE username=?")->execute([$u['username']]);
            } else {
                $stmt_owned = $pdo->prepare("SELECT COUNT(*) FROM apikey_pool WHERE assigned_to=?");
                $stmt_owned->execute([$u['username']]);
                $owned_count = (int)$stmt_owned->fetchColumn();
                // Kurangi jika kuota turun
                if ($owned_count > $au_quota) {
                    $excess = $pdo->prepare("SELECT id FROM apikey_pool WHERE assigned_to=? LIMIT ?");
                    $excess->bindValue(1, $u['username']);
                    $excess->bindValue(2, $owned_count - $au_quota, PDO::PARAM_INT);
                    $excess->execute();
                    foreach ($excess->fetchAll() as $k) {
                        $pdo->prepare("UPDATE apikey_pool SET assigned_to=NULL WHERE id=?")->execute([$k['id']]);
                    }
                }
                // Tambah jika kuota naik
                $need = $au_quota - min($owned_count, $au_quota);
                if ($need > 0) {
                    $free = $pdo->prepare("SELECT id FROM apikey_pool WHERE assigned_to IS NULL LIMIT ?");
                    $free->bindValue(1, $need, PDO::PARAM_INT);
                    $free->execute();
                    foreach ($free->fetchAll() as $k) {
                        $pdo->prepare("UPDATE apikey_pool SET assigned_to=? WHERE id=?")->execute([$u['username'], $k['id']]);
                    }
                }
                // Sync api_keys
                $all_keys = $pdo->prepare("SELECT api_key FROM apikey_pool WHERE assigned_to=?");
                $all_keys->execute([$u['username']]);
                $keys_str = implode(',', array_column($all_keys->fetchAll(), 'api_key'));
                $chk = $pdo->prepare("SELECT username FROM wa_bot_settings WHERE username=?");
                $chk->execute([$u['username']]);
                if ($chk->rowCount() > 0) {
                    $pdo->prepare("UPDATE wa_bot_settings SET api_keys=? WHERE username=?")->execute([$keys_str, $u['username']]);
                }
            }
        }
        echo json_encode(['success' => true]); exit;

    } elseif ($au_act === 'distribute_apikeys') {
        // Distribusi apikey ke semua user WA terhubung sesuai kuota
        $all_users = $pdo->query("SELECT id, username, email, apikey_quota FROM users WHERE role='user'")->fetchAll();
        $distributed = 0;
        foreach ($all_users as $u) {
            $wa_connected = is_dir("/var/www/wa-backend/sessions/" . $u['email']);
            if (!$wa_connected) continue;

            // Hitung apikey yang sudah dimiliki user ini
            $owned = $pdo->prepare("SELECT COUNT(*) FROM apikey_pool WHERE assigned_to=?");
            $owned->execute([$u['username']]);
            $owned_count = (int)$owned->fetchColumn();

            $need = $u['apikey_quota'] - $owned_count;
            if ($need <= 0) continue;

            // Ambil apikey bebas sebanyak yang dibutuhkan
            $free = $pdo->prepare("SELECT id FROM apikey_pool WHERE assigned_to IS NULL LIMIT ?");
            $free->bindValue(1, $need, PDO::PARAM_INT);
            $free->execute();
            foreach ($free->fetchAll() as $k) {
                $pdo->prepare("UPDATE apikey_pool SET assigned_to=? WHERE id=?")->execute([$u['username'], $k['id']]);
                $distributed++;
            }

            // Sync ke wa_bot_settings: gabungkan semua apikey user
            $all_keys = $pdo->prepare("SELECT api_key FROM apikey_pool WHERE assigned_to=?");
            $all_keys->execute([$u['username']]);
            $keys_str = implode(',', array_column($all_keys->fetchAll(), 'api_key'));
            $chk = $pdo->prepare("SELECT username FROM wa_bot_settings WHERE username=?");
            $chk->execute([$u['username']]);
            if ($chk->rowCount() > 0) {
                $pdo->prepare("UPDATE wa_bot_settings SET api_keys=? WHERE username=?")->execute([$keys_str, $u['username']]);
            } else {
                $pdo->prepare("INSERT INTO wa_bot_settings (username, api_keys, api_url, model, system_prompt, knowledge_base, delay_read, delay_typing, is_active) VALUES (?,?,'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions','gemini-2.5-flash','','','2-10','2-5',0)")
                    ->execute([$u['username'], $keys_str]);
            }
        }
        $_SESSION['flash_msg'] = "Distribusi selesai. $distributed API Key didistribusikan.";
        $_SESSION['flash_type'] = 'success';
        header("Location: chat.php#page_anggota"); exit;

    } elseif ($au_act === 'release_apikeys') {
        // Lepas semua apikey dari user tertentu
        $au_uname = trim($_POST['au_bot_username'] ?? $_POST['au_release_username'] ?? '');
        if ($au_uname) {
            $pdo->prepare("UPDATE apikey_pool SET assigned_to=NULL WHERE assigned_to=?")->execute([$au_uname]);
            $pdo->prepare("UPDATE wa_bot_settings SET api_keys='' WHERE username=?")->execute([$au_uname]);
        }
        echo json_encode(['success' => true]); exit;

    } elseif ($au_act === 'save_bot') {
        $au_uname   = trim($_POST['au_bot_username']);
        $au_api_url = trim($_POST['au_api_url']);
        $au_quota   = max(0, (int)($_POST['au_quota'] ?? 0));
        $au_model   = trim($_POST['au_model']);
        $pdo->prepare("UPDATE users SET apikey_quota=? WHERE username=?")->execute([$au_quota, $au_uname]);

        if ($au_quota === 0) {
            $pdo->prepare("UPDATE apikey_pool SET assigned_to=NULL WHERE assigned_to=?")->execute([$au_uname]);
            $keys_str = '';
        } else {
            $stmt_owned = $pdo->prepare("SELECT COUNT(*) FROM apikey_pool WHERE assigned_to=?");
            $stmt_owned->execute([$au_uname]);
            $owned_count = (int)$stmt_owned->fetchColumn();
            if ($owned_count > $au_quota) {
                $excess = $pdo->prepare("SELECT id FROM apikey_pool WHERE assigned_to=? LIMIT ?");
                $excess->bindValue(1, $au_uname);
                $excess->bindValue(2, $owned_count - $au_quota, PDO::PARAM_INT);
                $excess->execute();
                foreach ($excess->fetchAll() as $k) {
                    $pdo->prepare("UPDATE apikey_pool SET assigned_to=NULL WHERE id=?")->execute([$k['id']]);
                }
            } elseif ($owned_count < $au_quota) {
                $need = $au_quota - $owned_count;
                $free = $pdo->prepare("SELECT id FROM apikey_pool WHERE assigned_to IS NULL LIMIT ?");
                $free->bindValue(1, $need, PDO::PARAM_INT);
                $free->execute();
                foreach ($free->fetchAll() as $k) {
                    $pdo->prepare("UPDATE apikey_pool SET assigned_to=? WHERE id=?")->execute([$au_uname, $k['id']]);
                }
            }
            $all_keys = $pdo->prepare("SELECT api_key FROM apikey_pool WHERE assigned_to=?");
            $all_keys->execute([$au_uname]);
            $keys_str = implode(',', array_column($all_keys->fetchAll(), 'api_key'));
        }

        $stmt_chk = $pdo->prepare("SELECT username FROM wa_bot_settings WHERE username=?");
        $stmt_chk->execute([$au_uname]);
        if ($stmt_chk->rowCount() > 0) {
            $pdo->prepare("UPDATE wa_bot_settings SET api_url=?, model=?, api_keys=? WHERE username=?")
                ->execute([$au_api_url, $au_model, $keys_str, $au_uname]);
        } else {
            $pdo->prepare("INSERT INTO wa_bot_settings (username, api_url, api_keys, model, system_prompt, knowledge_base, delay_read, delay_typing, is_active) VALUES (?,?,?,?,'','','2-10','2-5',0)")
                ->execute([$au_uname, $au_api_url, $keys_str, $au_model]);
        }
        $_SESSION['flash_msg'] = "Pengaturan bot untuk $au_uname berhasil disimpan.";
        $_SESSION['flash_type'] = 'success';
        header("Location: chat.php"); exit;
    }
}

function formatJid($jid) { 
    $clean = str_replace(['@s.whatsapp.net', '@lid', '@g.us'], '', $jid); 
    return explode(':', $clean)[0];
}

require 'controller.php';

$stmt_bot = $pdo->prepare("SELECT * FROM wa_bot_settings WHERE username = ?"); $stmt_bot->execute([$current_user]);
$bot = $stmt_bot->fetch();
$bot_active = (isset($bot['is_active']) && $bot['is_active'] == 1) ? "checked" : "";

$is_contact_saved = false; $header_name = ""; $current_real_number = "";
if ($active_jid) {
    $header_name = formatJid($active_jid);
}

$avatarColor = '#6366f1'; $avatarUrl = '';
if($active_jid){
    $colors = ['#6366f1','#8b5cf6','#06b6d4','#10b981','#f59e0b','#ef4444','#ec4899'];
    $avatarColor = $colors[abs(crc32($active_jid)) % count($colors)];
    $seed = urlencode($header_name);
    $avatarUrl = "https://api.dicebear.com/9.x/avataaars/svg?seed={$seed}";
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Dashboard - Sapaklien</title>
    <link rel="icon" href="logo.png" type="image/png">    
    <script>
        const currentUserInit = "<?= htmlspecialchars($current_user) ?>";
        const urlPage = new URLSearchParams(window.location.search).get('page');
        const savedPageInit = urlPage || localStorage.getItem('wa_active_page_' + currentUserInit) || 'chat';
        document.documentElement.setAttribute('data-active-page', savedPageInit);
    </script>

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
    <link rel="stylesheet" href="style.css?v=<?= time(); ?>">
</head>
<body>

<div class="mobile-menu-overlay" id="menuOverlay" onclick="toggleMobileMenu()"></div>
<div class="mobile-menu" id="mobileMenu">
<div class="nav-brand" style="margin-top: 10px; margin-bottom: 30px; display: flex; align-items: center; gap: 12px;">
        <a href="index.php" style="display: flex; align-items: center; gap: 12px; text-decoration: none; flex: 1;">
        <img src="logo.png?v=2" style="width: 40px; height: 40px; object-fit: contain; flex-shrink: 0;">
        
        <div style="flex: 1; line-height: 1.1;">
            <div style="font-size: 20px; font-weight: 800; color: var(--text-main); letter-spacing: -0.5px;">
                <span style="color: #1a73e8;">Sapa</span>klien
            </div>
            <div style="font-size: 10px; color: var(--text-muted); font-weight: 500; margin-top: 3px;">Asisten Sapa Klien Otomatis</div>
        </div>
        </a>
    </div>
    
    <div class="nav-menu" style="flex:1;">
        <a class="nav-item nav-menu-btn" data-page="chat" onclick="switchPage('chat')"><i class="fa-regular fa-comment-dots"></i> Chat</a>
        <a class="nav-item nav-menu-btn" data-page="leads" onclick="switchPage('leads')"><i class="fa-solid fa-shuffle"></i> Leads</a>
        <a class="nav-item nav-menu-btn" data-page="broadcast" onclick="switchPage('broadcast')"><i class="fa-solid fa-bullhorn"></i> Broadcast</a>
        <a class="nav-item nav-menu-btn" data-page="kontak" onclick="toggleMobileMenu(); switchPage('kontak')"><i class="fa-solid fa-address-book"></i> Kontak</a>
        <a class="nav-item nav-menu-btn" data-page="bot" onclick="switchPage('bot')"><i class="fa-solid fa-robot"></i> Bot AI</a>

        <a class="nav-item nav-menu-btn" data-page="blacklist" onclick="toggleMobileMenu(); switchPage('blacklist')"><i class="fa-solid fa-ban"></i> Blacklist</a>
        <a class="nav-item nav-menu-btn" data-page="laporan" onclick="toggleMobileMenu(); switchPage('laporan')"><i class="fa-solid fa-chart-bar"></i> Statistik & Laporan</a>
        <?php if($is_admin): ?>
        <a class="nav-item nav-menu-btn" data-page="anggota" onclick="toggleMobileMenu(); switchPage('anggota')"><i class="fa-solid fa-users"></i> Anggota</a>
        <?php endif; ?>
        <?php if($is_admin): ?>
        <a class="nav-item nav-menu-btn" data-page="internal_chat" onclick="toggleMobileMenu(); switchPage('internal_chat')"><i class="fa-solid fa-headset"></i> Chat User <span class="nav-badge" id="mobileAdminUnreadBadge" style="display:none;">!</span></a>
        <?php else: ?>
        <a class="nav-item nav-menu-btn" data-page="internal_chat" onclick="toggleMobileMenu(); switchPage('internal_chat')"><i class="fa-solid fa-headset"></i> Chat Admin <span class="nav-badge" id="mobileUserUnreadBadge" style="display:none;">!</span></a>
        <?php endif; ?>
    </div>
    
    <div class="nav-menu">
        <?php if($is_wa_linked): ?>
            <a class="nav-item wa-status-btn" onclick="toggleMobileMenu(); handleWaAction()"><i class="fa-solid fa-link wa-status-icon" style="color: #22c55e;"></i> <span class="wa-status-text" style="color: #22c55e; font-weight: 600;">Terhubung</span></a>
        <?php else: ?>
            <a class="nav-item wa-status-btn" onclick="toggleMobileMenu(); handleWaAction()"><i class="fa-solid fa-link-slash wa-status-icon" style="color: var(--danger);"></i> <span class="wa-status-text" style="color: var(--danger); font-weight: 600;">Terputus</span></a>
        <?php endif; ?>
        <?php if($is_tg_linked): ?>
            <a class="nav-item tg-status-btn" onclick="toggleMobileMenu(); handleTgAction()"><i class="fa-brands fa-telegram tg-status-icon" style="color: #229ED9;"></i> <span class="tg-status-text" style="color: #229ED9; font-weight: 600;">TG Terhubung</span></a>
        <?php else: ?>
            <a class="nav-item tg-status-btn" onclick="toggleMobileMenu(); handleTgAction()"><i class="fa-brands fa-telegram tg-status-icon" style="color: var(--danger);"></i> <span class="tg-status-text" style="color: var(--danger); font-weight: 600;">TG Terputus</span></a>
        <?php endif; ?>
        <a class="nav-item" onclick="toggleMobileMenu(); logoutWeb()"><i class="fa-solid fa-right-from-bracket" style="color: var(--danger);"></i> Keluar</a>
        
        <div style="padding: 20px 24px; display: flex; align-items: center; gap: 12px; margin-top: 10px; border-top: 1px solid var(--border); cursor: pointer;" onclick="toggleMobileMenu(); document.getElementById('profileModal').style.display='flex'">
            <div id="myProfilePicMenu" class="chat-item-avatar" style="width:36px; height:36px; font-size:14px; background-color:var(--primary);"><i class="fa-solid fa-user"></i></div>
            <div style="overflow: hidden;">
                <div style="font-size: 13px; font-weight: 600; color: var(--text-main); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;"><?= htmlspecialchars($current_user) ?></div>
                <div style="font-size: 11px; color: var(--text-muted);"><?= ucfirst($current_role) ?></div>
            </div>
        </div>
    </div>
</div>

<div class="app-wrapper">
    <div class="panel nav-sidebar desktop-only">
<div class="nav-brand" style="display: flex; align-items: center; gap: 12px; padding: 20px 24px;">
            <a href="index.php" style="display: flex; align-items: center; gap: 12px; text-decoration: none;">
            <img src="logo.png?v=2" style="width: 40px; height: 40px; object-fit: contain; flex-shrink: 0;">
            
            <div style="line-height: 1.1;">
                <div style="font-size: 22px; font-weight: 800; color: var(--text-main); letter-spacing: -0.5px;">
                    <span style="color: #1a73e8;">Sapa</span>klien
                </div>
                <div style="font-size: 10px; color: var(--text-muted); font-weight: 500; margin-top: 3px; white-space: nowrap;">Asisten Sapa Klien Otomatis</div>
            </div>
            </a>
        </div>
        <div class="nav-menu scrollable">
            <a class="nav-item nav-menu-btn" data-page="chat" onclick="switchPage('chat')"><i class="fa-regular fa-comment-dots"></i> Chat</a>
            <a class="nav-item nav-menu-btn" data-page="leads" onclick="switchPage('leads')"><i class="fa-solid fa-shuffle"></i> Leads</a>
            <a class="nav-item nav-menu-btn" data-page="broadcast" onclick="switchPage('broadcast')"><i class="fa-solid fa-bullhorn"></i> Broadcast</a>
            <a class="nav-item nav-menu-btn" data-page="kontak" onclick="switchPage('kontak')"><i class="fa-solid fa-address-book"></i> Kontak</a>
            <a class="nav-item nav-menu-btn" data-page="bot" onclick="switchPage('bot')"><i class="fa-solid fa-robot"></i> Bot AI</a>

            <a class="nav-item nav-menu-btn" data-page="blacklist" onclick="switchPage('blacklist')"><i class="fa-solid fa-ban"></i> Blacklist</a>
            <a class="nav-item nav-menu-btn" data-page="laporan" onclick="switchPage('laporan')"><i class="fa-solid fa-chart-bar"></i> Statistik & Laporan</a>
            <?php if($is_admin): ?>
            <a class="nav-item nav-menu-btn" data-page="anggota" onclick="switchPage('anggota')"><i class="fa-solid fa-users"></i> Anggota</a>
            <?php endif; ?>
            <?php if($is_admin): ?>
            <a class="nav-item nav-menu-btn" data-page="internal_chat" onclick="switchPage('internal_chat')"><i class="fa-solid fa-headset"></i> Chat User <span class="nav-badge" id="adminUnreadBadge" style="display:none;">!</span></a>
            <?php else: ?>
            <a class="nav-item nav-menu-btn" data-page="internal_chat" onclick="switchPage('internal_chat')"><i class="fa-solid fa-headset"></i> Chat Admin <span class="nav-badge" id="userUnreadBadge" style="display:none;">!</span></a>
            <?php endif; ?>
        </div>
        <div class="nav-spacer"></div>
        <div class="nav-menu">
            <?php if($is_wa_linked): ?>
                <a class="nav-item wa-status-btn" onclick="handleWaAction()"><i class="fa-solid fa-link wa-status-icon" style="color: #22c55e;"></i> <span class="wa-status-text" style="color: #22c55e; font-weight: 600;">Terhubung</span></a>
            <?php else: ?>
                <a class="nav-item wa-status-btn" onclick="handleWaAction()"><i class="fa-solid fa-link-slash wa-status-icon" style="color: var(--danger);"></i> <span class="wa-status-text" style="color: var(--danger); font-weight: 600;">Terputus</span></a>
            <?php endif; ?>
            <?php if($is_tg_linked): ?>
                <a class="nav-item tg-status-btn" onclick="handleTgAction()"><i class="fa-brands fa-telegram tg-status-icon" style="color: #229ED9;"></i> <span class="tg-status-text" style="color: #229ED9; font-weight: 600;">TG Terhubung</span></a>
            <?php else: ?>
                <a class="nav-item tg-status-btn" onclick="handleTgAction()"><i class="fa-brands fa-telegram tg-status-icon" style="color: var(--danger);"></i> <span class="tg-status-text" style="color: var(--danger); font-weight: 600;">TG Terputus</span></a>
            <?php endif; ?>
            <a class="nav-item" onclick="logoutWeb()"><i class="fa-solid fa-right-from-bracket" style="color: var(--danger);"></i> Keluar</a>
            
            <div style="padding: 20px 24px; display: flex; align-items: center; gap: 12px; margin-top: 20px; border-top: 1px solid var(--border); cursor: pointer;" onclick="document.getElementById('profileModal').style.display='flex'">
                <div id="myProfilePic" class="chat-item-avatar" style="width:36px; height:36px; font-size:14px; background-color:var(--primary);"><i class="fa-solid fa-user"></i></div>
                <div style="overflow: hidden;">
                    <div style="font-size: 13px; font-weight: 600; color: var(--text-main); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;"><?= htmlspecialchars($current_user) ?></div>
                    <div style="font-size: 11px; color: var(--text-muted);"><?= ucfirst($current_role) ?></div>
                </div>
            </div>
        </div>
    </div>

    <div class="panel inbox-panel <?= $active_jid ? 'mobile-hidden' : '' ?>" id="inboxListPanel">
        <div class="inbox-header">
            <div style="display:flex; justify-content:space-between; align-items:center;">
                <div class="inbox-title">
                    <i class="fa-solid fa-bars mobile-only" style="font-size:18px; color:var(--text-muted); cursor:pointer; margin-right:15px;" onclick="toggleMobileMenu()" role="button" aria-label="Buka menu navigasi"></i>
                    <span id="inboxPlatformLabel">Inbox</span>
                </div>
                <div class="badge-new" id="badgeTotalUnread" style="display:none;">0 Baru</div>
            </div>
            <!-- Platform Switcher WA / TG -->
            <div style="display:flex; gap:6px; margin-top:10px; margin-bottom:4px;">
                <button id="btnSwitchWA" onclick="switchPlatform('wa')" style="flex:1; padding:7px 0; border-radius:8px; border:2px solid #22c55e; background:#f0fdf4; color:#166534; font-weight:700; font-size:13px; cursor:pointer; display:flex; align-items:center; justify-content:center; gap:6px;">
                    <i class="fa-brands fa-whatsapp"></i> WhatsApp
                </button>
                <button id="btnSwitchTG" onclick="switchPlatform('tg')" style="flex:1; padding:7px 0; border-radius:8px; border:2px solid #e2e8f0; background:#f8fafc; color:#64748b; font-weight:700; font-size:13px; cursor:pointer; display:flex; align-items:center; justify-content:center; gap:6px;">
                    <i class="fa-brands fa-telegram"></i> Telegram
                </button>
            </div>
            <div class="search-bar">
                <i class="fa-solid fa-search"></i>
                <input type="text" id="inboxSearchInput" placeholder="Cari percakapan..." oninput="filterInboxSearch(this.value)">
            </div>
        </div>
        
        <!-- WA Inbox -->
        <div id="waInboxContainer">
            <div class="tabs-inbox">
                <div id="tabBtn_saved" class="tab-inbox-btn active" onclick="switchTab('saved')">Tersimpan <span id="badgeSaved" style="display:none; color:var(--danger); margin-left:4px;">●</span></div>
                <div id="tabBtn_unsaved" class="tab-inbox-btn" onclick="switchTab('unsaved')">Baru <span id="badgeUnsaved" style="display:none; color:var(--danger); margin-left:4px;">●</span></div>
            </div>
            <div class="chat-list-scroll">
                <div id="listSaved"><?php
$skeletonHtml = '';
for($i=0;$i<5;$i++) $skeletonHtml .= '<div class="skeleton-item"><div class="skeleton skeleton-avatar"></div><div class="skeleton-lines"><div class="skeleton skeleton-line" style="width:60%"></div><div class="skeleton skeleton-line short"></div></div></div>';
echo $skeletonHtml;
?></div>
                <div id="listUnsaved" style="display:none;"></div>
            </div>
        </div>

        <!-- TG Inbox -->
        <div id="tgInboxContainer" style="display:none; flex-direction:column; flex:1; overflow:hidden;">
            <div class="chat-list-scroll" id="tgChatList"></div>
        </div>

        <?php if($is_admin): ?>
        <!-- Internal chat user list (hidden by default) -->
        <div id="icUserListContainer" style="display:none; flex-direction:column; flex:1; overflow:hidden;">
            <div class="inbox-header">
                <div class="inbox-title"><i class="fa-solid fa-bars mobile-only" onclick="toggleMobileMenu()" style="font-size:18px; color:var(--text-muted); cursor:pointer; margin-right:15px;" role="button" aria-label="Buka menu navigasi"></i><i class="fa-solid fa-headset" style="color:var(--primary); margin-right:8px;"></i> Chat User</div>
            </div>
            <div id="icUserListItems" style="flex:1; overflow-y:auto;"></div>
        </div>
        <?php endif; ?>
    </div>

    <div class="panel chat-panel <?= !$active_jid ? 'mobile-hidden' : '' ?>" id="mainContentArea">
        
        <div id="page_chat" class="view-section">
<div id="chatEmptyState" class="empty-state" style="<?= $active_jid ? 'display:none;' : 'display:flex;' ?> background: #f8fafc; flex:1; width: 100%; justify-content: center; align-items: center;">
                <div style="text-align: center; max-width: 360px; padding: 20px;">
                    <div style="width: 100px; height: 100px; border-radius: 50%; background: #f1f5f9; display: flex; align-items: center; justify-content: center; margin: 0 auto 20px; overflow: hidden;">
                        <img src="logo.png?v=2" style="width: 55%; height: 55%; object-fit: contain; opacity: 0.5;">
                    </div>
                    <h2 style="font-size: 22px; font-weight: 800; color: #94a3b8; margin-bottom: 8px; letter-spacing: -0.5px;">Selamat Datang!</h2>
                    <p style="font-size: 14px; color: #94a3b8; margin-bottom: 20px; line-height: 1.6;">
                        <?php if (!$is_wa_linked): ?>
                            Hubungkan nomor WhatsApp Anda untuk mulai menerima dan mengelola percakapan.
                        <?php else: ?>
                            Pilih percakapan di sebelah kiri atau tunggu pesan masuk dari pelanggan Anda.
                        <?php endif; ?>
                    </p>
                    <?php if (!$is_wa_linked): ?>
                    <button onclick="switchPage('pairing')" style="background: var(--primary); color: white; border: none; padding: 11px 22px; border-radius: var(--radius-md); font-weight: 600; font-size: 14px; cursor: pointer; display: inline-flex; align-items: center; gap: 8px;">
                        <i class="fa-brands fa-whatsapp"></i> Hubungkan WhatsApp
                    </button>
                    <?php endif; ?>
                </div>
            </div>

            <div id="chatBoxState" style="<?= $active_jid ? 'display:flex; flex-direction:column; height:100%;' : 'display:none;' ?>">
                <div class="chat-header">
                    <div class="chat-header-profile">
                        <i class="fa-solid fa-arrow-left mobile-only" onclick="closeActiveChat(event)" style="font-size:18px; cursor:pointer; color:var(--text-muted);" role="button" aria-label="Kembali ke daftar chat"></i>
                        <div class="chat-item-avatar" id="chatHeaderAvatar" style="background-color:<?= $avatarColor ?>; background-image:url('<?= $avatarUrl ?>'); width:40px; height:40px;"></div>
                        <div>
                            <div class="chat-header-name" id="chatHeaderName"><?= $header_name ?></div>
                            <div class="chat-header-role" id="chatHeaderSub">WhatsApp Account</div>
                        </div>
                    </div>
                    
                    <div class="chat-header-actions" style="position:relative; display:flex; gap:18px; align-items:center;">
                        <i class="fa-solid fa-magnifying-glass" title="Detail Kontak" onclick="openContactProfile()" role="button" aria-label="Lihat detail kontak"></i>
                        <i class="fa-solid fa-ellipsis-vertical" title="Menu" onclick="toggleChatMenu()"></i>
                        
                        <div id="chatDropdownMenu" style="display:none; position:absolute; right:35px; top:35px; background:white; border:1px solid var(--border); box-shadow:var(--shadow); border-radius:var(--radius-md); width:160px; z-index:100; flex-direction:column; overflow:hidden;">
                            <div id="btnMenuSave" onclick="toggleChatMenu(); openModal('add')" style="padding:12px 15px; cursor:pointer; font-size:13px; font-weight:600; color:var(--text-main); border-bottom:1px solid var(--border); display:flex; align-items:center; gap:10px;">
                                <i class="fa-solid fa-user-plus" style="color:var(--primary); width:16px;"></i> Simpan
                            </div>
                            <div id="btnMenuEdit" onclick="toggleChatMenu(); openModal('edit')" style="padding:12px 15px; cursor:pointer; font-size:13px; font-weight:600; color:var(--text-main); border-bottom:1px solid var(--border); display:flex; align-items:center; gap:10px;">
                                <i class="fa-solid fa-pen" style="color:var(--primary); width:16px;"></i> Edit Kontak
                            </div>
                            <div onclick="toggleChatMenu(); deleteActiveContact()" style="padding:12px 15px; cursor:pointer; font-size:13px; font-weight:600; color:var(--danger); display:flex; align-items:center; gap:10px; background:#fef2f2;">
                                <i class="fa-solid fa-trash" style="width:16px;"></i> Hapus Kontak
                            </div>
                        </div>
                    </div>
                </div>
                
                <div class="chat-messages" id="messageContainer">
                    <div style="text-align:center; margin-top:20px; color:var(--text-muted);"><i class="fa-solid fa-spinner fa-spin"></i> Memuat percakapan...</div>
                </div>
                
                <div id="attachPreviewWrap" style="display:none; position:absolute; bottom:80px; left:24px; background:white; padding:10px; border-radius:12px; box-shadow:var(--shadow); border:1px solid var(--border); align-items:flex-start; gap:10px; z-index:10;">
                    <img id="attachPreviewImg" src="" style="max-width:100px; max-height:100px; border-radius:8px; object-fit:cover;">
                    <i class="fa-solid fa-circle-xmark" style="color:var(--danger); cursor:pointer; font-size:18px;" onclick="removeAttachment()"></i>
                </div>
                
                <div class="chat-input-area">
                    <div class="chat-input-actions">
                        <input type="file" id="msgImageAttach" accept="image/*" style="display:none;" onchange="previewAttachment(this)">
                        <i class="fa-solid fa-paperclip" title="Kirim Gambar" onclick="document.getElementById('msgImageAttach').click()" role="button" aria-label="Lampirkan gambar"></i>
                    </div>
                    <div class="chat-input-wrapper">
                        <input type="text" id="msgInput" placeholder="Ketik pesan..." onkeypress="if(event.key==='Enter') sendMessage()">
                    </div>
                    <button class="btn-send-main" onclick="sendMessage()" aria-label="Kirim pesan"><i class="fa-solid fa-paper-plane"></i></button>
                </div>
            </div>

        <!-- TG Empty State (inside page_chat, hidden when WA active) -->
        <div id="tgChatEmptyState" class="empty-state" style="display:none; background:#f8fafc; flex:1; width:100%; justify-content:center; align-items:center;">
            <div style="text-align:center; max-width:360px; padding:20px;">
                <div style="width:100px; height:100px; border-radius:50%; background:#f1f5f9; display:flex; align-items:center; justify-content:center; margin:0 auto 20px; overflow:hidden;">
                    <i class="fa-brands fa-telegram" style="font-size:48px; color:#229ED9; opacity:0.5;"></i>
                </div>
                <h2 style="font-size:22px; font-weight:800; color:#94a3b8; margin-bottom:8px; letter-spacing:-0.5px;">Selamat Datang!</h2>
                <p style="font-size:14px; color:#94a3b8; margin-bottom:20px; line-height:1.6;" id="tgEmptyMsg">Hubungkan bot Telegram untuk mulai menerima pesan.</p>
                <button onclick="openTgPairing()" style="background:#229ED9; color:white; border:none; padding:11px 22px; border-radius:var(--radius-md); font-weight:600; font-size:14px; cursor:pointer; display:inline-flex; align-items:center; gap:8px;">
                    <i class="fa-brands fa-telegram"></i> Hubungkan Telegram
                </button>
            </div>
        </div>
        <!-- TG Chat Box (inside page_chat, hidden when WA active) -->
        <div id="tgChatBoxState" style="display:none; flex-direction:column; height:100%;">
            <div class="chat-header">
                <div class="chat-header-profile">
                    <i class="fa-solid fa-arrow-left mobile-only" onclick="closeTgChat()" style="font-size:18px; cursor:pointer; color:var(--text-muted);"></i>
                    <div class="chat-item-avatar" id="tgChatHeaderAvatar" style="background:#229ED9; color:white; display:flex; align-items:center; justify-content:center; font-size:18px; width:40px; height:40px;"><i class="fa-brands fa-telegram"></i></div>
                    <div>
                        <div class="chat-header-name" id="tgChatHeaderName">-</div>
                        <div class="chat-header-role">Telegram</div>
                    </div>
                </div>
                <div class="chat-header-actions">
                    <i class="fa-solid fa-rotate" title="Refresh" onclick="tgLoadMessages(tgActiveChatId)" style="cursor:pointer;"></i>
                </div>
            </div>
            <div class="chat-messages" id="tgMessageContainer">
                <div style="text-align:center; margin-top:20px; color:var(--text-muted);"><i class="fa-solid fa-spinner fa-spin"></i> Memuat...</div>
            </div>
            <div id="tgAttachPreviewWrap" style="display:none; position:absolute; bottom:80px; left:24px; background:white; padding:10px; border-radius:12px; box-shadow:var(--shadow); border:1px solid var(--border); align-items:flex-start; gap:10px; z-index:10;">
                <img id="tgAttachPreviewImg" src="" style="max-width:100px; max-height:100px; border-radius:8px; object-fit:cover;">
                <i class="fa-solid fa-circle-xmark" style="color:var(--danger); cursor:pointer; font-size:18px;" onclick="tgRemoveAttachment()"></i>
            </div>
            <div class="chat-input-area">
                <div class="chat-input-actions">
                    <input type="file" id="tgMsgImageAttach" accept="image/*" style="display:none;" onchange="tgPreviewAttachment(this)">
                    <i class="fa-solid fa-paperclip" onclick="document.getElementById('tgMsgImageAttach').click()" style="cursor:pointer;"></i>
                </div>
                <div class="chat-input-wrapper">
                    <input type="text" id="tgMsgInput" placeholder="Ketik pesan Telegram..." onkeypress="if(event.key==='Enter') tgSendMessage()">
                </div>
                <button class="btn-send-main" onclick="tgSendMessage()"><i class="fa-solid fa-paper-plane"></i></button>
            </div>
        </div>

        </div>

        <div id="page_leads" class="view-section">
            <div class="page-header" style="border-bottom: none; padding-bottom: 0;">
                <div class="page-title"><i class="fa-solid fa-bars mobile-only" onclick="toggleMobileMenu()" style="cursor:pointer; color:var(--text-muted); margin-right:15px;" role="button" aria-label="Buka menu navigasi"></i> Pencari Leads Otomatis</div>
            </div>
            <div class="page-content" style="padding-top: 15px;">
                <p style="font-size:13px; color:var(--text-muted); margin-bottom:20px;">Sistem akan mengacak nomor dari awalan yang diberikan dan mengirimkan pesan secara otomatis.</p>
                
                <div class="tabs-inbox" id="randTabRow" style="margin-bottom:20px; border-bottom: 2px solid var(--border);">
                    <div class="tab-inbox-btn active" id="tabRand_brutal" onclick="switchRandTab('brutal')" style="color:#1877f2; border-bottom-color:#1877f2;"><i class="fa-solid fa-rocket"></i> Mode Brutal</div>
                    <div class="tab-inbox-btn" id="tabRand_ramah" onclick="switchRandTab('ramah')"><i class="fa-solid fa-handshake"></i> Mode Ramah</div>
                </div>

                <input type="hidden" id="activeRandMode" value="brutal">

                <div style="display:flex; gap:15px; margin-bottom:15px; flex-wrap: wrap;">
                    <div style="flex:1; min-width: 150px;"><label>Awalan</label><input type="text" id="randPrefix" placeholder="62812"></div>
                    <div style="flex:1; min-width: 150px;"><label>Target Sukses</label><input type="number" id="randCount" value="5" min="1"></div>
                    <input type="hidden" id="randDelay" value="15-60">
                </div>

                <div id="content_brutal">
                    <label>Pesan Pertama (Teks Saja)</label>
                    <textarea id="randTextBrutal" rows="4" placeholder="Halo! Kami ada promo..."></textarea>
                    <label>Gambar Promosi (Opsional)</label>
                    <div class="file-upload-wrapper">
                      <input type="file" id="randImageBrutal" accept="image/*" class="hidden-input">
                      <label for="randImageBrutal" class="custom-file-label">
                        <span class="custom-btn">Pilih File</span>
                        <span class="file-text" id="randImageBrutal-text">Tidak ada file</span>
                      </label>
                    </div>
                </div>

                <div id="content_ramah" style="display:none;">
                    <label>Pesan Pertama (Teks Saja)</label>
                    <textarea id="randTextRamah" rows="2" placeholder="Halo kak, ini Rio?"></textarea>
                    
                    <div style="padding:20px; background:#f8fafc; border-radius:var(--radius-md); margin-top:20px; border:1px solid var(--border);">
                        <label>Gambar Balasan (Opsional)</label>
                        <div class="file-upload-wrapper">
                          <input type="file" id="randImageRamah" accept="image/*" class="hidden-input">
                          <label for="randImageRamah" class="custom-file-label">
                            <span class="custom-btn">Pilih File</span>
                            <span class="file-text" id="randImageRamah-text">Tidak ada file</span>
                          </label>
                        </div>
                        <label>Pesan Kedua</label>
                        <textarea id="randReplyText" rows="3" placeholder="Iya kak, saya admin..."></textarea>
                    </div>
                </div>

                <div id="randLog" class="broadcast-log" style="display:none;"></div>
                
                <div style="margin-top:10px; display:none;" id="btnGoToKontak">
                    <button onclick="switchPage('kontak')" class="btn-submit" style="background:#10b981; width:100%; padding:12px;">
                        <i class="fa-solid fa-address-book"></i> Lihat Daftar Kontak Leads
                    </button>
                </div>
                
                <div style="display:flex; gap:15px; margin-top:25px;">
                    <button id="btnRand" class="btn-submit" style="background:#1877f2; width:100%; padding:15px; font-size: 15px;" onclick="startRand()">Mulai Eksekusi</button>
                    <button id="btnRandStop" class="btn-submit" style="display:none; background:#ef4444; width:100%; padding:15px; font-size: 15px;" onclick="stopRand()">Hentikan Tugas</button>
                </div>
            </div>
        </div>

        <div id="page_broadcast" class="view-section">
            <div class="page-header" style="border-bottom: none; padding-bottom: 0;">
                <div class="page-title"><i class="fa-solid fa-bars mobile-only" onclick="toggleMobileMenu()" style="cursor:pointer; color:var(--text-muted); margin-right:15px;" role="button" aria-label="Buka menu navigasi"></i> Broadcast Pesan</div>
            </div>
            <div class="page-content" style="padding-top: 15px;">
                <p style="font-size:13px; color:var(--text-muted); margin-bottom:20px;">Kirim pesan ke daftar nomor yang Anda tentukan sendiri.</p>

                <div class="tabs-inbox" id="bcTabRow" style="margin-bottom:20px; border-bottom: 2px solid var(--border);">
                    <div class="tab-inbox-btn active" id="tabBc_brutal" onclick="switchBcTab('brutal')" style="color:#1877f2; border-bottom-color:#1877f2;"><i class="fa-solid fa-rocket"></i> Mode Brutal</div>
                    <div class="tab-inbox-btn" id="tabBc_ramah" onclick="switchBcTab('ramah')"><i class="fa-solid fa-handshake"></i> Mode Ramah</div>

                </div>

                <input type="hidden" id="activeBcMode" value="brutal">

                <div class="bc-input-row" style="display:flex; gap:15px; margin-bottom:15px; flex-wrap:wrap;">
                    <div style="flex:3; min-width:150px;"><label>Nomor Tujuan (Koma / Enter)</label><textarea id="bcNumbers" rows="4" placeholder="62812345678&#10;62898765432"></textarea></div>
                </div>

                <div id="bc_content_brutal">
                    <label>Gambar Promosi (Opsional)</label>
                    <div class="file-upload-wrapper">
                      <input type="file" id="bcImageBrutal" accept="image/*" class="hidden-input">
                      <label for="bcImageBrutal" class="custom-file-label">
                        <span class="custom-btn">Pilih File</span>
                        <span class="file-text" id="bcImageBrutal-text">Tidak ada file</span>
                      </label>
                    </div>
                    <label>Isi Pesan</label>
                    <textarea id="bcTextBrutal" rows="5" placeholder="Ketik pesan promosi Anda di sini..."></textarea>
                </div>

                <div id="bc_content_ramah" style="display:none;">
                    <label>Pesan Pertama (Teks Saja)</label>
                    <textarea id="bcTextRamah" rows="2" placeholder="Halo kak, ini Rio?"></textarea>

                    <div style="padding:20px; background:#f8fafc; border-radius:var(--radius-md); margin-top:20px; border:1px solid var(--border);">
                        <input type="hidden" id="bcTimeout" value="3600">
                        <input type="hidden" id="bcReplyDelay" value="2-10">
                        <label>Gambar Balasan (Opsional)</label>
                        <div class="file-upload-wrapper">
                          <input type="file" id="bcImageRamah" accept="image/*" class="hidden-input">
                          <label for="bcImageRamah" class="custom-file-label">
                            <span class="custom-btn">Pilih File</span>
                            <span class="file-text" id="bcImageRamah-text">Tidak ada file</span>
                          </label>
                        </div>
                        <label>Pesan Kedua</label>
                        <textarea id="bcReplyText" rows="3" placeholder="Iya kak, saya admin..."></textarea>
                    </div>
                </div>

                <div id="bcLog" class="broadcast-log" style="display:none;"></div>

                <div style="display:flex; gap:15px; margin-top:25px;">
                    <button id="btnBc" class="btn-submit" style="background:#1877f2; width:100%; padding:15px; font-size:15px;" onclick="startBroadcast()">Mulai Kirim Broadcast</button>
                    <button id="btnBcStop" class="btn-submit" style="display:none; background:#ef4444; width:100%; padding:15px; font-size:15px;" onclick="stopBroadcast()">Hentikan Tugas</button>
                </div>


            </div>
        </div>

        <!-- HALAMAN LAPORAN & STATISTIK -->
        <div id="page_laporan" class="view-section">
            <div class="page-header" style="border-bottom:none;padding-bottom:0;">
                <div class="page-title"><i class="fa-solid fa-bars mobile-only" onclick="toggleMobileMenu()" style="cursor:pointer;color:var(--text-muted);margin-right:15px;" role="button" aria-label="Buka menu navigasi"></i> Statistik &amp; Laporan</div>
            </div>
            <div class="page-content" style="padding-top:15px;">
                <!-- Kartu Ringkasan -->
                <div id="statsCards" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:14px;margin-bottom:24px;">
                    <div style="background:var(--surface);border:1px solid var(--border);border-radius:var(--radius-md);padding:18px;text-align:center;">
                        <div style="font-size:28px;font-weight:700;color:#1877f2;" id="stat_total_msg">-</div>
                        <div style="font-size:12px;color:var(--text-muted);margin-top:4px;">Total Pesan</div>
                    </div>
                    <div style="background:var(--surface);border:1px solid var(--border);border-radius:var(--radius-md);padding:18px;text-align:center;">
                        <div style="font-size:28px;font-weight:700;color:#10b981;" id="stat_sent">-</div>
                        <div style="font-size:12px;color:var(--text-muted);margin-top:4px;">Pesan Terkirim</div>
                    </div>
                    <div style="background:var(--surface);border:1px solid var(--border);border-radius:var(--radius-md);padding:18px;text-align:center;">
                        <div style="font-size:28px;font-weight:700;color:#8b5cf6;" id="stat_received">-</div>
                        <div style="font-size:12px;color:var(--text-muted);margin-top:4px;">Pesan Masuk</div>
                    </div>
                    <div style="background:var(--surface);border:1px solid var(--border);border-radius:var(--radius-md);padding:18px;text-align:center;">
                        <div style="font-size:28px;font-weight:700;color:#f59e0b;" id="stat_contacts">-</div>
                        <div style="font-size:12px;color:var(--text-muted);margin-top:4px;">Kontak Aktif</div>
                    </div>
                    <div style="background:var(--surface);border:1px solid var(--border);border-radius:var(--radius-md);padding:18px;text-align:center;">
                        <div style="font-size:28px;font-weight:700;color:#ef4444;" id="stat_broadcast_done">-</div>
                        <div style="font-size:12px;color:var(--text-muted);margin-top:4px;">Broadcast Selesai</div>
                    </div>
                    <div style="background:var(--surface);border:1px solid var(--border);border-radius:var(--radius-md);padding:18px;text-align:center;">
                        <div style="font-size:28px;font-weight:700;color:#06b6d4;" id="stat_quota_left">-</div>
                        <div style="font-size:12px;color:var(--text-muted);margin-top:4px;">Sisa Quota</div>
                    </div>
                </div>

                <!-- Grafik Pesan 7 Hari -->
                <div style="background:var(--surface);border:1px solid var(--border);border-radius:var(--radius-md);padding:20px;margin-bottom:20px;">
                    <div style="font-weight:600;font-size:14px;margin-bottom:16px;"><i class="fa-solid fa-chart-line" style="color:var(--primary);"></i> Aktivitas Pesan 7 Hari Terakhir</div>
                    <canvas id="chartMessages" height="80"></canvas>
                </div>

                <!-- Tabel Broadcast Terbaru -->
                <div style="background:var(--surface);border:1px solid var(--border);border-radius:var(--radius-md);padding:20px;">
                    <div style="font-weight:600;font-size:14px;margin-bottom:14px;"><i class="fa-solid fa-bullhorn" style="color:#1877f2;"></i> Riwayat Broadcast</div>
                    <div id="broadcastHistory" style="overflow-x:auto;">
                        <div style="color:var(--text-muted);font-size:13px;">Memuat...</div>
                    </div>
                </div>
            </div>
        </div>

        <div id="page_kontak" class="view-section">
            <div class="page-header" style="border-bottom:none; padding-bottom:10px;">
                <div class="page-title"><i class="fa-solid fa-bars mobile-only" onclick="toggleMobileMenu()" style="cursor:pointer;color:var(--text-muted);margin-right:15px;" role="button" aria-label="Buka menu navigasi"></i> Kontak</div>
                <div style="display:flex;gap:20px;font-size:18px;color:var(--text-muted);">
                    <a href="?action=export_csv" style="color:inherit;text-decoration:none;" title="Ekspor CSV"><i class="fa-solid fa-file-export"></i></a>
                    <i class="fa-solid fa-file-import" onclick="toggleImportArea()" style="cursor:pointer;" title="Impor Kontak"></i>
                </div>
            </div>

            <div class="page-content" style="padding-top:0;">
                <div id="importAreaForm" style="display:none;background:#f8fafc;padding:20px;border-radius:12px;margin-bottom:20px;border:1px solid var(--border);">
                    <h4 style="margin-bottom:15px;color:var(--primary);"><i class="fa-solid fa-file-import"></i> Tambah Kontak Masal</h4>
                    <form method="POST" enctype="multipart/form-data">
                        <input type="hidden" name="action" value="bulk_add">
                        <div style="display:flex;gap:20px;flex-wrap:wrap;">
                            <div style="flex:1;min-width:250px;">
                                <label>Upload File CSV</label>
                                <div class="file-upload-wrapper">
                                    <input type="file" name="csv_file" id="csvFileInputKontak" accept=".csv" class="hidden-input" onchange="document.getElementById('csvFileTextKontak').textContent=this.files[0]?this.files[0].name:'Tidak ada file'">
                                    <label for="csvFileInputKontak" class="custom-file-label" style="border-color:#1877f2;width:100%;">
                                        <span class="custom-btn" style="background:#1877f2;">Pilih File</span>
                                        <span class="file-text" id="csvFileTextKontak">Tidak ada file</span>
                                    </label>
                                </div>
                            </div>
                            <div style="flex:1;min-width:250px;">
                                <label>Atau Ketik Manual (Koma/Enter)</label>
                                <textarea name="numbers_list" rows="4" placeholder="Contoh: 62812xxx, 62899xxx" style="background:white;margin-bottom:0;"></textarea>
                            </div>
                        </div>
                        <div style="text-align:right;margin-top:15px;">
                            <button type="submit" class="btn-submit" style="background:#3b82f6;padding:10px 20px;">Mulai Impor</button>
                        </div>
                    </form>
                </div>

                <div class="table-responsive">
                    <table class="table-contact">
                        <thead>
                            <tr>
                                <th>Nama Kontak</th>
                                <th>Nomor WhatsApp</th>
                                <th style="text-align:right;">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($saved_contacts_data)): ?>
                                <tr><td colspan="3" style="text-align:center;padding:30px;color:var(--text-muted);">Belum ada kontak yang tersimpan.</td></tr>
                            <?php else: ?>
                                <?php
                                $_colors = ['#6366f1','#8b5cf6','#06b6d4','#10b981','#f59e0b','#ef4444','#ec4899'];
                                foreach ($saved_contacts_data as $jid => $c):
                                    $display_jid = $jid ?: $c['real_number'].'@s.whatsapp.net';
                                    $color = $_colors[abs(crc32($display_jid)) % count($_colors)];
                                    $initial = mb_strtoupper(mb_substr($c['contact_name'], 0, 1));
                                    $jid_esc = htmlspecialchars($jid, ENT_QUOTES);
                                    $name_esc = htmlspecialchars($c['contact_name'], ENT_QUOTES);
                                    $num_esc  = htmlspecialchars($c['real_number'], ENT_QUOTES);
                                ?>
                                <tr>
                                    <td style="font-weight:600;color:var(--text-main);">
                                        <div style="display:flex;align-items:center;gap:12px;">
                                            <div style="width:34px;height:34px;background:<?= $color ?>;border-radius:50%;display:flex;align-items:center;justify-content:center;color:white;font-size:13px;font-weight:700;flex-shrink:0;"><?= $initial ?></div>
                                            <?= htmlspecialchars($c['contact_name']) ?>
                                        </div>
                                    </td>
                                    <td style="color:var(--text-muted);"><?= $num_esc ?></td>
                                    <td style="text-align:right;overflow:visible;position:relative;">
                                        <div class="aksi-dropdown">
                                            <button type="button" onclick="toggleAksiMenu(this)" style="background:none;border:1px solid var(--border);border-radius:var(--radius-sm);padding:5px 10px;cursor:pointer;font-size:16px;color:var(--text-muted);">⋮</button>
                                            <div class="aksi-menu">
                                                <a href="javascript:void(0)" onclick="switchPage('chat');document.querySelector('.chat-item[data-jid=\'<?= $display_jid ?>\']')?.click();closeAllAksiMenus();" style="color:var(--primary);"><i class="fa-solid fa-comment"></i> Chat</a>
                                                <a href="javascript:void(0)" onclick="editContactFromBook('<?= $jid_esc ?>','<?= $name_esc ?>','<?= $num_esc ?>');closeAllAksiMenus();" style="color:#8b5cf6;"><i class="fa-solid fa-pen"></i> Edit</a>
                                                <form method="POST" style="margin:0;">
                                                    <input type="hidden" name="action" value="delete_contact">
                                                    <input type="hidden" name="remote_jid" value="<?= $jid_esc ?>">
                                                    <button type="button" onclick="confirmDelete(this.form);closeAllAksiMenus();" style="color:#ef4444;"><i class="fa-solid fa-trash"></i> Hapus</button>
                                                </form>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div id="page_bot" class="view-section">
            <div class="page-header" style="border-bottom: none; padding-bottom: 0;">
                <div class="page-title"><i class="fa-solid fa-bars mobile-only" onclick="toggleMobileMenu()" style="cursor:pointer; color:var(--text-muted); margin-right:15px;" role="button" aria-label="Buka menu navigasi"></i> Pengaturan Bot AI</div>
            </div>
            <div class="page-content" style="padding-top: 15px;">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:25px; padding:15px 20px; background:#f8fafc; border-radius:var(--radius-md); border:1px solid var(--border);">
                    <div>
                        <label style="margin:0; font-size:15px;">Aktifkan Asisten AI</label>
                        <div style="font-size:12px; color:var(--text-muted); margin-top:4px;">Bot akan otomatis membalas pesan masuk berdasarkan instruksi.</div>
                    </div>
                    <label class="switch"><input type="checkbox" id="botToggle" <?= $bot_active ?> onchange="toggleBotRealtime(this.checked)"><span class="slider"></span></label>
                </div>

                <form method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="action" value="save_bot">
                    
                    <?php if ($is_admin):
                        // Key yang sudah dipakai admin
                        $admin_keys_row = $pdo->prepare("SELECT api_keys FROM wa_bot_settings WHERE username=?");
                        $admin_keys_row->execute([$current_user]);
                        $admin_keys_str = $admin_keys_row->fetchColumn() ?: '';
                        $admin_keys_arr = array_filter(array_map('trim', explode(',', $admin_keys_str)));
                        // Key bebas (tidak di-assign ke siapapun) + key milik admin sendiri
                        $pool_keys = $pdo->query("SELECT api_key, assigned_to FROM apikey_pool WHERE assigned_to IS NULL OR assigned_to=" . $pdo->quote($current_user) . " ORDER BY id ASC")->fetchAll();
                    ?>
                    <div style="margin-bottom:20px; padding:15px; background:#f0fdf4; border:1px solid #bbf7d0; border-radius:var(--radius-md);">
                        <label style="font-weight:600; color:#166534; display:block; margin-bottom:8px;"><i class="fa-solid fa-key"></i> Pilih API Key yang Digunakan</label>
                        <small style="color:var(--text-muted); display:block; margin-bottom:10px;">Centang key yang ingin digunakan. Key bebas (tidak dipakai user lain) bisa dipilih bebas.</small>
                        <?php if (empty($pool_keys)): ?>
                            <div style="color:#9ca3af; font-size:13px;">Belum ada API key di pool.</div>
                        <?php else: ?>
                        <div style="display:flex; flex-direction:column; gap:6px; max-height:200px; overflow-y:auto; padding:4px;">
                        <?php foreach ($pool_keys as $pk):
                            $checked = in_array($pk['api_key'], $admin_keys_arr) ? 'checked' : '';
                            $is_mine = $pk['assigned_to'] === $current_user;
                        ?>
                            <label style="display:flex; align-items:center; gap:8px; font-size:13px; cursor:pointer; padding:6px 8px; background:#fff; border-radius:6px; border:1px solid #d1fae5;">
                                <input type="checkbox" name="admin_api_keys[]" value="<?= htmlspecialchars($pk['api_key']) ?>" <?= $checked ?> style="width:15px; height:15px;">
                                <span style="font-family:monospace; word-break:break-all;"><?= htmlspecialchars(substr($pk['api_key'], 0, 30)) ?>...</span>
                                <?php if ($is_mine): ?><span style="font-size:11px; background:#dcfce7; color:#166534; border-radius:8px; padding:1px 6px;">milik saya</span><?php endif; ?>
                            </label>
                        <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                    
                    <input type="hidden" name="delay_read" value="2-10">
                    <input type="hidden" name="delay_typing" value="2-5">
                    <div style="margin-top: 15px; text-align: left;">
                        <label style="display:block; margin-bottom:5px;">Instruksi Sistem (System Prompt)</label>
                        <textarea id="bot_system_prompt" name="system_prompt" rows="3" placeholder="Contoh: Kamu adalah asisten AI dari Sapaklien..." style="width: 100%; box-sizing: border-box; padding: 10px; border-radius: var(--radius-sm); border: 1px solid var(--border); font-family: inherit;"><?= htmlspecialchars($bot['system_prompt'] ?? '') ?></textarea>
                    </div>

                                        
                    <label style="margin-top: 15px; display: block; color: var(--primary); font-weight: 600;"><i class="fa-solid fa-file-lines"></i> Upload File Dokumen (.txt, .csv, .xlsx, .docx, .doc)</label>

                    <?php if (!empty($bot['kb_filename'])): ?>
                    <div id="kbCurrentFile" style="display:flex; align-items:center; gap:10px; padding:10px 14px; background:#eff6ff; border:1px solid #bfdbfe; border-radius:var(--radius-sm); margin-bottom:10px;">
                        <i class="fa-solid fa-file-circle-check" style="color:#1877f2;"></i>
                        <span style="flex:1; font-size:13px; color:#1e40af; font-weight:500;"><?= htmlspecialchars($bot['kb_filename']) ?></span>
                        <button type="button" onclick="document.getElementById('kbCurrentFile').style.display='none'; document.getElementById('kbNewFileWrap').style.display='block';" style="background:none; border:none; color:#1877f2; cursor:pointer; font-size:12px; font-weight:600;"><i class="fa-solid fa-pen"></i> Ubah</button>
                        <button type="button" onclick="document.getElementById('delete_kb').value='1'; document.getElementById('kbCurrentFile').style.display='none'; document.getElementById('kbNewFileWrap').style.display='block';" style="background:none; border:none; color:#ef4444; cursor:pointer; font-size:12px; font-weight:600;"><i class="fa-solid fa-trash"></i> Hapus</button>
                    </div>
                    <div id="kbNewFileWrap" style="display:none;">
                    <?php else: ?>
                    <div id="kbNewFileWrap">
                    <?php endif; ?>
                      <div class="file-upload-wrapper">
                        <input type="file" name="kb_file" id="kbFileInput" accept=".txt,.csv,.xlsx,.docx,.doc" class="hidden-input" onchange="document.getElementById('kbFileText').textContent = this.files[0] ? this.files[0].name : 'Tidak ada file'">
                        <label for="kbFileInput" class="custom-file-label" style="border-color:#1877f2; width:100%;">
                          <span class="custom-btn" style="background:#1877f2;">Pilih File</span>
                          <span class="file-text" id="kbFileText">Tidak ada file</span>
                        </label>
                      </div>
                    </div>
                    <input type="hidden" name="delete_kb" id="delete_kb" value="">
                    
                    <button type="submit" class="btn-submit" style="background:#1877f2; width:100%; padding:15px; margin-top:10px; font-size: 15px;"><i class="fa-solid fa-save"></i> Simpan Pengaturan Bot</button>
                </form>

                <!-- ===== PENGECUALIAN PESAN ===== -->
                <h4 style="margin-top:40px; color:var(--text-muted);"><i class="fa-solid fa-ban"></i> Pengecualian Pesan</h4>
                <p style="font-size:13px; color:var(--text-muted); margin-top:4px; margin-bottom:14px;">Jika pesan masuk mengandung kata ini, bot akan <strong>mengabaikan</strong> dan tidak membalas sama sekali.</p>

                <form method="POST" style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:16px;">
                    <input type="hidden" name="action" value="add_ignored_keyword">
                    <input type="text" name="keyword" placeholder="Contoh: pisau, senjata, ..." required
                        style="flex:1; min-width:200px; padding:9px 12px; border:1px solid var(--border); border-radius:var(--radius-sm); font-size:13px;">
                    <button type="submit" class="btn-submit" style="padding:9px 18px; font-size:13px; background:#ef4444; white-space:nowrap;"><i class="fa-solid fa-plus"></i> Tambah</button>
                </form>

                <?php
                $ik_rows = $pdo->prepare("SELECT id, keyword FROM ignored_keywords WHERE username=? ORDER BY id DESC");
                $ik_rows->execute([$current_user]);
                $ik_list = $ik_rows->fetchAll();
                ?>
                <?php if ($ik_list): ?>
                <div style="display:flex; flex-wrap:wrap; gap:8px; margin-bottom:8px;">
                <?php foreach ($ik_list as $ik): ?>
                    <div style="display:flex; align-items:center; gap:6px; padding:5px 12px; background:#fef2f2; border:1px solid #fecaca; border-radius:20px; font-size:13px;">
                        <span><?= htmlspecialchars($ik['keyword']) ?></span>
                        <form method="POST" style="margin:0;">
                            <input type="hidden" name="action" value="delete_ignored_keyword">
                            <input type="hidden" name="ik_id" value="<?= $ik['id'] ?>">
                            <button type="submit" style="background:none; border:none; color:#ef4444; cursor:pointer; padding:0; font-size:12px; line-height:1;">✕</button>
                        </form>
                    </div>
                <?php endforeach; ?>
                </div>
                <?php else: ?>
                    <div style="color:var(--text-muted); font-size:13px; font-style:italic; margin-bottom:8px;">Belum ada pengecualian.</div>
                <?php endif; ?>
                <!-- ================================ -->

                <!-- ===== KEYWORD AUTO-REPLY ===== -->
                <h4 style="margin-top:40px; color:var(--text-muted);"><i class="fa-solid fa-reply"></i> Keyword Auto-Reply</h4>
                <p style="font-size:13px; color:var(--text-muted); margin-top:4px; margin-bottom:14px;">Jika pesan masuk mengandung keyword, bot langsung membalas tanpa menggunakan token AI.</p>

                <form method="POST" style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:16px;">
                    <input type="hidden" name="action" value="add_keyword_reply">
                    <input type="text" name="keyword" placeholder="Keyword (contoh: harga cabai)" required
                        style="flex:1; min-width:160px; padding:9px 12px; border:1px solid var(--border); border-radius:var(--radius-sm); font-size:13px;">
                    <input type="text" name="reply" placeholder="Balasan otomatis" required
                        style="flex:2; min-width:200px; padding:9px 12px; border:1px solid var(--border); border-radius:var(--radius-sm); font-size:13px;">
                    <button type="submit" class="btn-submit" style="padding:9px 18px; font-size:13px; white-space:nowrap;"><i class="fa-solid fa-plus"></i> Tambah</button>
                </form>

                <?php
                $kw_rows = $pdo->prepare("SELECT id, keyword, reply FROM keyword_replies WHERE username=? ORDER BY id DESC");
                $kw_rows->execute([$current_user]);
                $kw_list = $kw_rows->fetchAll();
                ?>
                <?php if ($kw_list): ?>
                <div style="display:flex; flex-direction:column; gap:8px;">
                <?php foreach ($kw_list as $kw): ?>
                    <div style="display:flex; align-items:center; gap:10px; padding:10px 14px; background:#f8fafc; border:1px solid var(--border); border-radius:var(--radius-sm); flex-wrap:wrap;">
                        <span style="flex:1; min-width:120px; font-size:13px; font-weight:600; color:var(--primary);"><?= htmlspecialchars($kw['keyword']) ?></span>
                        <span style="color:var(--text-muted); font-size:12px;">→</span>
                        <span style="flex:2; min-width:150px; font-size:13px;"><?= htmlspecialchars($kw['reply']) ?></span>
                        <form method="POST" onsubmit="return confirm('Hapus keyword ini?')">
                            <input type="hidden" name="action" value="delete_keyword_reply">
                            <input type="hidden" name="kr_id" value="<?= $kw['id'] ?>">
                            <button type="submit" style="background:none; border:none; color:var(--danger); cursor:pointer; font-size:13px;"><i class="fa-solid fa-trash"></i></button>
                        </form>
                    </div>
                <?php endforeach; ?>
                </div>
                <?php else: ?>
                    <div style="color:var(--text-muted); font-size:13px; font-style:italic;">Belum ada keyword. Tambahkan di atas.</div>
                <?php endif; ?>
                <!-- ============================= -->

                <h4 style="margin-top: 40px; color: var(--text-muted);"><i class="fa-solid fa-terminal"></i> Log Aktivitas Bot AI</h4>
                <div id="botLogsContainer" class="broadcast-log" style="height: 200px; display:block; margin-top:10px;">
                    <div style="color:var(--text-muted); font-style:italic;">Memuat log bot...</div>
                </div>
            </div>
        </div>

        <?php if($is_admin): ?>
        <div id="page_anggota" class="view-section">
            <div class="page-header" style="border-bottom: none; padding-bottom: 0;">
                <div class="page-title"><i class="fa-solid fa-bars mobile-only" onclick="toggleMobileMenu()" style="cursor:pointer; color:var(--text-muted); margin-right:15px;" role="button" aria-label="Buka menu navigasi"></i> Manajemen Anggota</div>
            </div>
            <div class="page-content" style="padding-top: 15px;">
                <?php
                // Ambil semua user
                $au_users = $pdo->query("SELECT id, username, email, role, (SELECT COUNT(*) FROM login_logs WHERE login_logs.username = users.username) as login_count FROM users WHERE role='user' ORDER BY id ASC")->fetchAll();
                function au_getWaStatus(string $username, string $email): string {
                    $base = "/var/www/wa-backend/sessions/";
                    if ($username !== '' && is_dir($base . $username)) return 'connected';
                    if ($email !== '' && is_dir($base . $email)) return 'connected';
                    return 'disconnected';
                }
                // Sort: user terhubung WA di atas
                usort($au_users, function($a, $b) {
                    $wa_a = au_getWaStatus($a['username'], $a['email']) === 'connected' ? 0 : 1;
                    $wa_b = au_getWaStatus($b['username'], $b['email']) === 'connected' ? 0 : 1;
                    return $wa_a - $wa_b;
                });
                $au_total = count($au_users);
                $au_connected = count(array_filter($au_users, fn($u) => au_getWaStatus($u['username'], $u['email']) === 'connected'));
                $au_pool_total = (int)$pdo->query("SELECT COUNT(*) FROM apikey_pool")->fetchColumn();
                $au_pool_free  = (int)$pdo->query("SELECT COUNT(*) FROM apikey_pool WHERE assigned_to IS NULL")->fetchColumn();
                $au_pool_used  = $au_pool_total - $au_pool_free;
                ?>

                <!-- Stats -->
                <div style="display:flex; gap:12px; margin-bottom:20px; flex-wrap:wrap;">
                    <div style="flex:1; min-width:120px; background:#f8fafc; border:1px solid var(--border); border-radius:var(--radius-md); padding:14px 16px;">
                        <div style="font-size:24px; font-weight:700;"><?= $au_total ?></div>
                        <div style="font-size:12px; color:var(--text-muted); margin-top:3px;"><i class="fa-solid fa-users"></i> Total Anggota</div>
                    </div>
                    <div style="flex:1; min-width:120px; background:#f8fafc; border:1px solid var(--border); border-radius:var(--radius-md); padding:14px 16px;">
                        <div style="font-size:24px; font-weight:700; color:#22c55e;"><?= $au_connected ?></div>
                        <div style="font-size:12px; color:var(--text-muted); margin-top:3px;"><i class="fa-brands fa-whatsapp"></i> Terhubung WA</div>
                    </div>
                    <div style="flex:1; min-width:120px; background:#f8fafc; border:1px solid var(--border); border-radius:var(--radius-md); padding:14px 16px;">
                        <div style="font-size:24px; font-weight:700; color:var(--danger);"><?= $au_total - $au_connected ?></div>
                        <div style="font-size:12px; color:var(--text-muted); margin-top:3px;"><i class="fa-solid fa-link-slash"></i> Tidak Terhubung</div>
                    </div>
                </div>

                <!-- Panel Pool API Key -->
                <div style="background:#f0fdf4; border:1px solid #bbf7d0; border-radius:var(--radius-md); padding:16px 18px; margin-bottom:20px;">
                    <div style="display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px; margin-bottom:12px;">
                        <div style="font-weight:700; font-size:14px; color:#166534;"><i class="fa-solid fa-key"></i> Pool API Key &nbsp;
                            <span style="font-weight:400; font-size:12px; color:var(--text-muted);">Total: <b><?= $au_pool_total ?></b> &nbsp;|&nbsp; Bebas: <b style="color:#16a34a;"><?= $au_pool_free ?></b> &nbsp;|&nbsp; Terpakai: <b style="color:#dc2626;"><?= $au_pool_used ?></b></span>
                        </div>

                    </div>
                    <div style="display:flex; gap:10px; flex-wrap:wrap; align-items:flex-end;">
                        <form method="POST" enctype="multipart/form-data" style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                            <input type="hidden" name="au_action" value="upload_apikey_pool">
                            <div>
                                <label style="font-size:12px; color:var(--text-muted); display:block; margin-bottom:4px;">Upload file .txt (1 apikey per baris)</label>
                                <input type="file" name="apikey_file" accept=".txt,.csv" required style="font-size:12px; border:1px solid var(--border); border-radius:6px; padding:5px 8px; background:#fff;">
                            </div>
                            <button type="submit" style="background:var(--primary); color:#fff; border:none; padding:8px 14px; border-radius:8px; font-size:12px; font-weight:600; cursor:pointer; align-self:flex-end;"><i class="fa-solid fa-upload"></i> Upload</button>
                        </form>

                    </div>
                </div>

                <!-- Modal Edit Anggota -->
                <div id="auEditModal" class="modal">
                    <div class="modal-content">
                        <h3><i class="fa-solid fa-user-pen" style="color:var(--primary);"></i> Edit Anggota</h3>
                        <form method="POST">
                            <input type="hidden" name="au_action" value="edit">
                            <input type="hidden" name="au_id" id="auEditId">
                            <label>Username</label>
                            <input type="text" name="au_username" id="auEditUsername" required>
                            <label>Email</label>
                            <input type="email" name="au_email" id="auEditEmail" required>
                            <label>Role</label>
                            <select name="au_role" id="auEditRole" style="padding:10px 12px; border:1px solid var(--border); border-radius:var(--radius-sm); font-size:14px; width:100%; margin-bottom:15px;">
                                <option value="user">User</option>
                                <option value="admin">Admin</option>
                            </select>
                            <label>Password Baru <small style="color:var(--text-muted); font-weight:400;">(kosongkan jika tidak diubah)</small></label>
                            <input type="password" name="au_new_password" placeholder="Password baru...">
                            <div class="modal-footer">
                                <button type="button" class="btn-cancel" onclick="document.getElementById('auEditModal').style.display='none'">Batal</button>
                                <button type="submit" class="btn-submit">Simpan</button>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Modal Pengaturan Bot per User -->
                <div id="auBotModal" class="modal">
                    <div class="modal-content">
                        <h3><i class="fa-solid fa-robot" style="color:var(--primary);"></i> Pengaturan Bot AI</h3>
                        <p id="auBotModalDesc" style="font-size:13px; color:var(--text-muted); margin-bottom:15px;"></p>
                        <form method="POST">
                            <input type="hidden" name="au_action" value="save_bot">
                            <input type="hidden" name="au_bot_username" id="auBotUsername">
                            <label>API Base URL</label>
                            <input type="text" name="au_api_url" id="auBotApiUrl" placeholder="https://generativelanguage.googleapis.com/v1beta/openai/chat/completions">
                            <label>Jumlah Kuota API Key</label>
                            <input type="number" name="au_quota" id="auBotQuota" min="0" value="1" placeholder="0">
                            <small style="color:var(--text-muted); display:block; margin-top:-10px; margin-bottom:15px;">Jumlah API Key untuk user ini. Set <b>0</b> untuk melepas semua key.</small>
                            <label>Model AI</label>
                            <input type="text" name="au_model" id="auBotModel" placeholder="gemini-2.5-flash">
                            <div class="modal-footer">
                                <button type="button" class="btn-cancel" onclick="document.getElementById('auBotModal').style.display='none'">Batal</button>
                                <button type="submit" class="btn-submit">Simpan</button>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Tabel -->
                <div class="table-responsive au-desktop-table">
                    <table class="table-contact" style="white-space:normal; min-width:unset;">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>Username</th>
                                <th>Email</th>
                                <th>Role</th>
                                <th>Status WA</th>
                                <th>Kuota Key</th>
                                <th style="text-align:right;">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($au_users as $i => $u):
                            $wa   = au_getWaStatus($u['username'], $u['email']);
                            $role = $u['role'] ?? 'user';
                            $stmt_ubot = $pdo->prepare("SELECT api_url, api_keys, model, is_active FROM wa_bot_settings WHERE username=?");
                            $stmt_ubot->execute([$u['username']]);
                            $ubot = $stmt_ubot->fetch() ?: ['api_url'=>'','api_keys'=>'','model'=>'','is_active'=>0];
                            $u_quota = (int)($u['apikey_quota'] ?? 0);
                            $stmt_ukeys = $pdo->prepare("SELECT COUNT(*) FROM apikey_pool WHERE assigned_to=?");
                            $stmt_ukeys->execute([$u['username']]);
                            $u_key_count = (int)$stmt_ukeys->fetchColumn();
                            $bot_ok = !empty($ubot['api_keys']) && ($ubot['is_active'] ?? 0) == 1;
                            $bot_color = $bot_ok ? '#16a34a' : '#9ca3af';
                            $bot_bg    = $bot_ok ? '#f0fdf4' : '#f3f4f6';
                        ?>
                        <tr>
                            <td style="color:var(--text-muted);"><?= $i + 1 ?></td>
                            <td><strong><?= htmlspecialchars($u['username']) ?></strong></td>
                            <td style="color:var(--text-muted); font-size:13px; word-break:break-all;"><?= htmlspecialchars($u['email']) ?></td>
                            <td>
                                <span style="display:inline-flex; align-items:center; gap:5px; padding:3px 10px; border-radius:20px; font-size:12px; font-weight:600; background:<?= $role==='admin' ? '#eff6ff' : '#f1f5f9' ?>; color:<?= $role==='admin' ? '#1d4ed8' : '#475569' ?>;">
                                    <i class="fa-solid fa-<?= $role==='admin' ? 'shield-halved' : 'user' ?>"></i> <?= ucfirst($role) ?>
                                </span>
                            </td>
                            <td>
                                <span style="display:inline-flex; align-items:center; gap:5px; padding:3px 10px; border-radius:20px; font-size:12px; font-weight:600; background:<?= $wa==='connected' ? '#f0fdf4' : '#fef2f2' ?>; color:<?= $wa==='connected' ? '#166534' : '#991b1b' ?>;">
                                    <i class="fa-solid fa-circle" style="font-size:7px;"></i> <?= $wa==='connected' ? 'Terhubung' : 'Tidak Terhubung' ?>
                                </span>
                            </td>
                            <td>
                                <span style="font-size:13px; font-weight:600; color:var(--primary);"><?= $u_key_count ?></span>
                                <span style="font-size:12px; color:var(--text-muted);">/ <?= $u_quota ?></span>
                            </td>
                            <td style="text-align:right; white-space:nowrap;">
                                <button onclick="auOpenBot('<?= htmlspecialchars($u['username'], ENT_QUOTES) ?>', '<?= htmlspecialchars($ubot['api_url'], ENT_QUOTES) ?>', '<?= $u_quota ?>', '<?= htmlspecialchars($ubot['model'], ENT_QUOTES) ?>')" style="background:<?= $bot_bg ?>; color:<?= $bot_color ?>; border:none; padding:5px 10px; border-radius:8px; font-size:12px; font-weight:600; cursor:pointer; margin-right:4px;"><i class="fa-solid fa-robot"></i> Bot <span style="background:<?= $bot_ok ? '#dcfce7' : '#e5e7eb' ?>; color:<?= $bot_color ?>; border-radius:10px; padding:1px 6px; font-size:11px;"><?= $u_key_count ?>/<?= $u_quota ?></span></button>
                                <button onclick="auOpenEdit(<?= $u['id'] ?>, '<?= htmlspecialchars($u['username'], ENT_QUOTES) ?>', '<?= htmlspecialchars($u['email'], ENT_QUOTES) ?>', '<?= $role ?>')" style="background:#fef3c7; color:#92400e; border:none; padding:5px 10px; border-radius:8px; font-size:12px; font-weight:600; cursor:pointer; margin-right:4px;"><i class="fa-solid fa-pen"></i> Edit</button>
                                <button onclick="auConfirmResetWA('<?= htmlspecialchars($u['username'], ENT_QUOTES) ?>')" style="background:#fff7ed; color:#c2410c; border:none; padding:5px 10px; border-radius:8px; font-size:12px; font-weight:600; cursor:pointer; margin-right:4px;"><i class="fa-solid fa-rotate-right"></i> Reset WA</button>
                                <form method="POST" style="display:inline;" id="auDeleteForm_<?= $u['id'] ?>">
                                    <input type="hidden" name="au_action" value="delete">
                                    <input type="hidden" name="au_id" value="<?= $u['id'] ?>">
                                    <button type="button" onclick="auConfirmDelete('auDeleteForm_<?= $u['id'] ?>')" style="background:#fef2f2; color:#ef4444; border:none; padding:5px 10px; border-radius:8px; font-size:12px; font-weight:600; cursor:pointer;"><i class="fa-solid fa-trash"></i> Hapus</button>
                                </form>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Card Mobile (tampil di layar kecil) -->
                <div class="au-mobile-cards">
                <?php foreach ($au_users as $i => $u):
                    $wa   = au_getWaStatus($u['username'], $u['email']);
                    $role = $u['role'] ?? 'user';
                    $stmt_ubot2 = $pdo->prepare("SELECT api_url, api_keys, model, is_active FROM wa_bot_settings WHERE username=?");
                    $stmt_ubot2->execute([$u['username']]);
                    $ubot2 = $stmt_ubot2->fetch() ?: ['api_url'=>'','api_keys'=>'','model'=>'','is_active'=>0];
                    $u_quota2 = (int)($u['apikey_quota'] ?? 0);
                    $stmt_ukeys2 = $pdo->prepare("SELECT COUNT(*) FROM apikey_pool WHERE assigned_to=?");
                    $stmt_ukeys2->execute([$u['username']]);
                    $u_key_count2 = (int)$stmt_ukeys2->fetchColumn();
                    $bot_ok2 = !empty($ubot2['api_keys']) && ($ubot2['is_active'] ?? 0) == 1;
                    $bot_color2 = $bot_ok2 ? '#16a34a' : '#9ca3af';
                    $bot_bg2    = $bot_ok2 ? '#f0fdf4' : '#f3f4f6';
                ?>
                <div style="background:#fff; border:1px solid var(--border); border-radius:var(--radius-md); padding:14px 16px; margin-bottom:10px; border-left:3px solid <?= $wa==='connected' ? '#22c55e' : '#ef4444' ?>;">
                    <div style="display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:10px;">
                        <div>
                            <div style="font-weight:700; font-size:15px;"><?= htmlspecialchars($u['username']) ?></div>
                            <div style="font-size:12px; color:var(--text-muted); margin-top:2px;"><?= htmlspecialchars($u['email']) ?></div>
                        </div>
                        <span style="display:inline-flex; align-items:center; gap:4px; padding:3px 9px; border-radius:20px; font-size:11px; font-weight:600; background:<?= $wa==='connected' ? '#f0fdf4' : '#fef2f2' ?>; color:<?= $wa==='connected' ? '#166534' : '#991b1b' ?>; white-space:nowrap;">
                            <i class="fa-solid fa-circle" style="font-size:6px;"></i> <?= $wa==='connected' ? 'Terhubung' : 'Terputus' ?>
                        </span>
                    </div>
                    <div style="display:flex; gap:6px; flex-wrap:wrap;">
                        <button onclick="auOpenBot('<?= htmlspecialchars($u['username'], ENT_QUOTES) ?>', '<?= htmlspecialchars($ubot2['api_url'], ENT_QUOTES) ?>', '<?= $u_quota2 ?>', '<?= htmlspecialchars($ubot2['model'], ENT_QUOTES) ?>')" style="background:<?= $bot_bg2 ?>; color:<?= $bot_color2 ?>; border:none; padding:6px 12px; border-radius:8px; font-size:12px; font-weight:600; cursor:pointer;"><i class="fa-solid fa-robot"></i> Bot <span style="background:<?= $bot_ok2 ? '#dcfce7' : '#e5e7eb' ?>; color:<?= $bot_color2 ?>; border-radius:10px; padding:1px 6px; font-size:11px;"><?= $u_key_count2 ?>/<?= $u_quota2 ?></span></button>
                        <button onclick="auOpenEdit(<?= $u['id'] ?>, '<?= htmlspecialchars($u['username'], ENT_QUOTES) ?>', '<?= htmlspecialchars($u['email'], ENT_QUOTES) ?>', '<?= $role ?>')" style="background:#fef3c7; color:#92400e; border:none; padding:6px 12px; border-radius:8px; font-size:12px; font-weight:600; cursor:pointer;"><i class="fa-solid fa-pen"></i> Edit</button>
                        <button onclick="auConfirmResetWA('<?= htmlspecialchars($u['username'], ENT_QUOTES) ?>')" style="background:#fff7ed; color:#c2410c; border:none; padding:6px 12px; border-radius:8px; font-size:12px; font-weight:600; cursor:pointer;"><i class="fa-solid fa-rotate-right"></i> Reset WA</button>
                        <form method="POST" style="display:inline;" id="auDeleteFormM_<?= $u['id'] ?>">
                            <input type="hidden" name="au_action" value="delete">
                            <input type="hidden" name="au_id" value="<?= $u['id'] ?>">
                            <button type="button" onclick="auConfirmDelete('auDeleteFormM_<?= $u['id'] ?>')" style="background:#fef2f2; color:#ef4444; border:none; padding:6px 12px; border-radius:8px; font-size:12px; font-weight:600; cursor:pointer;"><i class="fa-solid fa-trash"></i> Hapus</button>
                        </form>
                    </div>
                </div>
                <?php endforeach; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- Blacklist Page -->
        <div id="page_blacklist" class="view-section">
            <div class="page-header" style="border-bottom:none;padding-bottom:0;">
                <div class="page-title"><i class="fa-solid fa-bars mobile-only" onclick="toggleMobileMenu()" style="cursor:pointer;color:var(--text-muted);margin-right:15px;" role="button" aria-label="Buka menu navigasi"></i> Blacklist</div>
            </div>
            <div class="page-content" style="padding-top:15px;">
                <div style="background:var(--surface);border:1px solid var(--border);border-radius:var(--radius-md);padding:20px;margin-bottom:20px;">
                    <h4 style="margin:0 0 14px;font-size:14px;"><i class="fa-solid fa-plus" style="color:var(--primary);"></i> Tambah Nomor</h4>
                    <div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:10px;">
                        <input type="text" id="bl_number" placeholder="Nomor (misal: 628123456789)" style="flex:2;min-width:160px;padding:9px 12px;border:1px solid var(--border);border-radius:var(--radius-sm);font-size:13px;background:var(--surface);color:var(--text-main);">
                        <input type="text" id="bl_reason" placeholder="Alasan (opsional)" style="flex:2;min-width:160px;padding:9px 12px;border:1px solid var(--border);border-radius:var(--radius-sm);font-size:13px;background:var(--surface);color:var(--text-main);">
                    </div>
                    <button onclick="blSave()" style="background:#ef4444;color:white;border:none;border-radius:var(--radius-sm);padding:9px 20px;font-size:13px;font-weight:600;cursor:pointer;"><i class="fa-solid fa-ban"></i> Tambah ke Blacklist</button>
                </div>
                <div style="background:var(--surface);border:1px solid var(--border);border-radius:var(--radius-md);padding:20px;">
                    <h4 style="margin:0 0 14px;font-size:14px;"><i class="fa-solid fa-list" style="color:var(--primary);"></i> Daftar Blacklist</h4>
                    <div id="blList"><div style="color:var(--text-muted);font-size:13px;">Memuat...</div></div>
                </div>
            </div>
        </div>


        <!-- Internal Chat Page -->
        <div id="page_internal_chat" class="view-section" style="display:none; padding:0; height:100%;">
            <?php if(!$is_admin): ?>
            <!-- User: direct chat with admin -->
            <div style="display:flex; flex-direction:column; height:100%; overflow:hidden;">
                <div class="chat-header">
                    <div class="chat-header-profile">
                        <i class="fa-solid fa-bars mobile-only" onclick="toggleMobileMenu()" style="font-size:18px; color:var(--text-muted); cursor:pointer; margin-right:15px;" role="button" aria-label="Buka menu navigasi"></i>
                        <div class="chat-item-avatar" style="background:#1877f2; width:40px; height:40px; font-size:16px;"><i class="fa-solid fa-headset"></i></div>
                        <div><div class="chat-header-name">Admin</div><div class="chat-header-role">Support</div></div>
                    </div>
                </div>
                <div class="chat-messages" id="icMessages" style="flex:1; overflow-y:auto;"></div>
                <div class="chat-input-area">
                    <div class="chat-input-wrapper">
                        <input type="text" id="icInput" placeholder="Ketik pesan ke admin..." onkeypress="if(event.key==='Enter') icSend()">
                    </div>
                    <button class="btn-send-main" onclick="icSend()"><i class="fa-solid fa-paper-plane"></i></button>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <!-- Admin internal chat box (rendered into mainContentArea) -->
        <?php if($is_admin): ?>
        <div id="icEmptyState" style="display:none; position:absolute; top:0; left:0; right:0; bottom:0; background:#f8fafc; justify-content:center; align-items:center; z-index:5;">
            <div style="opacity:0.5; text-align:center;">
                <div style="width:120px; height:120px; border-radius:50%; background:#f1f5f9; display:flex; align-items:center; justify-content:center; margin:0 auto 20px; overflow:hidden;">
                    <img src="../logo.png?v=2" style="width:60%; height:60%; object-fit:contain; opacity:0.6;">
                </div>
                <h2 style="font-size:28px; font-weight:800; color:#94a3b8; margin-bottom:10px; letter-spacing:-0.5px;">Sapaklien</h2>
                <p style="font-size:15px; font-weight:500; color:#94a3b8; max-width:400px; margin:0 auto;">Asisten Sapa Klien Otomatis<br><span style="font-size:13px; font-weight:400;">Pilih pesan di sebelah kiri untuk mulai mengelola percakapan.</span></p>
            </div>
        </div>
        <div id="icChatBox" style="display:none; flex-direction:column; position:absolute; top:0; left:0; right:0; bottom:0; overflow:hidden; background:#fff; z-index:10;">
            <div class="chat-header">
                <div class="chat-header-profile">
                    <i class="fa-solid fa-arrow-left mobile-only" onclick="icCloseChat()" style="font-size:18px; cursor:pointer; color:var(--text-muted);"></i>
                    <div class="chat-item-avatar" id="icAdminAvatar" style="background:#1877f2; width:40px; height:40px; font-size:16px;"><i class="fa-solid fa-user"></i></div>
                    <div><div class="chat-header-name" id="icAdminName">-</div><div class="chat-header-role">User</div></div>
                </div>
            </div>
            <div class="chat-messages" id="icMessages" style="flex:1; overflow-y:auto;"></div>
            <div class="chat-input-area">
                <div class="chat-input-wrapper">
                    <input type="text" id="icInput" placeholder="Ketik pesan..." onkeypress="if(event.key==='Enter') icSend()">
                </div>
                <button class="btn-send-main" onclick="icSend()"><i class="fa-solid fa-paper-plane"></i></button>
            </div>
        </div>
        <?php endif; ?>

    </div>
</div>

<div id="pairingModal" class="modal">
    <div class="modal-content" style="text-align:center; width:380px;">
        <h3 style="justify-content:center; margin-bottom:10px;"><i class="fa-brands fa-whatsapp" style="color:#22c55e; font-size:24px;"></i> Tautkan WA</h3>
        
        <div id="pairingStep1">
            <p style="font-size:13px; color:var(--text-muted); margin-bottom:20px;">Masukkan nomor WhatsApp Anda yang aktif untuk menghubungkan perangkat.</p>
            <input type="text" id="pairingPhoneInput" placeholder="Contoh: 628123456789" style="text-align:center; font-size:18px; font-weight:600; letter-spacing:2px;">
            <button class="btn-submit" id="btnGetPairing" style="width:100%; margin-top:15px; padding:14px; background:#0f172a;" onclick="requestPairingCode()">Dapatkan Kode Pairing</button>
        </div>

        <div id="pairingStep2" style="display:none;">
            <div style="background:#f1f5f9; padding:20px; border-radius:12px; margin:20px 0; border:2px dashed var(--primary);">
                <p style="font-size:12px; font-weight:600; margin-bottom:5px; color:var(--text-main);">KODE PAIRING ANDA:</p>
                <div id="pairingCodeDisplay" style="font-size:36px; font-weight:800; letter-spacing:5px; color:var(--primary); font-family:monospace;">-</div>
            </div>
            
            <div style="text-align:left; font-size:12px; color:var(--text-muted); margin-bottom:20px; line-height:1.6;">
                1. Buka WhatsApp di HP Anda.<br>
                2. Buka Menu (titik tiga) > <b>Perangkat Tertaut</b>.<br>
                3. Ketuk <b>Tautkan Perangkat</b> > <b>Tautkan dgn No. Telepon</b>.<br>
                4. Masukkan kode di atas.
            </div>

            <p style="font-size:13px; color:var(--primary); font-weight:600;"><i class="fa-solid fa-spinner fa-spin"></i> Menunggu terhubung...</p>
        </div>

        <div class="modal-footer" style="justify-content:center; border:none; padding-top:0;">
            <button class="btn-cancel" style="width:100%;" onclick="document.getElementById('pairingModal').style.display='none'">Tutup</button>
        </div>
    </div>
</div>

<!-- ===== TELEGRAM PAIRING MODAL ===== -->
<div id="tgPairingModal" class="modal">
    <div class="modal-content" style="text-align:center; width:420px;">
        <h3 style="justify-content:center; margin-bottom:10px;"><i class="fa-brands fa-telegram" style="color:#229ED9; font-size:24px;"></i> Tautkan Akun Telegram</h3>

        <!-- Step 1: Input credentials -->
        <div id="tgPairingStep1">
            <p style="font-size:13px; color:var(--text-muted); margin-bottom:14px; text-align:left;">Dapatkan <b>API ID</b> & <b>API Hash</b> di <a href="https://my.telegram.org" target="_blank" style="color:#229ED9;">my.telegram.org</a> → API Development Tools → buat aplikasi.</p>
            <input type="text" id="tgApiIdInput" placeholder="API ID (contoh: 12345678)" style="margin-bottom:8px;">
            <input type="text" id="tgApiHashInput" placeholder="API Hash (contoh: a1b2c3d4e5f6...)" style="margin-bottom:8px; font-family:monospace;">
            <input type="text" id="tgPhoneInput" placeholder="Nomor Telepon (contoh: +628123456789)" style="margin-bottom:14px;">
            <button class="btn-submit" id="btnConnectTg" style="width:100%; padding:14px; background:#229ED9;" onclick="connectTelegram()">
                <i class="fa-brands fa-telegram"></i> Kirim Kode OTP
            </button>
        </div>

        <!-- Step 2: Input OTP -->
        <div id="tgPairingStep2" style="display:none;">
            <p style="font-size:13px; color:var(--text-muted); margin-bottom:14px;">Kode OTP telah dikirim ke aplikasi Telegram Anda. Masukkan kode tersebut di bawah.</p>
            <input type="text" id="tgOtpInput" placeholder="Kode OTP (contoh: 12345)" style="margin-bottom:8px; text-align:center; font-size:20px; letter-spacing:6px;">
            <button class="btn-submit" id="btnSubmitOtp" style="width:100%; padding:14px; background:#229ED9;" onclick="submitTgOtp()">
                <i class="fa-solid fa-check"></i> Verifikasi
            </button>
        </div>

        <!-- Step 3: 2FA password (jika diperlukan) -->
        <div id="tgPairingStep3" style="display:none;">
            <p style="font-size:13px; color:var(--text-muted); margin-bottom:14px;">Akun ini menggunakan verifikasi dua langkah (2FA). Masukkan password cloud Telegram Anda.</p>
            <input type="password" id="tgPasswordInput" placeholder="Password 2FA" style="margin-bottom:14px;">
            <button class="btn-submit" id="btnSubmit2fa" style="width:100%; padding:14px; background:#229ED9;" onclick="submitTg2fa()">
                <i class="fa-solid fa-lock"></i> Konfirmasi
            </button>
        </div>

        <!-- Step 4: Connected -->
        <div id="tgPairingStep4" style="display:none;">
            <div style="background:#f0f9ff; padding:20px; border-radius:12px; margin:16px 0; border:2px solid #229ED9;">
                <i class="fa-solid fa-circle-check" style="font-size:40px; color:#229ED9; margin-bottom:10px; display:block;"></i>
                <div style="font-size:16px; font-weight:700; color:#0c4a6e;" id="tgConnectedBotName">Akun Terhubung!</div>
                <div style="font-size:13px; color:#0369a1; margin-top:4px;" id="tgConnectedBotUser"></div>
            </div>
            <p style="font-size:13px; color:var(--text-muted);">Akun Telegram Anda sudah aktif. Pesan masuk akan muncul di inbox Telegram.</p>
        </div>

        <div class="modal-footer" style="justify-content:center; border:none; padding-top:0; gap:10px;">
            <button class="btn-cancel" style="flex:1;" onclick="document.getElementById('tgPairingModal').style.display='none'">Tutup</button>
            <button id="tgDisconnectBtn" class="btn-submit" style="flex:1; background:#ef4444; display:none;" onclick="disconnectTelegram()">Putuskan</button>
        </div>
    </div>
</div>

<form id="formDeleteContact" method="POST" style="display:none;">
    <input type="hidden" name="action" value="delete_contact">
    <input type="hidden" name="remote_jid" id="deleteContactJid" value="">
</form>

<div id="contactProfileModal" class="modal">
    <div class="modal-content" style="width: 340px; text-align: center; padding: 30px 20px;">
        <div style="display:flex; justify-content:space-between; margin-bottom:20px; align-items:center;">
            <h3 style="margin:0; font-size:16px; color:var(--text-main);">Info Kontak</h3>
            <i class="fa-solid fa-xmark" style="cursor:pointer; font-size:18px; color:var(--text-muted);" onclick="document.getElementById('contactProfileModal').style.display='none'"></i>
        </div>
        
        <div id="profileModalAvatar" style="margin:0 auto 15px; width:90px; height:90px; border-radius:50%; background-color:var(--primary); background-image:url('<?= $avatarUrl ?>'); background-size:cover; border: 2px solid var(--border);"></div>
        <div id="profileModalName" style="font-size:18px; font-weight:600; color:var(--text-main);">Nama Kontak</div>
        <div id="profileModalJid" style="margin-bottom:25px; font-size:13px; color:var(--text-muted);">JID</div>

        <div style="text-align:left; margin-top:20px; padding-top:20px; border-top:1px solid var(--border);">
            
            <div style="display:flex; align-items:center; gap:15px; margin-bottom:15px;">
                <div style="width:40px; height:40px; border-radius:50%; background:#eff6ff; color:#3b82f6; display:flex; justify-content:center; align-items:center; font-size:20px; flex-shrink:0;">
                    <i class="fa-brands fa-whatsapp"></i>
                </div>
                <div style="flex:1; overflow:hidden;">
                    <div style="font-size:12px; color:var(--text-muted); margin-bottom:2px;">WhatsApp ID</div>
                    <div id="profileModalLid" style="font-size:14px; font-weight:600; color:var(--text-main); word-break:break-all; user-select:all;">-</div>
                </div>
            </div>

            <div id="profileModalRealNumBox" style="display:flex; align-items:center; gap:15px;">
                <div style="width:40px; height:40px; border-radius:50%; background:#f0fdf4; color:#22c55e; display:flex; justify-content:center; align-items:center; font-size:18px; flex-shrink:0;">
                    <i class="fa-solid fa-phone"></i>
                </div>
                <div style="flex:1; overflow:hidden;">
                    <div style="font-size:12px; color:var(--text-muted); margin-bottom:2px;">Nomor WhatsApp Asli</div>
                    <div id="profileModalRealNum" style="font-size:14px; font-weight:600; color:var(--text-main); word-break:break-all; user-select:all;">-</div>
                </div>
            </div>

        </div>
    </div>
</div>

<div id="contactModal" class="modal">
    <div class="modal-content">
        <h3 id="modalTitle">Kontak</h3>
        <form method="POST">
            <input type="hidden" name="action" id="modalAction" value="save_contact">
            <input type="hidden" name="old_remote_jid" id="contactModalOldJid" value="<?= htmlspecialchars($active_jid ?? '') ?>">
            
            <label>Nama Kontak</label>
            <input type="text" name="contact_name" id="field_name" required>
            <label>WhatsApp ID (JID/LID)</label>
            <input type="text" name="remote_jid" id="contactModalJid" required>
            
            <label>Nomor Telepon (Awali dengan 62)</label>
            <input type="text" name="real_number" id="field_number" placeholder="Contoh: 628123456789" required>
            
            <div class="modal-footer">
                <button type="button" class="btn-cancel" onclick="document.getElementById('contactModal').style.display='none'">Batal</button>
                <button type="submit" class="btn-submit">Simpan Kontak</button>
            </div>
        </form>
    </div>
</div>

<div id="profileModal" class="modal">
    <div class="modal-content">
        <h3><i class="fa-solid fa-user-circle" style="color:var(--primary);"></i> Pengaturan Akun</h3>
        <form onsubmit="saveProf(event)">
            <label>Ganti Foto Profil</label>
            <input type="file" id="profImg" accept="image/*" style="margin-bottom:15px;">
            
            <label>Email Akun</label>
            <input type="email" id="accEmail" value="<?= htmlspecialchars($current_email) ?>" placeholder="Email Login Baru..." required>
            
            <label>Sandi Saat Ini (Wajib diisi jika merubah data)</label>
            <div class="input-wrap">
                <input type="password" id="accCurrentPass" placeholder="Sandi saat ini...">
                <i class="fa-solid fa-eye-slash" onclick="togglePasswordVisibility('accCurrentPass', this)"></i>
            </div>
            
            <div style="display:flex; gap:10px;">
                <div style="flex:1;">
                    <label>Sandi Baru</label>
                    <div class="input-wrap">
                        <input type="password" id="accNewPass" placeholder="Opsional">
                        <i class="fa-solid fa-eye-slash" onclick="togglePasswordVisibility('accNewPass', this)"></i>
                    </div>
                </div>
                <div style="flex:1;">
                    <label>Konfirmasi Sandi</label>
                    <div class="input-wrap">
                        <input type="password" id="accConfirmPass" placeholder="Ulangi sandi">
                        <i class="fa-solid fa-eye-slash" onclick="togglePasswordVisibility('accConfirmPass', this)"></i>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-cancel" onclick="document.getElementById('profileModal').style.display='none'">Batal</button>
                <button type="submit" id="btnProf" class="btn-submit">Simpan Perubahan</button>
            </div>
        </form>
    </div>
</div>

<div id="customConfirmModal" class="modal" style="z-index:9999999;"><div class="modal-content" style="text-align:center; width:320px;"><div style="width:60px; height:60px; background:#fef2f2; border-radius:50%; display:flex; justify-content:center; align-items:center; margin:0 auto 15px;"><i id="confirmIcon" class="fa-solid fa-triangle-exclamation" style="font-size:28px; color:#ef4444;"></i></div><h3 id="confirmTitle" style="justify-content:center; margin-bottom:5px;">Konfirmasi</h3><p id="confirmMessage" style="font-size:13px; color:var(--text-muted); margin-bottom:25px;"></p><div style="display:flex; justify-content:center; gap:10px;"><button class="btn-cancel" onclick="document.getElementById('customConfirmModal').style.display='none'">Batal</button><button id="btnConfirmOk" class="btn-submit" style="background:#ef4444;">Ya</button></div></div></div>

<div id="customAlertModal" class="modal" style="z-index:9999999;"><div class="modal-content" style="text-align:center; width:320px;"><div style="width:60px; height:60px; background:#f0fdf4; border-radius:50%; display:flex; justify-content:center; align-items:center; margin:0 auto 15px;" id="alertIconWrap"><i id="alertIcon" class="fa-solid fa-circle-check" style="font-size:28px; color:#22c55e;"></i></div><h3 id="alertTitle" style="justify-content:center; margin-bottom:5px;">Info</h3><p id="alertMessage" style="font-size:13px; color:var(--text-muted); margin-bottom:25px;"></p><button class="btn-submit" style="width:100%;" onclick="document.getElementById('customAlertModal').style.display='none'">OK Mengerti</button></div></div>

<script>
    const AppConfig = {
        currentUser: "<?= htmlspecialchars($current_user) ?>",
        activeJid: "<?= htmlspecialchars($active_jid ?? '') ?>",
        headerName: "<?= htmlspecialchars($header_name ?? '') ?>",
        currentRealNumber: "<?= htmlspecialchars($current_real_number ?? '') ?>",
        formattedJid: "<?= htmlspecialchars(formatJid($active_jid ?? '')) ?>",
        avatarUrl: "<?= $avatarUrl ?>",
        isWaLinked: <?= $is_wa_linked ? 'true' : 'false' ?>,
        appVersion: "<?= md5(filemtime(__FILE__) . filemtime(__DIR__.'/app.js') . filemtime(__DIR__.'/style.css')) ?>"
    };
    function escHtml(s) {
        if (s == null) return '';
        return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }
</script>

<script src="app.js?v=<?= md5(filemtime(__DIR__.'/app.js') . filemtime(__DIR__.'/style.css') . filemtime(__FILE__)) ?>"></script>

<?php if($is_admin): ?>
<script>
function auOpenEdit(id, username, email, role) {
    document.getElementById('auEditId').value = id;
    document.getElementById('auEditUsername').value = username;
    document.getElementById('auEditEmail').value = email;
    document.getElementById('auEditRole').value = role;
    document.getElementById('auEditModal').style.display = 'flex';
}
function auOpenBot(username, apiUrl, quota, model) {
    document.getElementById('auBotUsername').value = username;
    document.getElementById('auBotApiUrl').value = apiUrl;
    document.getElementById('auBotQuota').value = quota;
    document.getElementById('auBotModel').value = model;
    document.getElementById('auBotModalDesc').textContent = 'Mengatur bot untuk: ' + username;
    document.getElementById('auBotModal').style.display = 'flex';
}
function auConfirmDelete(formId) {
    showCustomConfirm('Hapus Anggota?', 'Anggota ini akan dihapus permanen dari sistem.', 'danger', function() {
        document.getElementById(formId).submit();
    });
}
function auConfirmResetWA(username) {
    showCustomConfirm('Reset Koneksi WA?', 'Sesi WhatsApp "' + username + '" akan diputus. User harus scan ulang QR / pairing code.', 'warning', function() {
        fetch('chat.php?ajax=admin_reset_wa', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ userId: username })
        })
        .then(r => r.json())
        .then(data => showCustomAlert(data.success ? 'Berhasil' : 'Gagal', data.success ? 'Koneksi WA ' + username + ' berhasil direset.' : (data.message || 'Gagal reset WA.'), data.success ? 'success' : 'error'))
        .catch(() => showCustomAlert('Gagal', 'Tidak dapat terhubung ke server.', 'error'));
    });
}
</script>
<?php endif; ?>

<?php if(isset($_SESSION['flash_msg'])): ?>
<script>
    window.addEventListener('DOMContentLoaded', () => {
        showCustomAlert("<?= $_SESSION['flash_type'] == 'error' ? 'Peringatan' : 'Berhasil' ?>", "<?= addslashes($_SESSION['flash_msg']) ?>", "<?= $_SESSION['flash_type'] ?>");
    });
</script>
<?php unset($_SESSION['flash_msg']); unset($_SESSION['flash_type']); endif; ?>

<script>
// ===== INTERNAL CHAT =====
const IC_IS_ADMIN = <?= $is_admin ? 'true' : 'false' ?>;
const IC_ME = "<?= htmlspecialchars($current_user) ?>";
const IC_ADMIN_USERNAME = "<?= htmlspecialchars($pdo->query("SELECT username FROM users WHERE role='admin' LIMIT 1")->fetchColumn() ?: '') ?>";
let icPeer = IC_IS_ADMIN ? null : IC_ADMIN_USERNAME, icPollTimer = null;

function icFormatTime(dt) {
    if (!dt) return '';
    const d = new Date(dt.replace(' ', 'T'));
    return d.toLocaleTimeString('id-ID', {hour:'2-digit', minute:'2-digit'});
}

function icRenderMessages(msgs) {
    const box = document.getElementById('icMessages');
    if (!box) return;
    box.innerHTML = msgs.map(m => {
        const mine = m.sender === IC_ME;
        return `<div class="msg-bubble ${mine ? 'msg-out' : 'msg-in'}">
            <div class="msg-text">${m.message.replace(/</g,'&lt;')}</div>
            <div class="msg-time">${icFormatTime(m.created_at)}</div>
        </div>`;
    }).join('');
    box.scrollTop = box.scrollHeight;
}

function icLoadMessages() {
    if (!icPeer) return;
    fetch(`chat.php?action=get_internal_msgs&peer=${encodeURIComponent(icPeer)}`)
        .then(r => r.json()).then(icRenderMessages);
}

function icSend() {
    const inp = document.getElementById('icInput');
    const msg = inp.value.trim();
    if (!msg || !icPeer) return;
    inp.value = '';
    const fd = new FormData();
    fd.append('action', 'send_internal_msg');
    fd.append('receiver', icPeer);
    fd.append('message', msg);
    fetch('chat.php', {method:'POST', body:fd}).then(() => icLoadMessages());
}

function icOpenChat(peer) {
    icPeer = peer;
    clearInterval(icPollTimer);
    if (IC_IS_ADMIN) {
        // Show icChatBox in mainContentArea
        const main = document.getElementById('mainContentArea');
        main.querySelectorAll(':scope > *').forEach(el => el.style.display = '');
        const box = document.getElementById('icChatBox');
        main.appendChild(box);
        box.style.display = 'flex';
        document.getElementById('icAdminName').textContent = peer;
        document.querySelectorAll('#icUserListItems .ic-user-item').forEach(el => {
            el.style.background = el.dataset.user === peer ? '#eff6ff' : '';
        });
        const icEmpty = document.getElementById('icEmptyState');
        if (icEmpty) icEmpty.style.display = 'none';
        // Mobile: hide user list, show chat panel
        if (window.innerWidth <= 768) {
            document.documentElement.setAttribute('data-active-page', 'internal_chat');
            document.getElementById('mainContentArea').style.display = '';
            document.getElementById('mainContentArea').classList.remove('mobile-hidden');
        }
    }
    icLoadMessages();
    icPollTimer = setInterval(icLoadMessages, 3000);
}

function icCloseChat() {
    const box = document.getElementById('icChatBox');
    if (box) box.style.display = 'none';
    const icEmpty = document.getElementById('icEmptyState');
    if (icEmpty && window.innerWidth > 768) icEmpty.style.display = 'flex';
    icPeer = null;
    clearInterval(icPollTimer);
    if (window.innerWidth <= 768) {
        // Set data-active-page="chat" so CSS shows inboxListPanel
        document.documentElement.setAttribute('data-active-page', 'chat');
        // But hide mainContentArea so only user list shows
        document.getElementById('mainContentArea').classList.add('mobile-hidden');
        document.getElementById('mainContentArea').style.display = 'none';
    }
    icPollTimer = setInterval(icLoadUserList, 5000);
}

// Admin: load user list into inboxListPanel
function icLoadUserList() {
    if (!IC_IS_ADMIN) return;
    fetch('chat.php?action=get_internal_users')
        .then(r => r.json()).then(users => {
            const el = document.getElementById('icUserListItems');
            if (!el) return;
            let totalUnread = 0;
            const colors = ['#6366f1','#8b5cf6','#06b6d4','#10b981','#f59e0b','#ef4444'];
            el.innerHTML = users.map(u => {
                totalUnread += u.unread;
                const badge = u.unread > 0 ? `<span class="chat-badge">${u.unread}</span>` : '';
                const preview = u.last_msg ? u.last_msg.substring(0,32) : '<i style="color:var(--text-muted)">Belum ada pesan</i>';
                const color = colors[u.username.charCodeAt(0) % colors.length];
                return `<a class="chat-item ic-user-item" data-user="${u.username}" onclick="icOpenChat('${u.username}')" style="cursor:pointer;">
                    <div class="chat-item-avatar" style="background:${color};">${u.username[0].toUpperCase()}</div>
                    <div class="chat-item-info">
                        <div class="chat-item-top"><span class="chat-item-name">${u.username}</span>${badge}</div>
                        <span class="chat-item-msg">${preview}</span>
                    </div>
                </a>`;
            }).join('') || '<div style="padding:20px;color:var(--text-muted);font-size:13px;text-align:center;">Belum ada user terdaftar</div>';
            ['adminUnreadBadge','mobileAdminUnreadBadge'].forEach(id => {
                const b = document.getElementById(id);
                if (!b) return;
                if (totalUnread > 0) { b.textContent = totalUnread; b.style.display = ''; }
                else b.style.display = 'none';
            });
        });
}

// User: poll unread from admin
function icPollUnreadUser() {
    if (IC_IS_ADMIN) return;
    fetch('chat.php?action=get_internal_unread')
        .then(r => r.json()).then(d => {
            ['userUnreadBadge','mobileUserUnreadBadge'].forEach(id => {
                const b = document.getElementById(id);
                if (!b) return;
                if (d.unread > 0) { b.textContent = d.unread; b.style.display = ''; }
                else b.style.display = 'none';
            });
        });
}

// Hook into switchPage — patch after app.js loaded
let icInboxOrigHTML = null;
window.addEventListener('load', function() {
    const _orig = window.switchPage;
    window.switchPage = function(page) {
        if (IC_IS_ADMIN) {
            const icContainer = document.getElementById('icUserListContainer');
            const inboxHeader = document.querySelector('#inboxListPanel .inbox-header');
            const inboxTabs   = document.querySelector('#inboxListPanel .tabs-inbox');
            const inboxScroll = document.querySelector('#inboxListPanel .chat-list-scroll');
            if (page === 'internal_chat') {
                if (inboxHeader) inboxHeader.style.display = 'none';
                if (inboxTabs)   inboxTabs.style.display   = 'none';
                if (inboxScroll) inboxScroll.style.display = 'none';
                if (icContainer) icContainer.style.display = 'flex';
                _orig('chat');
                document.documentElement.setAttribute('data-active-page', 'internal_chat');
                document.getElementById('chatEmptyState').style.display = 'none';
                document.getElementById('chatBoxState').style.display = 'none';
                const icEmpty = document.getElementById('icEmptyState');
                if (icEmpty) icEmpty.style.display = 'flex';
                // Mobile: show user list (inboxListPanel), hide mainContentArea
                if (window.innerWidth <= 768) {
                    document.documentElement.setAttribute('data-active-page', 'chat');
                    document.getElementById('mainContentArea').classList.add('mobile-hidden');
                    document.getElementById('mainContentArea').style.display = 'none';
                }
                clearInterval(icPollTimer);
                icLoadUserList();
                icPollTimer = setInterval(icLoadUserList, 5000);
                return;
            } else {
                if (inboxHeader) inboxHeader.style.display = '';
                if (inboxTabs)   inboxTabs.style.display   = '';
                if (inboxScroll) inboxScroll.style.display = '';
                if (icContainer) icContainer.style.display = 'none';
                // Hide icChatBox so it doesn't cover other pages
                const box = document.getElementById('icChatBox');
                if (box) box.style.display = 'none';
                const icEmpty = document.getElementById('icEmptyState');
                if (icEmpty) icEmpty.style.display = 'none';
                icPeer = null;
                clearInterval(icPollTimer);
            }
        }
        _orig(page);
        if (!IC_IS_ADMIN && page === 'internal_chat') {
            icPeer = IC_ADMIN_USERNAME;
            icLoadMessages();
            clearInterval(icPollTimer);
            icPollTimer = setInterval(icLoadMessages, 3000);
        } else if (page !== 'internal_chat') {
            clearInterval(icPollTimer);
        }
    };
});

// Poll unread badge every 10s
if (IC_IS_ADMIN) icLoadUserList(); else icPollUnreadUser();
setInterval(() => {
    if (IC_IS_ADMIN) icLoadUserList();
    else icPollUnreadUser();
}, 10000);
</script>

<script>
function toggleAksiMenu(btn) {
    closeAllAksiMenus(btn);
    const menu = btn.nextElementSibling;
    menu.style.display = menu.style.display === 'none' ? 'block' : 'none';
}
function closeAllAksiMenus(except) {
    document.querySelectorAll('.aksi-menu').forEach(m => {
        if (!except || m !== except.nextElementSibling) m.style.display = 'none';
    });
}
document.addEventListener('click', e => {
    if (!e.target.closest('.aksi-dropdown')) closeAllAksiMenus();
});
</script>

<script>
/* ===== BLACKLIST ===== */
function blLoad() {
    fetch('controller.php?ajax=get_blacklist').then(r=>r.json()).then(d=>{
        const el = document.getElementById('blList');
        if (!d.length) { el.innerHTML='<div style="color:var(--text-muted);font-size:13px;">Blacklist kosong.</div>'; return; }
        el.innerHTML = '<div style="overflow-x:auto;"><table style="width:100%;border-collapse:collapse;font-size:13px;">'
            +'<thead><tr style="border-bottom:1px solid var(--border);"><th style="text-align:left;padding:8px 10px;">Nomor</th><th style="text-align:left;padding:8px 10px;">Alasan</th><th style="padding:8px 10px;"></th></tr></thead><tbody>'
            + d.map(b=>`<tr style="border-bottom:1px solid var(--border);">
                <td style="padding:8px 10px;font-weight:600;">${escHtml(b.number)}</td>
                <td style="padding:8px 10px;color:var(--text-muted);">${escHtml(b.reason||'-')}</td>
                <td style="padding:8px 10px;"><button onclick="blDelete(${b.id})" style="background:#fef2f2;color:#ef4444;border:1px solid #fecaca;border-radius:6px;padding:4px 10px;font-size:12px;cursor:pointer;"><i class="fa-solid fa-trash"></i></button></td>
            </tr>`).join('')
            +'</tbody></table></div>';
    });
}
function blSave() {
    const number = document.getElementById('bl_number').value.trim();
    const reason = document.getElementById('bl_reason').value.trim();
    if (!number) { alert('Nomor wajib diisi.'); return; }
    fetch('controller.php?ajax=save_blacklist', {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({number, reason})})
        .then(r=>r.json()).then(d=>{ if(d.ok){ document.getElementById('bl_number').value=''; document.getElementById('bl_reason').value=''; blLoad(); } else alert(d.error||'Gagal'); });
}
function blDelete(id) {
    if (!confirm('Hapus dari blacklist?')) return;
    fetch('controller.php?ajax=delete_blacklist', {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({id})})
        .then(r=>r.json()).then(d=>{ if(d.ok) blLoad(); });
}

<script>
/* ===== STATISTIK ===== */
function stLoad() {
    fetch('controller.php?ajax=get_stats').then(r=>r.json()).then(d=>{
        document.getElementById('st_in').textContent = d.recv_msg ?? '-';
        document.getElementById('st_out').textContent = d.sent_msg ?? '-';
        document.getElementById('st_contacts').textContent = d.contacts ?? '-';
        // CSS bar chart
        const chart = document.getElementById('stChart');
        const labels = d.chart_labels || [];
        const sent = d.chart_sent || [];
        const recv = d.chart_recv || [];
        if (labels.length) {
            const combined = labels.map((label, i) => ({ label, total: (sent[i]||0) + (recv[i]||0) }));
            const max = Math.max(...combined.map(x=>x.total), 1);
            chart.innerHTML = combined.map(x=>{
                const pct = Math.round((x.total/max)*100);
                return `<div style="flex:1;display:flex;flex-direction:column;align-items:center;gap:4px;">
                    <div style="font-size:10px;color:var(--text-muted);">${x.total}</div>
                    <div style="width:100%;background:var(--primary);border-radius:4px 4px 0 0;height:${pct}px;min-height:2px;transition:height .3s;"></div>
                    <div style="font-size:10px;color:var(--text-muted);white-space:nowrap;">${x.label}</div>
                </div>`;
            }).join('');
        }
    });
    fetch('controller.php?ajax=get_bot_logs_db').then(r=>r.json()).then(d=>{
        const el = document.getElementById('stLogTable');
        if (!d.length) { el.innerHTML='<div style="color:var(--text-muted);font-size:13px;">Belum ada log.</div>'; return; }
        el.innerHTML = '<table style="width:100%;border-collapse:collapse;font-size:12px;">'
            +'<thead><tr style="border-bottom:1px solid var(--border);"><th style="text-align:left;padding:6px 8px;">Waktu</th><th style="text-align:left;padding:6px 8px;">Tipe</th><th style="text-align:left;padding:6px 8px;">Pesan</th></tr></thead><tbody>'
            + d.map(l=>`<tr style="border-bottom:1px solid var(--border);">
                <td style="padding:6px 8px;color:var(--text-muted);white-space:nowrap;">${escHtml(l.created_at||l.ts||'')}</td>
                <td style="padding:6px 8px;">${escHtml(l.type||l.event||'')}</td>
                <td style="padding:6px 8px;">${escHtml(l.message||l.msg||'')}</td>
            </tr>`).join('')
            +'</tbody></table>';
    });
}
function stClearLogs() {
    if (!confirm('Hapus semua log bot?')) return;
    fetch('controller.php?ajax=clear_bot_logs', {method:'POST'}).then(r=>r.json()).then(d=>{ if(d.ok) stLoad(); });
}

/* ===== HELPER ===== */
function escHtml(s) {
    if (s == null) return '';
    return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

/* ===== HOOK switchPage to lazy-load ===== */
(function() {
    const _orig = window.switchPage;
    window.switchPage = function(page) {
        _orig && _orig(page);
        if (page === 'blacklist') blLoad();
        else if (page === 'label') lblLoad();
        else if (page === 'statistik') stLoad();
    };
})();
</script>

<script>
// ===== WEB PUSH NOTIFICATION =====
const WA_API = 'http://127.0.0.1:3000';
const CURRENT_USER = <?= json_encode($current_user) ?>;

async function initPushNotification() {
    if (!('serviceWorker' in navigator) || !('PushManager' in window)) return;
    try {
        const reg = await navigator.serviceWorker.register('/sw.js');
        const permResult = await Notification.requestPermission();
        if (permResult !== 'granted') return;

        // Ambil VAPID public key
        const r = await fetch('controller.php?ajax=get_vapid_key');
        const { publicKey } = await r.json();
        if (!publicKey) return;

        const existing = await reg.pushManager.getSubscription();
        if (existing) return; // sudah subscribe

        const sub = await reg.pushManager.subscribe({
            userVisibleOnly: true,
            applicationServerKey: urlBase64ToUint8Array(publicKey)
        });

        await fetch('controller.php?ajax=push_subscribe', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ subscription: sub.toJSON() })
        });
    } catch(e) { console.log('Push init error:', e); }
}

function urlBase64ToUint8Array(base64String) {
    const padding = '='.repeat((4 - base64String.length % 4) % 4);
    const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
    const raw = atob(base64);
    return Uint8Array.from([...raw].map(c => c.charCodeAt(0)));
}

// Jalankan saat halaman siap
document.addEventListener('DOMContentLoaded', () => {
    setTimeout(initPushNotification, 2000);
    if (sessionStorage.getItem('activePlatform') === 'tg') switchPlatform('tg');
    const urlPage = new URLSearchParams(location.search).get('page');
    if (urlPage) switchPage(urlPage);
});
</script>

<script>
// ===== TELEGRAM INTEGRATION =====
let tgActiveChatId = null;
let tgPollTimer = null;
let tgLastPollTime = null;
let tgAttachBase64 = null;
let currentPlatform = 'wa';

function switchPlatform(platform) {
    currentPlatform = platform;
    sessionStorage.setItem('activePlatform', platform);
    const waBtn = document.getElementById('btnSwitchWA');
    const tgBtn = document.getElementById('btnSwitchTG');
    const waInbox = document.getElementById('waInboxContainer');
    const tgInbox = document.getElementById('tgInboxContainer');
    const label = document.getElementById('inboxPlatformLabel');

    if (platform === 'tg') {
        waBtn.style.border = '2px solid #e2e8f0';
        waBtn.style.background = '#f8fafc';
        waBtn.style.color = '#64748b';
        tgBtn.style.border = '2px solid #229ED9';
        tgBtn.style.background = '#f0f9ff';
        tgBtn.style.color = '#0369a1';
        waInbox.style.display = 'none';
        tgInbox.style.display = 'flex';
        label.textContent = 'Telegram';
        // Gunakan page chat biasa agar navbar Chat tetap highlight
        switchPage('chat');
        // Sembunyikan WA states, tampilkan TG states
        document.getElementById('chatEmptyState').style.display = 'none';
        document.getElementById('chatBoxState').style.display = 'none';
        document.getElementById('tgChatEmptyState').style.display = 'none';
        document.getElementById('tgChatBoxState').style.display = 'none';
        tgInit();
    } else {
        tgBtn.style.border = '2px solid #e2e8f0';
        tgBtn.style.background = '#f8fafc';
        tgBtn.style.color = '#64748b';
        waBtn.style.border = '2px solid #22c55e';
        waBtn.style.background = '#f0fdf4';
        waBtn.style.color = '#166534';
        waInbox.style.display = 'block';
        tgInbox.style.display = 'none';
        label.textContent = 'Inbox';
        // Sembunyikan TG states, tampilkan WA states
        document.getElementById('tgChatEmptyState').style.display = 'none';
        document.getElementById('tgChatBoxState').style.display = 'none';
        document.getElementById('chatEmptyState').style.display = 'flex';
        document.getElementById('chatBoxState').style.display = 'none';
        switchPage('chat');
        stopTgPoll();
    }
}

async function tgInit() {
    document.getElementById('tgChatEmptyState').style.display = 'none';
    document.getElementById('tgChatBoxState').style.display = 'none';
    const r = await fetch('controller.php?ajax=tg_status');
    const d = await r.json();
    const connectBtn = document.querySelector('#tgChatEmptyState button[onclick="openTgPairing()"]');
    if (d.connected) {
        if (connectBtn) connectBtn.style.display = 'none';
        
        document.getElementById('tgEmptyMsg').textContent = 'Pilih percakapan di sebelah kiri atau tunggu pesan masuk.';
        await tgShowInbox();
        startTgPoll();
        document.getElementById('tgChatEmptyState').style.display = 'flex';
    } else {
        if (connectBtn) connectBtn.style.display = '';
        
        document.getElementById('tgEmptyMsg').textContent = 'Hubungkan bot Telegram untuk mulai menerima pesan.';
        document.getElementById('tgChatEmptyState').style.display = 'flex';
    }
}

async function tgShowInbox(silent = false) {
    const list = document.getElementById('tgChatList');
    if (!silent) list.innerHTML = '<div style="padding:20px; text-align:center; color:var(--text-muted); font-size:13px;"><i class="fa-solid fa-spinner fa-spin"></i> Memuat...</div>';
    try {
        const r = await fetch('controller.php?ajax=tg_chats');
        const d = await r.json();
        if (!d.success || !d.chats || d.chats.length === 0) {
            list.innerHTML = '<div style="padding:20px; text-align:center; color:var(--text-muted); font-size:13px;"><i class="fa-brands fa-telegram" style="font-size:32px; color:#229ED9; margin-bottom:10px; display:block;"></i>Belum ada pesan masuk.<br><small>Kirim pesan ke bot Anda di Telegram.</small></div>';
            return;
        }
        list.innerHTML = d.chats.map(c => {
            const name = escHtml(c.contact_name || String(c.chat_id));
            const preview = c.last_msg ? escHtml(c.last_msg.substring(0, 35)) : '';
            const badge = c.unread > 0 ? `<span class="chat-badge">${c.unread}</span>` : '';
            const active = String(c.chat_id) === String(tgActiveChatId) ? 'active' : '';
            const initials = name.charAt(0).toUpperCase();
            const colors = ['#229ED9','#8b5cf6','#10b981','#f59e0b','#ef4444'];
            const color = colors[Math.abs(c.chat_id % colors.length)];
            return `<a href="javascript:void(0)" onclick="tgOpenChat(${c.chat_id}, '${name.replace(/'/g,"\\'")}', '${color}')" class="chat-item ${active}">
                <div class="chat-item-avatar" style="background:${color}; color:white; display:flex; align-items:center; justify-content:center; font-weight:700;">${initials}</div>
                <div class="chat-item-info">
                    <div class="chat-item-top"><span class="chat-item-name">${name}</span>${badge}</div>
                    <span class="chat-item-msg">${preview}</span>
                </div>
            </a>`;
        }).join('');
    } catch(e) {
        list.innerHTML = '<div style="padding:20px; text-align:center; color:#ef4444; font-size:13px;">Gagal memuat pesan: ' + e.message + '</div>';
    }
}

async function tgOpenChat(chatId, name, color) {
    tgActiveChatId = chatId;
    document.getElementById('tgChatEmptyState').style.display = 'none';
    document.getElementById('tgChatBoxState').style.display = 'flex';
    document.getElementById('tgChatHeaderName').textContent = name;
    const avatar = document.getElementById('tgChatHeaderAvatar');
    avatar.style.background = color || '#229ED9';
    avatar.innerHTML = name.charAt(0).toUpperCase();
    avatar.style.display = 'flex';
    avatar.style.alignItems = 'center';
    avatar.style.justifyContent = 'center';
    avatar.style.color = 'white';
    avatar.style.fontWeight = '700';
    // Mobile: show chat panel
    document.getElementById('inboxListPanel').classList.add('mobile-hidden');
    document.getElementById('mainContentArea').classList.remove('mobile-hidden');
    await tgLoadMessages(chatId);
    tgShowInbox(); // refresh unread
}

async function tgLoadMessages(chatId) {
    if (!chatId) return;
    const r = await fetch(`controller.php?ajax=tg_messages&chat_id=${encodeURIComponent(chatId)}`);
    const d = await r.json();
    const container = document.getElementById('tgMessageContainer');
    if (!d.success || !d.messages || d.messages.length === 0) {
        container.innerHTML = '<div style="text-align:center; padding:30px; color:var(--text-muted); font-size:13px;">Belum ada pesan.</div>';
        return;
    }
    // Simpan posisi scroll sebelum rebuild
    const prevScrollTop = container.scrollTop;
    const prevScrollHeight = container.scrollHeight;
    const wasNearBottom = prevScrollHeight - prevScrollTop - container.clientHeight < 120;
    let html = '';
    let lastDate = '';
    d.messages.forEach(msg => {
        const isMe = msg.from_me == 1;
        const cls = isMe ? 'out' : 'in';
        const time = new Date(msg.timestamp).toLocaleTimeString('id-ID', {hour:'2-digit', minute:'2-digit'});
        const msgDate = new Date(msg.timestamp).toLocaleDateString('id-ID', {day:'numeric', month:'long'});
        if (msgDate !== lastDate) {
            html += `<div class="msg-date-divider"><span>${msgDate}</span></div>`;
            lastDate = msgDate;
        }
        let text = escHtml(msg.message_text || '');
        if (text.startsWith('[IMAGE:')) {
            const end = text.indexOf(']');
            const imgPath = text.substring(7, end);
            const cap = text.substring(end + 1).trim();
            text = `<img src="${imgPath}" class="chat-img" loading="lazy" onclick="window.open(this.src)" style="max-width:200px; border-radius:8px; cursor:pointer;">${cap ? `<div style="margin-top:4px;">${cap}</div>` : ''}`;
        }
        const tick = isMe ? '<i class="fa-solid fa-check-double" style="color:#229ED9; font-size:11px; margin-left:6px;"></i>' : '';
        const initials = isMe ? CURRENT_USER.charAt(0).toUpperCase() : (document.getElementById('tgChatHeaderName').textContent.charAt(0).toUpperCase());
        const avatarColor = isMe ? 'var(--primary)' : '#229ED9';
        const avatarHtml = `<div class="msg-avatar" style="background:${avatarColor}; color:white; display:flex; align-items:center; justify-content:center; font-weight:700; font-size:13px;">${initials}</div>`;
        html += `<div class="msg-wrapper ${cls}">${avatarHtml}<div class="msg-content"><div class="msg-bubble">${text}</div><div class="msg-time-inline">${time}${tick}</div></div></div>`;
    });
    container.innerHTML = html;
    if (wasNearBottom) {
        container.scrollTop = container.scrollHeight;
    } else {
        // Pertahankan posisi relatif scroll
        container.scrollTop = prevScrollTop + (container.scrollHeight - prevScrollHeight);
    }
    tgLastPollTime = new Date().toISOString().slice(0, 19).replace('T', ' ');
}

async function tgSendMessage() {
    const input = document.getElementById('tgMsgInput');
    const text = input.value.trim();
    if (!tgActiveChatId || (!text && !tgAttachBase64)) return;
    input.value = '';
    const body = { chatId: tgActiveChatId, text, image: tgAttachBase64 || '' };
    tgAttachBase64 = null;
    document.getElementById('tgAttachPreviewWrap').style.display = 'none';
    const r = await fetch('controller.php?ajax=tg_send', { method: 'POST', headers: {'Content-Type':'application/json'}, body: JSON.stringify(body) });
    const d = await r.json();
    if (d.success) tgLoadMessages(tgActiveChatId);
}

function tgPreviewAttachment(input) {
    if (!input.files[0]) return;
    const reader = new FileReader();
    reader.onload = e => {
        tgAttachBase64 = e.target.result;
        document.getElementById('tgAttachPreviewImg').src = e.target.result;
        document.getElementById('tgAttachPreviewWrap').style.display = 'flex';
    };
    reader.readAsDataURL(input.files[0]);
}

function tgRemoveAttachment() {
    tgAttachBase64 = null;
    document.getElementById('tgAttachPreviewWrap').style.display = 'none';
    document.getElementById('tgMsgImageAttach').value = '';
}

function closeTgChat() {
    tgActiveChatId = null;
    document.getElementById('tgChatEmptyState').style.display = 'flex';
    document.getElementById('tgChatBoxState').style.display = 'none';
    document.getElementById('inboxListPanel').classList.remove('mobile-hidden');
    document.getElementById('mainContentArea').classList.add('mobile-hidden');
}

function startTgPoll() {
    stopTgPoll();
    tgPollTimer = setInterval(async () => {
        if (currentPlatform !== 'tg') return;
        const since = tgLastPollTime || '';
        const url = `controller.php?ajax=tg_poll${tgActiveChatId ? '&chat_id='+tgActiveChatId : ''}&since=${encodeURIComponent(since)}`;
        const r = await fetch(url);
        const d = await r.json();
        if (d.success && d.messages && d.messages.length > 0) {
            tgLastPollTime = d.messages[d.messages.length - 1].timestamp;
            if (tgActiveChatId) tgLoadMessages(tgActiveChatId);
            tgShowInbox(true);
        }
    }, 3000);
}

function stopTgPoll() {
    if (tgPollTimer) { clearInterval(tgPollTimer); tgPollTimer = null; }
}

function openTgPairing() {
    document.getElementById('tgPairingModal').style.display = 'flex';
    ['tgPairingStep1','tgPairingStep2','tgPairingStep3','tgPairingStep4'].forEach((id,i) => {
        document.getElementById(id).style.display = i === 0 ? 'block' : 'none';
    });
    document.getElementById('tgDisconnectBtn').style.display = 'none';
    fetch('controller.php?ajax=tg_status').then(r=>r.json()).then(d => {
        if (d.connected) {
            showTgStep(4, d.displayName, d.phone);
            document.getElementById('tgDisconnectBtn').style.display = 'block';
        }
    });
}

function showTgStep(step, name, phone) {
    ['tgPairingStep1','tgPairingStep2','tgPairingStep3','tgPairingStep4'].forEach((id,i) => {
        document.getElementById(id).style.display = (i+1 === step) ? 'block' : 'none';
    });
    if (step === 4) {
        document.getElementById('tgConnectedBotName').textContent = name || 'Akun Terhubung!';
        document.getElementById('tgConnectedBotUser').textContent = phone ? '+' + phone.replace(/^\+/,'') : '';
        setTimeout(() => { document.getElementById('tgPairingModal').style.display = 'none'; }, 1500);
    }
}

async function connectTelegram() {
    const apiId = document.getElementById('tgApiIdInput').value.trim();
    const apiHash = document.getElementById('tgApiHashInput').value.trim();
    const phone = document.getElementById('tgPhoneInput').value.trim();
    if (!apiId || !apiHash || !phone) { alert('Isi semua kolom terlebih dahulu'); return; }
    const btn = document.getElementById('btnConnectTg');
    btn.disabled = true;
    let dots = 0;
    const loadingInterval = setInterval(() => {
        dots = (dots + 1) % 4;
        btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Menghubungkan ke Telegram' + '.'.repeat(dots);
    }, 600);
    try {
        const r = await fetch('controller.php?ajax=tg_connect', { method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify({apiId, apiHash, phone}) });
        const d = await r.json();
        clearInterval(loadingInterval);
        btn.disabled = false; btn.innerHTML = '<i class="fa-brands fa-telegram"></i> Kirim Kode OTP';
        if (d.success) {
            showTgStep(2);
        } else {
            alert('Gagal: ' + (d.message || 'Periksa kembali API ID, API Hash, dan nomor telepon'));
        }
    } catch(e) {
        clearInterval(loadingInterval);
        btn.disabled = false; btn.innerHTML = '<i class="fa-brands fa-telegram"></i> Kirim Kode OTP';
        alert('Gagal: Koneksi timeout. Coba lagi.');
    }
}

async function submitTgOtp() {
    const code = document.getElementById('tgOtpInput').value.trim();
    if (!code) { alert('Masukkan kode OTP'); return; }
    const btn = document.getElementById('btnSubmitOtp');
    btn.disabled = true; btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Memverifikasi...';
    const r = await fetch('controller.php?ajax=tg_submit_otp', { method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify({code}) });
    const d = await r.json();
    btn.disabled = false; btn.innerHTML = '<i class="fa-solid fa-check"></i> Verifikasi';
    if (d.success) {
        document.getElementById('tgDisconnectBtn').style.display = 'block';
        showTgStep(4, d.displayName, d.phone);
        switchPlatform('tg');
    } else if (d.status === 'need_2fa') {
        showTgStep(3);
    } else {
        alert('Gagal: ' + (d.message || 'Kode OTP tidak valid'));
    }
}

async function submitTg2fa() {
    const password = document.getElementById('tgPasswordInput').value;
    if (!password) { alert('Masukkan password 2FA'); return; }
    const btn = document.getElementById('btnSubmit2fa');
    btn.disabled = true; btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Memverifikasi...';
    const r = await fetch('controller.php?ajax=tg_submit_2fa', { method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify({password}) });
    const d = await r.json();
    btn.disabled = false; btn.innerHTML = '<i class="fa-solid fa-lock"></i> Konfirmasi';
    if (d.success) {
        document.getElementById('tgDisconnectBtn').style.display = 'block';
        showTgStep(4, d.displayName, d.phone);
        switchPlatform('tg');
    } else {
        alert('Gagal: ' + (d.message || 'Password salah'));
    }
}

async function disconnectTelegram() {
    if (!confirm('Putuskan koneksi Telegram?')) return;
    await fetch('controller.php?ajax=tg_disconnect', { method:'POST', headers:{'Content-Type':'application/json'}, body:'{}' });
    document.getElementById('tgPairingModal').style.display = 'none';
    stopTgPoll();
    tgActiveChatId = null;
    document.getElementById('tgChatEmptyState').style.display = 'flex';
    document.getElementById('tgChatBoxState').style.display = 'none';
    document.getElementById('tgChatList').innerHTML = '<div style="padding:20px; text-align:center; color:var(--text-muted); font-size:13px;"><i class="fa-brands fa-telegram" style="font-size:32px; color:#229ED9; margin-bottom:10px; display:block;"></i><span>Belum terhubung.</span></div>';
    
}

function filterInboxSearch(q) {
    if (currentPlatform === 'tg') {
        document.querySelectorAll('#tgChatList .chat-item').forEach(el => {
            el.style.display = el.querySelector('.chat-item-name')?.textContent.toLowerCase().includes(q.toLowerCase()) ? '' : 'none';
        });
    } else {
        document.querySelectorAll('#listSaved .chat-item, #listUnsaved .chat-item').forEach(el => {
            el.style.display = el.querySelector('.chat-item-name')?.textContent.toLowerCase().includes(q.toLowerCase()) ? '' : 'none';
        });
    }
}
</script>

</body>
</html>
