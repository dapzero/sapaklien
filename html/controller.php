<?php
// === FILE: controller.php ===
if (!isset($pdo)) {
    require_once __DIR__ . '/db.php';
}
if (!isset($current_user)) {
    if (session_status() === PHP_SESSION_NONE) session_start();
    if (empty($_SESSION['username'])) {
        echo json_encode(['success' => false, 'message' => 'Unauthorized']);
        exit;
    }
    $current_user = $_SESSION['username'];
}

/**
 * Kompres dan simpan gambar dari binary data.
 * Resize ke max 1200px, kualitas JPEG 75%.
 */
function compressAndSaveImage(string $binaryData, string $destPath, int $maxDim = 1200, int $quality = 75): bool {
    $src = @imagecreatefromstring($binaryData);
    if (!$src) return (bool) file_put_contents($destPath, $binaryData);
    $w = imagesx($src); $h = imagesy($src);
    if ($w > $maxDim || $h > $maxDim) {
        $ratio = $w > $h ? $maxDim / $w : $maxDim / $h;
        $nw = (int)($w * $ratio); $nh = (int)($h * $ratio);
        $dst = imagecreatetruecolor($nw, $nh);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($src); $src = $dst;
    }
    $result = imagejpeg($src, $destPath, $quality);
    imagedestroy($src);
    return $result;
}

try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS wa_bot_settings (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(255),
        is_active TINYINT(1) DEFAULT 0,
        api_keys TEXT,
        api_url VARCHAR(255) DEFAULT 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions',
        system_prompt TEXT,
        knowledge_base TEXT,
        model VARCHAR(255),
        delay_read VARCHAR(50),
        delay_typing VARCHAR(50)
    )");
    
    $colCheck = $pdo->query("SHOW COLUMNS FROM wa_bot_settings LIKE 'api_url'");
    if ($colCheck->rowCount() == 0) {
        $pdo->exec("ALTER TABLE wa_bot_settings ADD COLUMN api_url VARCHAR(255) DEFAULT 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions'");
    }
    $colKbFile = $pdo->query("SHOW COLUMNS FROM wa_bot_settings LIKE 'kb_filename'");
    if ($colKbFile->rowCount() == 0) {
        $pdo->exec("ALTER TABLE wa_bot_settings ADD COLUMN kb_filename VARCHAR(255) DEFAULT NULL");
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS internal_messages (
        id INT AUTO_INCREMENT PRIMARY KEY,
        sender VARCHAR(255) NOT NULL,
        receiver VARCHAR(255) NOT NULL,
        message TEXT NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        is_read TINYINT(1) DEFAULT 0
    )");


    $pdo->exec("CREATE TABLE IF NOT EXISTS blacklist_numbers (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(255) NOT NULL,
        phone_number VARCHAR(50) NOT NULL,
        reason VARCHAR(255) DEFAULT '',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_user_phone (username, phone_number)
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS contact_labels (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(255) NOT NULL,
        label_name VARCHAR(100) NOT NULL,
        color VARCHAR(20) DEFAULT '#6366f1',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS contact_label_map (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(255) NOT NULL,
        remote_jid VARCHAR(255) NOT NULL,
        label_id INT NOT NULL,
        UNIQUE KEY uniq_map (username, remote_jid, label_id)
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS message_templates (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(255) NOT NULL,
        title VARCHAR(255) NOT NULL,
        content TEXT NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS bot_activity_logs (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(255) NOT NULL,
        log_type VARCHAR(20) DEFAULT 'info',
        message TEXT NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_user_time (username, created_at)
    )");

    // ===== TELEGRAM TABLES =====
    $pdo->exec("CREATE TABLE IF NOT EXISTS tg_sessions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(255) NOT NULL UNIQUE,
        bot_token VARCHAR(500) NOT NULL,
        bot_username VARCHAR(255) DEFAULT '',
        bot_name VARCHAR(255) DEFAULT '',
        is_connected TINYINT(1) DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS tg_messages (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(255) NOT NULL,
        chat_id BIGINT NOT NULL,
        from_me TINYINT(1) DEFAULT 0,
        message_text TEXT,
        message_type VARCHAR(20) DEFAULT 'text',
        file_path VARCHAR(500) DEFAULT NULL,
        tg_message_id BIGINT DEFAULT NULL,
        is_read TINYINT(1) DEFAULT 0,
        timestamp DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_user_chat (username, chat_id),
        INDEX idx_user_time (username, timestamp)
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS tg_contacts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(255) NOT NULL,
        chat_id BIGINT NOT NULL,
        contact_name VARCHAR(255) DEFAULT '',
        tg_username VARCHAR(255) DEFAULT '',
        is_group TINYINT(1) DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_user_chat (username, chat_id)
    )");

    // Pastikan kolom apikey_quota ada di tabel users (default 1)
    $colQuota = $pdo->query("SHOW COLUMNS FROM users LIKE 'apikey_quota'");
    if ($colQuota->rowCount() == 0) {
        $pdo->exec("ALTER TABLE users ADD COLUMN apikey_quota INT DEFAULT 1");
    }

    // Kolom plan & monetisasi
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'plan'")->rowCount() == 0)
        $pdo->exec("ALTER TABLE users ADD COLUMN plan VARCHAR(20) DEFAULT 'free'");
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'plan_expires_at'")->rowCount() == 0)
        $pdo->exec("ALTER TABLE users ADD COLUMN plan_expires_at DATETIME DEFAULT NULL");
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'broadcast_quota'")->rowCount() == 0)
        $pdo->exec("ALTER TABLE users ADD COLUMN broadcast_quota INT DEFAULT 50");
    
    // ========================================================
    // FIX: SAPU JAGAT - LID ADALAH TOKOH UTAMA!
    // Jika ada nomor sama: Pindah chat JID ke LID, lalu HAPUS kontak JID
    // ========================================================
    
    // 1. Pindahkan semua chat dari JID ke LID
    $pdo->exec("
        UPDATE wa_messages m 
        JOIN wa_contacts c_lid ON c_lid.real_number = REPLACE(m.remote_jid, '@s.whatsapp.net', '') AND c_lid.username = m.username 
        SET m.remote_jid = c_lid.remote_jid 
        WHERE m.remote_jid LIKE '%@s.whatsapp.net' AND c_lid.remote_jid LIKE '%@lid'
    ");

    // 2. HAPUS kontak JID duplikat, biarkan LID yang hidup dengan namanya!
    $pdo->exec("
        DELETE c_jid 
        FROM wa_contacts c_jid 
        JOIN wa_contacts c_lid ON c_jid.real_number = c_lid.real_number AND c_jid.username = c_lid.username 
        WHERE c_jid.remote_jid LIKE '%@s.whatsapp.net' AND c_lid.remote_jid LIKE '%@lid'
    ");

    $pdo->exec("CREATE TABLE IF NOT EXISTS keyword_replies (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(255) NOT NULL,
        keyword TEXT NOT NULL,
        reply TEXT NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_username (username)
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS ignored_keywords (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(255) NOT NULL,
        keyword TEXT NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_username (username)
    )");

} catch(Exception $e) {}

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {

    if ($_POST['action'] == 'add_ignored_keyword') {
        $keyword = trim($_POST['keyword'] ?? '');
        if ($keyword) {
            $pdo->prepare("INSERT INTO ignored_keywords (username, keyword) VALUES (?,?)")
                ->execute([$current_user, $keyword]);
        }
        header("Location: chat.php?page=bot"); exit;
    }

    if ($_POST['action'] == 'delete_ignored_keyword') {
        $id = (int)($_POST['ik_id'] ?? 0);
        if ($id) $pdo->prepare("DELETE FROM ignored_keywords WHERE id=? AND username=?")->execute([$id, $current_user]);
        header("Location: chat.php?page=bot"); exit;
    }

    if ($_POST['action'] == 'add_keyword_reply') {
        $keyword = trim($_POST['keyword'] ?? '');
        $reply   = trim($_POST['reply'] ?? '');
        if ($keyword && $reply) {
            $pdo->prepare("INSERT INTO keyword_replies (username, keyword, reply) VALUES (?,?,?)")
                ->execute([$current_user, $keyword, $reply]);
        }
        header("Location: chat.php?page=bot"); exit;
    }

    if ($_POST['action'] == 'delete_keyword_reply') {
        $id = (int)($_POST['kr_id'] ?? 0);
        if ($id) $pdo->prepare("DELETE FROM keyword_replies WHERE id=? AND username=?")->execute([$id, $current_user]);
        header("Location: chat.php?page=bot"); exit;
    }

    if ($_POST['action'] == 'save_bot') {
        try {
            $delay_read = $_POST['delay_read'] ?? '2-10';
            $delay_typing = $_POST['delay_typing'] ?? '2-5';
            $system_prompt = $_POST['system_prompt'] ?? '';
            $knowledge_base = $_POST['knowledge_base'] ?? '';
            $kb_filename = null;

            // Handle delete knowledge base
            if (!empty($_POST['delete_kb'])) {
                $knowledge_base = '';
                $kb_filename = '';
            }
            // Handle file upload
            elseif (isset($_FILES['kb_file']) && $_FILES['kb_file']['error'] == UPLOAD_ERR_OK) {
                $tmp = $_FILES['kb_file']['tmp_name'];
                $orig_name = $_FILES['kb_file']['name'];
                $ext = strtolower(pathinfo($orig_name, PATHINFO_EXTENSION));

                if ($ext === 'txt') {
                    $knowledge_base = file_get_contents($tmp);
                } elseif ($ext === 'csv') {
                    $rows = [];
                    if (($fh = fopen($tmp, 'r')) !== false) {
                        while (($row = fgetcsv($fh)) !== false) $rows[] = implode(', ', $row);
                        fclose($fh);
                    }
                    $knowledge_base = implode("\n", $rows);
                } elseif ($ext === 'xlsx') {
                    $zip = new ZipArchive();
                    if ($zip->open($tmp) === true) {
                        $strings = [];
                        if (($ss = $zip->getFromName('xl/sharedStrings.xml')) !== false) {
                            $xml = simplexml_load_string($ss);
                            foreach ($xml->si as $si) $strings[] = strip_tags($si->asXML());
                        }
                        $rows = [];
                        if (($sh = $zip->getFromName('xl/worksheets/sheet1.xml')) !== false) {
                            $xml = simplexml_load_string($sh);
                            $xml->registerXPathNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                            foreach ($xml->xpath('//x:row') as $row) {
                                $cells = [];
                                foreach ($row->xpath('x:c') as $c) {
                                    $t = (string)($c['t'] ?? '');
                                    $v = (string)($c->v ?? '');
                                    $cells[] = ($t === 's' && isset($strings[(int)$v])) ? $strings[(int)$v] : $v;
                                }
                                $rows[] = implode(', ', $cells);
                            }
                        }
                        $zip->close();
                        $knowledge_base = implode("\n", $rows);
                    }
                } elseif ($ext === 'docx') {
                    $zip = new ZipArchive();
                    if ($zip->open($tmp) === true) {
                        $content = $zip->getFromName('word/document.xml');
                        $zip->close();
                        if ($content !== false) {
                            $xml = simplexml_load_string($content);
                            $xml->registerXPathNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
                            $paras = [];
                            foreach ($xml->xpath('//w:p') as $p) {
                                $text = '';
                                foreach ($p->xpath('.//w:t') as $t) $text .= (string)$t;
                                if (trim($text) !== '') $paras[] = $text;
                            }
                            $knowledge_base = implode("\n", $paras);
                        }
                    }
                } elseif ($ext === 'doc') {
                    // .doc binary: extract readable ASCII text
                    $raw = file_get_contents($tmp);
                    $knowledge_base = preg_replace('/[^\x20-\x7E\n\r\t]/', ' ', $raw);
                    $knowledge_base = preg_replace('/\s{3,}/', "\n", $knowledge_base);
                    $knowledge_base = trim($knowledge_base);
                }

                if ($knowledge_base !== '') $kb_filename = $orig_name;
            }

            // Cek apakah admin memilih api keys
            $stmt_role = $pdo->prepare("SELECT role FROM users WHERE username=?");
            $stmt_role->execute([$current_user]);
            $user_role = $stmt_role->fetchColumn();
            $new_api_keys = null;
            if ($user_role === 'admin' && isset($_POST['admin_api_keys'])) {
                $selected = array_filter(array_map('trim', (array)$_POST['admin_api_keys']));
                $new_api_keys = implode(',', $selected);
            }

            $stmt_check = $pdo->prepare("SELECT username FROM wa_bot_settings WHERE username = ?");
            $stmt_check->execute([$current_user]);

            // Build dynamic update
            $fields = "system_prompt=?, delay_read=?, delay_typing=?";
            $params = [$system_prompt, $delay_read, $delay_typing];
            // Only update knowledge_base/kb_filename if explicitly changed (new file or delete)
            if ($kb_filename !== null) {
                $fields .= ", knowledge_base=?, kb_filename=?";
                $params[] = $knowledge_base;
                $params[] = $kb_filename;
            }
            if ($new_api_keys !== null) { $fields .= ", api_keys=?"; $params[] = $new_api_keys; }

            if ($stmt_check->rowCount() > 0) {
                $params[] = $current_user;
                $pdo->prepare("UPDATE wa_bot_settings SET $fields WHERE username=?")->execute($params);
            } else {
                $pdo->prepare("INSERT INTO wa_bot_settings (username, api_keys, api_url, system_prompt, knowledge_base, kb_filename, model, delay_read, delay_typing, is_active) VALUES (?, '', 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions', ?, ?, ?, 'gemini-2.5-flash', ?, ?, 0)")
                    ->execute([$current_user, $system_prompt, $knowledge_base, $kb_filename ?? '', $delay_read, $delay_typing]);
            }
            $_SESSION['flash_msg'] = "Pengaturan Asisten Bot AI Berhasil Disimpan!";
            $_SESSION['flash_type'] = "success";
        } catch (Exception $e) {
            $_SESSION['flash_msg'] = "Gagal menyimpan pengaturan bot: " . $e->getMessage();
            $_SESSION['flash_type'] = "error";
        }
        header("Location: chat.php?page=bot"); exit;
    }
}

// ===== KONTAK: POST HANDLERS =====
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $act = $_POST['action'];

    if ($act === 'save_contact') {
        $name   = trim($_POST['contact_name'] ?? '');
        $jid    = trim($_POST['remote_jid'] ?? '');
        $number = preg_replace('/[^0-9]/', '', $_POST['real_number'] ?? '');
        if ($name && $jid) {
            $pdo->prepare("INSERT INTO wa_contacts (username, remote_jid, real_number, contact_name, display_name)
                VALUES (?,?,?,?,?)
                ON DUPLICATE KEY UPDATE contact_name=VALUES(contact_name), display_name=VALUES(display_name), real_number=VALUES(real_number)")
                ->execute([$current_user, $jid, $number, $name, $name]);
        }
        header("Location: chat.php?page=kontak"); exit;
    }

    if ($act === 'delete_contact') {
        $jid = trim($_POST['remote_jid'] ?? '');
        if ($jid) $pdo->prepare("DELETE FROM wa_contacts WHERE username=? AND remote_jid=?")->execute([$current_user, $jid]);
        header("Location: chat.php?page=kontak"); exit;
    }

    if ($act === 'bulk_add') {
        $numbers = [];
        // Dari file CSV
        if (!empty($_FILES['csv_file']['tmp_name'])) {
            if (($fh = fopen($_FILES['csv_file']['tmp_name'], 'r')) !== false) {
                while (($row = fgetcsv($fh)) !== false)
                    foreach ($row as $cell) { $n = preg_replace('/[^0-9]/', '', $cell); if (strlen($n) >= 8) $numbers[] = $n; }
                fclose($fh);
            }
        }
        // Dari textarea
        if (!empty($_POST['numbers_list'])) {
            foreach (preg_split('/[\n,]+/', $_POST['numbers_list']) as $n) {
                $n = preg_replace('/[^0-9]/', '', trim($n));
                if (strlen($n) >= 8) $numbers[] = $n;
            }
        }
        $stmt = $pdo->prepare("INSERT IGNORE INTO wa_contacts (username, remote_jid, real_number, contact_name, display_name) VALUES (?,?,?,?,?)");
        foreach (array_unique($numbers) as $num) {
            $jid = $num . '@s.whatsapp.net';
            $stmt->execute([$current_user, $jid, $num, $num, $num]);
        }
        header("Location: chat.php?page=kontak"); exit;
    }
}

// ===== QUERY KONTAK =====
$saved_contacts_data = [];
$stmt_contacts = $pdo->prepare("SELECT remote_jid, real_number, contact_name FROM wa_contacts WHERE username=? ORDER BY contact_name ASC");
$stmt_contacts->execute([$current_user]);
foreach ($stmt_contacts->fetchAll() as $row) {
    $saved_contacts_data[$row['remote_jid']] = [
        'contact_name' => $row['contact_name'] ?: $row['real_number'],
        'real_number'  => $row['real_number'],
    ];
}

if (isset($_GET['ajax'])) {
    if ($_GET['ajax'] == 'get_pairing_code') {
        $input = json_decode(file_get_contents('php://input'), true);
        $phone = preg_replace('/[^0-9]/', '', $input['phone'] ?? '');
        $ch = curl_init("http://127.0.0.1:3000/api/get-pairing-code");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true); curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['phoneNumber' => $phone, 'userId' => $current_user]));
        curl_setopt($ch, CURLOPT_HTTPHEADER, WA_API_HEADERS);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30); // 30 detik timeout (Node.js butuh ~15 detik untuk connect)
        $result = curl_exec($ch);
        if ($result === false) { echo json_encode(['success' => false, 'message' => 'Timeout koneksi ke server WA. Coba lagi.']); curl_close($ch); exit; }
        echo $result; curl_close($ch); exit;
    }

    if ($_GET['ajax'] == 'check_status') {
        $ch = curl_init("http://127.0.0.1:3000/api/check-status?userId=" . urlencode($current_user));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, WA_API_HEADERS); $res = curl_exec($ch); curl_close($ch);
        $data = json_decode($res, true);
        if (!$data) {
            $ch = curl_init("http://127.0.0.1:3000/api/check-status");
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true); curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['userId' => $current_user]));
            curl_setopt($ch, CURLOPT_HTTPHEADER, WA_API_HEADERS); $res = curl_exec($ch); curl_close($ch);
        }
        $status = json_decode($res, true);
        if (isset($status['connected']) && $status['connected'] === true) { $_SESSION['wa_linked'] = true; } 
        else { unset($_SESSION['wa_linked']); }
        echo $res ?: json_encode(['connected' => false]); exit;
    }

    if ($_GET['ajax'] == 'reconnect_wa') {
        $ch = curl_init("http://127.0.0.1:3000/api/reconnect");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true); curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['userId' => $current_user]));
        curl_setopt($ch, CURLOPT_HTTPHEADER, WA_API_HEADERS);
        $res = curl_exec($ch); curl_close($ch);
        echo $res ?: json_encode(['success' => false]); exit;
    }

    if ($_GET['ajax'] == 'send_message') {
        $input = json_decode(file_get_contents('php://input'), true);
        $clean_num = preg_replace('/[^0-9]/', '', $input['jid']);
        $stmt_c = $pdo->prepare("SELECT remote_jid FROM wa_contacts WHERE username = ? AND (real_number = ? OR remote_jid = ?)");
        $stmt_c->execute([$current_user, $clean_num, $input['jid']]);
        $existing_contact = $stmt_c->fetch(); $target_db_jid = $input['jid'];
        if ($existing_contact) { $target_db_jid = $existing_contact['remote_jid']; }

        $ch = curl_init("http://127.0.0.1:3000/api/send-message");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true); curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['userId' => $current_user, 'targetNumber' => $input['jid'], 'text' => $input['text'], 'image' => $input['image'] ?? '']));
        curl_setopt($ch, CURLOPT_HTTPHEADER, WA_API_HEADERS);
        $res = curl_exec($ch); curl_close($ch); $resData = json_decode($res, true);
        
        if ($resData['success'] ?? false) {
            $dbMsg = !empty($input['image']) ? "[IMAGE:Pesan_Media] " . $input['text'] : $input['text'];
            $pdo->prepare("INSERT INTO wa_messages (username, remote_jid, from_me, message_text) VALUES (?, ?, 1, ?)")->execute([$current_user, $target_db_jid, $dbMsg]);
            echo json_encode(['success' => true]);
        } else { echo json_encode(['success' => false, 'message' => $resData['message'] ?? 'Gagal koneksi ke server node']); }
        exit;
    }

    if ($_GET['ajax'] == 'send_broadcast_message') {

        $input = json_decode(file_get_contents('php://input'), true);
        $clean_num = preg_replace('/[^0-9]/', '', $input['number']); $jid_default = $clean_num . "@s.whatsapp.net";
        $stmt_c = $pdo->prepare("SELECT remote_jid FROM wa_contacts WHERE username = ? AND (real_number = ? OR remote_jid = ?)");
        $stmt_c->execute([$current_user, $clean_num, $jid_default]);
        $existing_contact = $stmt_c->fetch(); $target_db_jid = $jid_default;
        if ($existing_contact) { $target_db_jid = $existing_contact['remote_jid']; }

        $ch = curl_init("http://127.0.0.1:3000/api/send-message");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true); curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['userId' => $current_user, 'targetNumber' => $input['number'], 'text' => $input['text'], 'image' => $input['image'] ?? '']));
        curl_setopt($ch, CURLOPT_HTTPHEADER, WA_API_HEADERS);
        $res = curl_exec($ch); curl_close($ch); $resData = json_decode($res, true);
        
        if ($resData['success']??false) {
            $dbMsg = !empty($input['image']) ? "[IMAGE:Pesan_Media] " . $input['text'] : $input['text'];
            $pdo->prepare("INSERT INTO wa_messages (username, remote_jid, from_me, message_text) VALUES (?, ?, 1, ?)")->execute([$current_user, $target_db_jid, $dbMsg]);
            echo json_encode(['success' => true]);
        } else echo $res; exit;
    }

    if ($_GET['ajax'] == 'bot_logs') {
        $stmt_apikey = $pdo->prepare("SELECT api_keys FROM wa_bot_settings WHERE username=?");
        $stmt_apikey->execute([$current_user]);
        $row_apikey = $stmt_apikey->fetch();
        if (!$row_apikey || empty(trim($row_apikey['api_keys']))) {
            echo json_encode([['time' => date('H:i:s'), 'type' => 'warn', 'text' => '⚠️ Silahkan hubungi admin untuk mengaktifkan bot.']]);
            exit;
        }
        $ch = curl_init("http://127.0.0.1:3000/api/bot-logs?userId=" . urlencode($current_user));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true); curl_setopt($ch, CURLOPT_HTTPHEADER, WA_API_HEADERS); echo curl_exec($ch); curl_close($ch); exit;
    }

    if ($_GET['ajax'] == 'get_my_pic') {
        $ch = curl_init("http://127.0.0.1:3000/api/get-my-pic?userId=" . urlencode($current_user));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true); curl_setopt($ch, CURLOPT_HTTPHEADER, WA_API_HEADERS); echo curl_exec($ch); curl_close($ch); exit;
    }

    if ($_GET['ajax'] == 'reset_wa') {
        $ch = curl_init("http://127.0.0.1:3000/api/reset-wa");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true); curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['userId' => $current_user])); 
        curl_setopt($ch, CURLOPT_HTTPHEADER, WA_API_HEADERS); curl_exec($ch); curl_close($ch);
        $pdo->prepare("DELETE FROM wa_messages WHERE username = ?")->execute([$current_user]);
        unset($_SESSION['wa_linked']); echo json_encode(['success' => true]); exit;
    }

    if ($_GET['ajax'] == 'admin_reset_wa' && $is_admin) {
        $input = json_decode(file_get_contents('php://input'), true);
        $target_user = trim($input['userId'] ?? '');
        if (!$target_user) { echo json_encode(['success' => false, 'message' => 'userId kosong']); exit; }
        $ch = curl_init("http://127.0.0.1:3000/api/reset-wa");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true); curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['userId' => $target_user]));
        curl_setopt($ch, CURLOPT_HTTPHEADER, WA_API_HEADERS);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        $res = curl_exec($ch); $err = curl_error($ch); curl_close($ch);
        if ($err) { echo json_encode(['success' => false, 'message' => 'Gagal: ' . $err]); exit; }
        echo $res ?: json_encode(['success' => false, 'message' => 'Tidak ada respons']); exit;
    }

    if ($_GET['ajax'] == 'toggle_bot') {
        $input = json_decode(file_get_contents('php://input'), true); $is_active = $input['is_active'] ? 1 : 0;
        $stmt_check = $pdo->prepare("SELECT username FROM wa_bot_settings WHERE username = ?"); $stmt_check->execute([$current_user]);
        if ($stmt_check->rowCount() > 0) { $pdo->prepare("UPDATE wa_bot_settings SET is_active = ? WHERE username = ?")->execute([$is_active, $current_user]); } 
        else { $pdo->prepare("INSERT INTO wa_bot_settings (username, is_active, api_keys, api_url, system_prompt, knowledge_base, model, delay_read, delay_typing) VALUES (?, ?, '', 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions', 'Kamu asisten.', '', 'gemini-2.5-flash', '1-3', '2-10')")->execute([$current_user, $is_active]); }
        echo json_encode(['success' => true]); exit;
    }

    if ($_GET['ajax'] == 'update_account') {
        $input = json_decode(file_get_contents('php://input'), true);
        $newEmail = trim($input['email'] ?? ''); $currPass = $input['currentPass'] ?? ''; $newPass = $input['newPass'] ?? ''; $confPass = $input['confirmPass'] ?? '';
        $stmt = $pdo->prepare("SELECT password FROM users WHERE username = ?"); $stmt->execute([$current_user]); $user = $stmt->fetch();
        if (!$user || !password_verify($currPass, $user['password'])) { echo json_encode(['success' => false, 'message' => 'Kata sandi saat ini salah!']); exit; }
        if ($newEmail) { $pdo->prepare("UPDATE users SET email = ? WHERE username = ?")->execute([$newEmail, $current_user]); }
        if ($newPass) {
            if ($newPass !== $confPass) { echo json_encode(['success' => false, 'message' => 'Konfirmasi tidak cocok!']); exit; }
            if (strlen($newPass) < 6) { echo json_encode(['success' => false, 'message' => 'Sandi minimal 6 karakter!']); exit; }
            $pdo->prepare("UPDATE users SET password = ? WHERE username = ?")->execute([password_hash($newPass, PASSWORD_DEFAULT), $current_user]);
        }
        echo json_encode(['success' => true]); exit;
    }

    if ($_GET['ajax'] == 'update_profile') {
        $input = json_decode(file_get_contents('php://input'), true);
        $payload = ['userId' => $current_user, 'statusText' => '', 'base64Image' => $input['base64Image'] ?? ''];
        $ch = curl_init("http://127.0.0.1:3000/api/update-profile");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true); curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload)); curl_setopt($ch, CURLOPT_HTTPHEADER, WA_API_HEADERS);
        echo curl_exec($ch); curl_close($ch); exit;
    }

    if ($_GET['ajax'] == 'bg_randomizer_start') {
        $input = json_decode(file_get_contents('php://input'), true); $input['userId'] = $current_user;
        $ch = curl_init("http://127.0.0.1:3000/api/start-randomizer");
        curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($input));
        curl_setopt($ch, CURLOPT_HTTPHEADER, WA_API_HEADERS); echo curl_exec($ch); curl_close($ch); exit;
    }

    if ($_GET['ajax'] == 'bg_randomizer_stop') {
        $ch = curl_init("http://127.0.0.1:3000/api/stop-randomizer");
        curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['userId' => $current_user]));
        curl_setopt($ch, CURLOPT_HTTPHEADER, WA_API_HEADERS); echo curl_exec($ch); curl_close($ch); exit;
    }

    if ($_GET['ajax'] == 'bg_randomizer_status') {
        $ctx = stream_context_create(['http' => ['header' => implode("\r\n", WA_API_HEADERS)]]);
        echo file_get_contents("http://127.0.0.1:3000/api/status-randomizer?userId=" . urlencode($current_user), false, $ctx); exit;
    }

    if ($_GET['ajax'] == 'messages' && isset($_GET['jid'])) {
        $target_jid = $_GET['jid'];
        $pdo->prepare("UPDATE wa_messages SET is_read = 1 WHERE username = ? AND remote_jid = ? AND from_me = 0")->execute([$current_user, $target_jid]);
        
        $stmt_c = $pdo->prepare("SELECT contact_name FROM wa_contacts WHERE username = ? AND remote_jid = ?");
        $stmt_c->execute([$current_user, $target_jid]);
        $c_data = $stmt_c->fetch();
        $c_name = $c_data ? $c_data['contact_name'] : formatJid($target_jid);
        
        $colors = ['#6366f1','#8b5cf6','#06b6d4','#10b981','#f59e0b','#ef4444','#ec4899'];
        $c_color = $colors[abs(crc32($target_jid)) % count($colors)];

        $c_seed = urlencode($c_name);
        $c_avatarUrl = "https://api.dicebear.com/9.x/avataaars/svg?seed={$c_seed}";
        $my_seed = urlencode($current_user);
        $my_avatarUrl = "https://api.dicebear.com/9.x/avataaars/svg?seed={$my_seed}";

        $stmt = $pdo->prepare("SELECT * FROM wa_messages WHERE username = ? AND remote_jid = ? ORDER BY timestamp ASC"); 
        $stmt->execute([$current_user, $target_jid]);
        $last_date = '';

        foreach ($stmt->fetchAll() as $msg) {
            $is_me = $msg['from_me']; $wrapper_class = $is_me ? 'out' : 'in'; 
            $time = date('h:i a', strtotime($msg['timestamp'])); $msg_date = date('F j', strtotime($msg['timestamp']));
            
            if ($msg_date !== $last_date) { echo "<div class='msg-date-divider'><span>{$msg_date}</span></div>"; $last_date = $msg_date; }

            $text = htmlspecialchars($msg['message_text']);
            if (strpos($text, '[IMAGE:') === 0) {
                $end = strpos($text, ']'); $path = substr($text, 7, $end-7); $cap = substr($text, $end+1);
                if($path == 'Pesan_Media') { $text = "<div style='color:var(--primary); font-size:12px; margin-bottom:5px;'><i class='fa-regular fa-image'></i> Mengirim Gambar</div><span>{$cap}</span>"; } 
                else { $text = "<img src='{$path}' class='chat-img' loading='lazy' onclick='window.open(this.src)'><div style='margin-top:5px;'>{$cap}</div>"; }
            }
            $tick = $is_me ? '<i class="fa-solid fa-check-double" style="color:var(--primary); font-size:11px; margin-left:6px;"></i>' : '';
            $avatar_html = "";
            if (!$is_me) { $avatar_html = "<div class='msg-avatar' style='background-color:{$c_color}; background-image:url(\"{$c_avatarUrl}\"); background-size:cover; border:1px solid rgba(0,0,0,0.1);'></div>"; } 
            else { $avatar_html = "<div class='msg-avatar' style='background-color:var(--primary); background-image:url(\"{$my_avatarUrl}\"); background-size:cover; border:1px solid rgba(0,0,0,0.1);'></div>"; }

            echo "<div class='msg-wrapper {$wrapper_class}'>{$avatar_html}<div class='msg-content'><div class='msg-bubble'>{$text}</div><div class='msg-time-inline'>{$time} {$tick}</div></div></div>";
        } exit;
    }

    if ($_GET['ajax'] == 'sidebar') {
        $current_active_jid = isset($_GET['active_jid']) ? $_GET['active_jid'] : '';
        $stmt_contacts = $pdo->prepare("SELECT * FROM wa_contacts WHERE username = ?"); $stmt_contacts->execute([$current_user]);
        $saved_contacts = []; while ($row = $stmt_contacts->fetch()) { $saved_contacts[$row['remote_jid']] = ['name' => $row['contact_name'], 'real_num' => $row['real_number']]; }
        $html_saved = ''; $html_unsaved = ''; $unread_saved_total = 0; $unread_unsaved_total = 0;
        $stmt = $pdo->prepare("SELECT remote_jid, MAX(timestamp) as last_time FROM wa_messages WHERE username = ? GROUP BY remote_jid ORDER BY last_time DESC"); $stmt->execute([$current_user]);
        foreach ($stmt->fetchAll() as $contact) {
            $jid = $contact['remote_jid']; $active_class = ($current_active_jid === $jid) ? 'active' : '';
            $is_saved = isset($saved_contacts[$jid]);
            $display_name = $is_saved ? htmlspecialchars($saved_contacts[$jid]['name']) : formatJid($jid);
            $real_num = $is_saved ? htmlspecialchars($saved_contacts[$jid]['real_num']) : formatJid($jid);
            $is_saved_flag = $is_saved ? 1 : 0;
            
            $stmt_last = $pdo->prepare("SELECT message_text, from_me FROM wa_messages WHERE username = ? AND remote_jid = ? ORDER BY timestamp DESC LIMIT 1");
            $stmt_last->execute([$current_user, $jid]); $lastData = $stmt_last->fetch();
            
            $stmt_unread = $pdo->prepare("SELECT COUNT(id) FROM wa_messages WHERE username = ? AND remote_jid = ? AND from_me = 0 AND is_read = 0");
            $stmt_unread->execute([$current_user, $jid]); $unread_count = $stmt_unread->fetchColumn();
            if ($is_saved) $unread_saved_total += $unread_count; else $unread_unsaved_total += $unread_count;
            
            $tick = ($lastData['from_me']??0) ? '<i class="fa-solid fa-check-double" style="color:var(--primary); font-size:10px; margin-right:3px;"></i>' : '';
            $msgPreview = htmlspecialchars($lastData['message_text']??"");
            if (strpos($msgPreview, '[IMAGE:') === 0) { $preview = $tick . "📷 Media"; } else { $preview = $tick . substr($msgPreview, 0, 32); }
            $badgeHTML = $unread_count > 0 ? "<span class='chat-badge'>$unread_count</span>" : "";
            
            $colors = ['#6366f1','#8b5cf6','#06b6d4','#10b981','#f59e0b','#ef4444','#ec4899']; $avatarColor = $colors[abs(crc32($jid)) % count($colors)];
            $seed = urlencode($display_name); $avatarUrl = "https://api.dicebear.com/9.x/avataaars/svg?seed={$seed}";
            
            $itemHtml = "<a href='?jid={$jid}' onclick='return openChatAsync(event, this)' data-jid='{$jid}' data-name='{$display_name}' data-realnum='{$real_num}' data-saved='{$is_saved_flag}' data-color='{$avatarColor}' data-avatar='{$avatarUrl}' class='chat-item {$active_class}'><div class='chat-item-avatar' style='background-color:{$avatarColor}; background-image:url(\"{$avatarUrl}\");'></div><div class='chat-item-info'><div class='chat-item-top'><span class='chat-item-name'>{$display_name}</span>{$badgeHTML}</div><span class='chat-item-msg'>{$preview}</span></div></a>";
            if ($is_saved) $html_saved .= $itemHtml; else $html_unsaved .= $itemHtml;
        } 
        echo json_encode(['html_saved' => $html_saved, 'html_unsaved' => $html_unsaved, 'unread_saved' => $unread_saved_total, 'unread_unsaved' => $unread_unsaved_total]); exit;
    }


    // ===== BLACKLIST =====
    if ($_GET['ajax'] == 'get_blacklist') {
        $r = $pdo->prepare("SELECT * FROM blacklist_numbers WHERE username=? ORDER BY id DESC"); $r->execute([$current_user]);
        echo json_encode($r->fetchAll(PDO::FETCH_ASSOC)); exit;
    }
    if ($_GET['ajax'] == 'save_blacklist') {
        $d = json_decode(file_get_contents('php://input'), true);
        $phone = preg_replace('/[^0-9]/','',$d['phone_number']??''); $reason = trim($d['reason']??'');
        if (!$phone) { echo json_encode(['success'=>false,'message'=>'Nomor tidak valid']); exit; }
        $pdo->prepare("INSERT IGNORE INTO blacklist_numbers (username,phone_number,reason) VALUES (?,?,?)")->execute([$current_user,$phone,$reason]);
        echo json_encode(['success'=>true]); exit;
    }
    if ($_GET['ajax'] == 'delete_blacklist') {
        $d = json_decode(file_get_contents('php://input'), true);
        $pdo->prepare("DELETE FROM blacklist_numbers WHERE id=? AND username=?")->execute([(int)$d['id'],$current_user]);
        echo json_encode(['success'=>true]); exit;
    }

    // ===== MESSAGE TEMPLATES =====
    if ($_GET['ajax'] == 'get_templates') {
        $r = $pdo->prepare("SELECT * FROM message_templates WHERE username=? ORDER BY id DESC"); $r->execute([$current_user]);
        echo json_encode($r->fetchAll(PDO::FETCH_ASSOC)); exit;
    }
    if ($_GET['ajax'] == 'save_template') {
        $d = json_decode(file_get_contents('php://input'), true);
        $title = trim($d['title']??''); $content = trim($d['content']??'');
        if (!$title || !$content) { echo json_encode(['success'=>false,'message'=>'Judul dan isi wajib diisi']); exit; }
        if (!empty($d['id'])) {
            $pdo->prepare("UPDATE message_templates SET title=?,content=? WHERE id=? AND username=?")->execute([$title,$content,(int)$d['id'],$current_user]);
        } else {
            $pdo->prepare("INSERT INTO message_templates (username,title,content) VALUES (?,?,?)")->execute([$current_user,$title,$content]);
        }
        echo json_encode(['success'=>true]); exit;
    }
    if ($_GET['ajax'] == 'delete_template') {
        $d = json_decode(file_get_contents('php://input'), true);
        $pdo->prepare("DELETE FROM message_templates WHERE id=? AND username=?")->execute([(int)$d['id'],$current_user]);
        echo json_encode(['success'=>true]); exit;
    }

    // ===== STATISTIK =====
    if ($_GET['ajax'] == 'get_stats') {
        $ch = curl_init("http://127.0.0.1:3000/api/stats?userId=" . urlencode($current_user));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, WA_API_HEADERS);
        $res = curl_exec($ch); curl_close($ch);
        echo $res ?: json_encode(['success'=>false]); exit;
    }

    // ===== EXPORT CSV =====
    if ($_GET['ajax'] == 'export_contacts') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="contacts_'.date('Ymd').'.csv"');
        $r = $pdo->prepare("SELECT real_number, display_name, remote_jid FROM wa_contacts WHERE username=? ORDER BY display_name ASC");
        $r->execute([$current_user]);
        $out = fopen('php://output','w');
        fputcsv($out, ['Nomor','Nama','JID']);
        foreach ($r->fetchAll() as $row) fputcsv($out, [$row['real_number'],$row['display_name'],$row['remote_jid']]);
        fclose($out); exit;
    }
    if ($_GET['ajax'] == 'export_chats') {
        $jid = $_GET['jid']??'';
        if (!$jid) { echo 'JID kosong'; exit; }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="chat_'.date('Ymd').'.csv"');
        $r = $pdo->prepare("SELECT from_me, message_text, timestamp FROM wa_messages WHERE username=? AND remote_jid=? ORDER BY timestamp ASC");
        $r->execute([$current_user,$jid]);
        $out = fopen('php://output','w');
        fputcsv($out, ['Dari','Pesan','Waktu']);
        foreach ($r->fetchAll() as $row) fputcsv($out, [$row['from_me']?'Saya':'Kontak',$row['message_text'],$row['timestamp']]);
        fclose($out); exit;
    }

    // ===== BOT ACTIVITY LOGS =====
    if ($_GET['ajax'] == 'get_bot_logs_db') {
        $r = $pdo->prepare("SELECT log_type, message, created_at FROM bot_activity_logs WHERE username=? ORDER BY created_at DESC LIMIT 100");
        $r->execute([$current_user]);
        echo json_encode($r->fetchAll(PDO::FETCH_ASSOC)); exit;
    }
    if ($_GET['ajax'] == 'clear_bot_logs') {
        $pdo->prepare("DELETE FROM bot_activity_logs WHERE username=?")->execute([$current_user]);
        echo json_encode(['success'=>true]); exit;
    }

    // ===== WEB PUSH =====
    if ($_GET['ajax'] == 'get_vapid_key') {
        $ch = curl_init("http://127.0.0.1:3000/api/vapid-public-key");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, WA_API_HEADERS);
        $res = curl_exec($ch); curl_close($ch);
        echo $res ?: json_encode(['publicKey'=>'']); exit;
    }
    if ($_GET['ajax'] == 'push_subscribe') {
        $d = json_decode(file_get_contents('php://input'), true);
        $sub = $d['subscription'] ?? null;
        if (!$sub) { echo json_encode(['success'=>false]); exit; }
        $ch = curl_init("http://127.0.0.1:3000/api/push-subscribe");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true); curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['userId'=>$current_user,'subscription'=>$sub]));
        curl_setopt($ch, CURLOPT_HTTPHEADER, WA_API_HEADERS);
        $res = curl_exec($ch); curl_close($ch);
        echo $res ?: json_encode(['success'=>false]); exit;
    }
}

// Internal chat: get messages
if (isset($_GET['action']) && $_GET['action'] === 'get_internal_msgs') {
    $peer = $_GET['peer'] ?? '';
    $stmt = $pdo->prepare("SELECT id, sender, message, created_at FROM internal_messages WHERE (sender=? AND receiver=?) OR (sender=? AND receiver=?) ORDER BY created_at ASC");
    $stmt->execute([$current_user, $peer, $peer, $current_user]);
    $pdo->prepare("UPDATE internal_messages SET is_read=1 WHERE sender=? AND receiver=? AND is_read=0")->execute([$peer, $current_user]);
    echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC)); exit;
}

// Internal chat: send message
if (isset($_POST['action']) && $_POST['action'] === 'send_internal_msg') {
    $receiver = trim($_POST['receiver'] ?? '');
    $message  = trim($_POST['message'] ?? '');
    if ($receiver && $message) {
        $pdo->prepare("INSERT INTO internal_messages (sender, receiver, message) VALUES (?,?,?)")->execute([$current_user, $receiver, $message]);
        echo json_encode(['ok' => true]); exit;
    }
    echo json_encode(['ok' => false]); exit;
}

// Internal chat: get user list with unread count (admin only)
if (isset($_GET['action']) && $_GET['action'] === 'get_internal_users') {
    $users = $pdo->query("SELECT username FROM users WHERE role='user' ORDER BY username ASC")->fetchAll(PDO::FETCH_COLUMN);
    $result = [];
    foreach ($users as $u) {
        $unread = $pdo->prepare("SELECT COUNT(*) FROM internal_messages WHERE sender=? AND receiver=? AND is_read=0");
        $unread->execute([$u, $current_user]);
        $last = $pdo->prepare("SELECT message, created_at FROM internal_messages WHERE (sender=? AND receiver=?) OR (sender=? AND receiver=?) ORDER BY created_at DESC LIMIT 1");
        $last->execute([$u, $current_user, $current_user, $u]);
        $lastRow = $last->fetch(PDO::FETCH_ASSOC);
        $result[] = ['username' => $u, 'unread' => (int)$unread->fetchColumn(), 'last_msg' => $lastRow['message'] ?? '', 'last_time' => $lastRow['created_at'] ?? ''];
    }
    echo json_encode($result); exit;
}

// Internal chat: unread count for user (from admin)
if (isset($_GET['action']) && $_GET['action'] === 'get_internal_unread') {
    $admin = $pdo->query("SELECT username FROM users WHERE role='admin' LIMIT 1")->fetchColumn();
    $count = $pdo->prepare("SELECT COUNT(*) FROM internal_messages WHERE sender=? AND receiver=? AND is_read=0");
    $count->execute([$admin, $current_user]);
    echo json_encode(['unread' => (int)$count->fetchColumn()]); exit;
}


// =============================================
// TEMPLATE PESAN
// =============================================
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS message_templates (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(255) NOT NULL,
        name VARCHAR(255) NOT NULL,
        message TEXT NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )");
} catch(Exception $e) {}

if (isset($_GET['ajax']) && $_GET['ajax'] === 'save_template') {
    $input = json_decode(file_get_contents('php://input'), true);
    $name    = trim($input['name'] ?? '');
    $message = trim($input['message'] ?? '');
    if (!$name || !$message) { echo json_encode(['success' => false, 'message' => 'Nama dan isi template wajib diisi.']); exit; }
    $pdo->prepare("INSERT INTO message_templates (username, name, message) VALUES (?,?,?)")
        ->execute([$current_user, $name, $message]);
    echo json_encode(['success' => true]); exit;
}

if (isset($_GET['ajax']) && $_GET['ajax'] === 'get_templates') {
    $stmt = $pdo->prepare("SELECT id, name, message, created_at FROM message_templates WHERE username=? ORDER BY created_at DESC");
    $stmt->execute([$current_user]);
    echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC)); exit;
}

if (isset($_GET['ajax']) && $_GET['ajax'] === 'delete_template') {
    $input = json_decode(file_get_contents('php://input'), true);
    $pdo->prepare("DELETE FROM message_templates WHERE id=? AND username=?")->execute([(int)($input['id'] ?? 0), $current_user]);
    echo json_encode(['success' => true]); exit;
}

// =============================================
// =============================================
// APP SETTINGS (admin only) — simpan kredensial ke DB
// =============================================
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS app_settings (
        `key` VARCHAR(100) PRIMARY KEY,
        `value` TEXT NOT NULL
    )");
} catch(Exception $e) {}

// Helper: ambil satu setting
function get_app_setting(PDO $pdo, string $key, string $default = ''): string {
    $s = $pdo->prepare("SELECT `value` FROM app_settings WHERE `key`=?");
    $s->execute([$key]);
    $r = $s->fetchColumn();
    return $r !== false ? $r : $default;
}

if (isset($_GET['ajax']) && $_GET['ajax'] === 'save_app_settings' && $is_admin) {
    $input = json_decode(file_get_contents('php://input'), true);
    $allowed = ['tripay_api_key','tripay_private_key','tripay_merchant_code','tripay_api_url','wa_admin_number'];
    foreach ($allowed as $k) {
        if (isset($input[$k])) {
            $pdo->prepare("INSERT INTO app_settings (`key`,`value`) VALUES (?,?) ON DUPLICATE KEY UPDATE `value`=?")
                ->execute([$k, $input[$k], $input[$k]]);
        }
    }
    echo json_encode(['success' => true]); exit;
}

if (isset($_GET['ajax']) && $_GET['ajax'] === 'get_app_settings' && $is_admin) {
    $keys = ['tripay_api_key','tripay_private_key','tripay_merchant_code','tripay_api_url','wa_admin_number'];
    $result = [];
    foreach ($keys as $k) $result[$k] = get_app_setting($pdo, $k);
    // Sensor sebagian nilai sensitif
    foreach (['tripay_api_key','tripay_private_key'] as $k) {
        if (strlen($result[$k]) > 8) $result[$k] = substr($result[$k], 0, 6) . str_repeat('*', strlen($result[$k]) - 6);
    }
    echo json_encode($result); exit;
}

// =============================================
// PAYMENT - cek status transaksi
// =============================================
if (isset($_GET['ajax']) && $_GET['ajax'] === 'check_payment') {
    $ref = $_GET['ref'] ?? '';
    $row = $pdo->prepare("SELECT status FROM payments WHERE merchant_ref=? AND username=?");
    $row->execute([$ref, $current_user]);
    $p = $row->fetch();
    echo json_encode(['paid' => ($p && $p['status'] === 'PAID')]); exit;
}

// Riwayat pembayaran user
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get_payments') {
    try {
        $stmt = $pdo->prepare("SELECT plan, amount, status, created_at, paid_at FROM payments WHERE username=? ORDER BY created_at DESC LIMIT 10");
        $stmt->execute([$current_user]);
        echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    } catch(Exception $e) { echo json_encode([]); }
    exit;
}

// =============================================
// LAPORAN & STATISTIK
// =============================================
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get_stats') {
    require_once 'plan_check.php';

    // Ringkasan
    $total = $pdo->prepare("SELECT COUNT(*) FROM wa_messages WHERE username=?");
    $total->execute([$current_user]); $total_msg = (int)$total->fetchColumn();

    $sent = $pdo->prepare("SELECT COUNT(*) FROM wa_messages WHERE username=? AND from_me=1");
    $sent->execute([$current_user]); $sent_msg = (int)$sent->fetchColumn();

    $recv = $pdo->prepare("SELECT COUNT(*) FROM wa_messages WHERE username=? AND from_me=0");
    $recv->execute([$current_user]); $recv_msg = (int)$recv->fetchColumn();

    $contacts = $pdo->prepare("SELECT COUNT(DISTINCT remote_jid) FROM wa_messages WHERE username=?");
    $contacts->execute([$current_user]); $contact_count = (int)$contacts->fetchColumn();

    $bc_done = $pdo->prepare("SELECT COUNT(*) FROM broadcast_schedules WHERE username=? AND status='done'");
    $bc_done->execute([$current_user]); $bc_done_count = (int)$bc_done->fetchColumn();

    $quota_left = $plan_quota === -1 ? 'Unlimited' : $broadcast_remaining;

    // Grafik 7 hari terakhir
    $chart_labels = []; $chart_sent = []; $chart_recv = [];
    for ($i = 6; $i >= 0; $i--) {
        $date = date('Y-m-d', strtotime("-$i days"));
        $label = date('d/m', strtotime("-$i days"));
        $chart_labels[] = $label;

        $s = $pdo->prepare("SELECT COUNT(*) FROM wa_messages WHERE username=? AND from_me=1 AND DATE(timestamp)=?");
        $s->execute([$current_user, $date]); $chart_sent[] = (int)$s->fetchColumn();

        $r = $pdo->prepare("SELECT COUNT(*) FROM wa_messages WHERE username=? AND from_me=0 AND DATE(timestamp)=?");
        $r->execute([$current_user, $date]); $chart_recv[] = (int)$r->fetchColumn();
    }

    // Riwayat broadcast
    $bc_hist = $pdo->prepare("SELECT schedule_name, scheduled_at, status, total, sent FROM broadcast_schedules WHERE username=? ORDER BY created_at DESC LIMIT 20");
    $bc_hist->execute([$current_user]);
    $bc_rows = $bc_hist->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'total_msg'      => $total_msg,
        'sent_msg'       => $sent_msg,
        'recv_msg'       => $recv_msg,
        'contacts'       => $contact_count,
        'bc_done'        => $bc_done_count,
        'quota_left'     => $quota_left,
        'chart_labels'   => $chart_labels,
        'chart_sent'     => $chart_sent,
        'chart_recv'     => $chart_recv,
        'bc_history'     => $bc_rows,
    ]); exit;
}
// Export langsung (bukan ajax)
if (isset($_GET['export']) && $_GET['export'] == 'contacts') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="contacts_'.date('Ymd').'.csv"');
    $r = $pdo->prepare("SELECT real_number, display_name, remote_jid FROM wa_contacts WHERE username=? ORDER BY display_name ASC");
    $r->execute([$current_user]);
    $out = fopen('php://output','w');
    fputcsv($out, ['Nomor','Nama','JID']);
    foreach ($r->fetchAll() as $row) fputcsv($out, [$row['real_number'],$row['display_name'],$row['remote_jid']]);
    fclose($out); exit;
}
if (isset($_GET['export']) && $_GET['export'] == 'chats') {
    $jid = $_GET['jid']??'';
    if (!$jid) die('JID kosong');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="chat_'.date('Ymd').'.csv"');
    $r = $pdo->prepare("SELECT from_me, message_text, timestamp FROM wa_messages WHERE username=? AND remote_jid=? ORDER BY timestamp ASC");
    $r->execute([$current_user,$jid]);
    $out = fopen('php://output','w');
    fputcsv($out, ['Dari','Pesan','Waktu']);
    foreach ($r->fetchAll() as $row) fputcsv($out, [$row['from_me']?'Saya':'Kontak',$row['message_text'],$row['timestamp']]);
    fclose($out); exit;
}

// =============================================
// TELEGRAM API PROXY
// =============================================
if (!defined('TG_API_BASE')) {
    // Load .env jika getenv tidak tersedia (Apache/PHP-FPM tidak inherit env shell)
    $tgEnvFile = '/var/www/wa-backend/.env';
    $tgEnv = [];
    if (file_exists($tgEnvFile)) {
        foreach (file($tgEnvFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            if (strpos(trim($line), '#') === 0) continue;
            [$k, $v] = array_pad(explode('=', $line, 2), 2, '');
            $tgEnv[trim($k)] = trim($v);
        }
    }
    define('TG_API_BASE', 'http://127.0.0.1:' . ($tgEnv['TG_PORT'] ?? getenv('TG_PORT') ?: '3001'));
    define('TG_API_HEADERS', [
        'Content-Type: application/json',
        'X-Internal-Key: ' . ($tgEnv['INTERNAL_API_KEY'] ?? getenv('INTERNAL_API_KEY') ?: ''),
    ]);
}

function tgProxy($path, $method = 'GET', $body = null, $timeout = 40) {
    $ch = curl_init(TG_API_BASE . $path);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, TG_API_HEADERS);
    curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body ? json_encode($body) : '{}');
    }
    $res = curl_exec($ch);
    curl_close($ch);
    return $res ?: json_encode(['success' => false, 'message' => 'TG backend tidak merespons']);
}

if (isset($_GET['ajax'])) {
    if ($_GET['ajax'] === 'tg_connect') {
        $input = json_decode(file_get_contents('php://input'), true);
        $apiId   = trim($input['apiId']   ?? '');
        $apiHash = trim($input['apiHash'] ?? '');
        $phone   = trim($input['phone']   ?? '');
        if (!$apiId || !$apiHash || !$phone) { echo json_encode(['success' => false, 'message' => 'apiId, apiHash, dan phone diperlukan']); exit; }
        echo tgProxy('/api/connect', 'POST', ['userId' => $current_user, 'apiId' => $apiId, 'apiHash' => $apiHash, 'phone' => $phone], 60);
        exit;
    }
    if ($_GET['ajax'] === 'tg_submit_otp') {
        $input = json_decode(file_get_contents('php://input'), true);
        $code = trim($input['code'] ?? '');
        if (!$code) { echo json_encode(['success' => false, 'message' => 'Kode OTP diperlukan']); exit; }
        echo tgProxy('/api/submit-otp', 'POST', ['userId' => $current_user, 'code' => $code]);
        exit;
    }
    if ($_GET['ajax'] === 'tg_submit_2fa') {
        $input = json_decode(file_get_contents('php://input'), true);
        $password = $input['password'] ?? '';
        if (!$password) { echo json_encode(['success' => false, 'message' => 'Password diperlukan']); exit; }
        echo tgProxy('/api/submit-2fa', 'POST', ['userId' => $current_user, 'password' => $password]);
        exit;
    }
    if ($_GET['ajax'] === 'tg_status') {
        echo tgProxy('/api/check-status?userId=' . urlencode($current_user));
        exit;
    }
    if ($_GET['ajax'] === 'tg_disconnect') {
        echo tgProxy('/api/disconnect', 'POST', ['userId' => $current_user]);
        exit;
    }
    if ($_GET['ajax'] === 'tg_chats') {
        $activeChatId = $_GET['chat_id'] ?? '';
        echo tgProxy('/api/chats?userId=' . urlencode($current_user) . '&activeChatId=' . urlencode($activeChatId));
        exit;
    }
    if ($_GET['ajax'] === 'tg_messages' && isset($_GET['chat_id'])) {
        echo tgProxy('/api/messages?userId=' . urlencode($current_user) . '&chatId=' . urlencode($_GET['chat_id']));
        exit;
    }
    if ($_GET['ajax'] === 'tg_send') {
        $input = json_decode(file_get_contents('php://input'), true);
        $chatId = $input['chatId'] ?? '';
        $text = $input['text'] ?? '';
        $image = $input['image'] ?? '';
        if (!$chatId) { echo json_encode(['success' => false, 'message' => 'chatId diperlukan']); exit; }
        echo tgProxy('/api/send-message', 'POST', ['userId' => $current_user, 'chatId' => $chatId, 'text' => $text, 'image' => $image]);
        exit;
    }
    if ($_GET['ajax'] === 'tg_poll') {
        $chatId = $_GET['chat_id'] ?? '';
        $since = $_GET['since'] ?? '';
        $url = '/api/poll?userId=' . urlencode($current_user);
        if ($chatId) $url .= '&chatId=' . urlencode($chatId);
        if ($since) $url .= '&since=' . urlencode($since);
        echo tgProxy($url);
        exit;
    }
}
?>
