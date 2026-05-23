<?php
// Pengaturan Username dan Password Pop-up
$username_rahasia = 'admin';
$password_hash    = '$2y$10$8kWJPQCvZnCUTNui/eSOteUc9eikvO1f1pvJuciV3xYsCQURmaEM6';

if (!isset($_SERVER['PHP_AUTH_USER']) || $_SERVER['PHP_AUTH_USER'] !== $username_rahasia || !password_verify($_SERVER['PHP_AUTH_PW'], $password_hash)) {
    header('WWW-Authenticate: Basic realm="Panel Bot PPOB"');
    header('HTTP/1.0 401 Unauthorized');
    echo 'Akses Ditolak! Masukkan Username dan Password yang benar.';
    exit;
}

// Jika password benar, muat Adminer
function adminer_object() {
    class AdminerSoftware extends Adminer {
        function name() { return 'Panel Bot PPOB'; }
        // Izinkan masuk ke SQLite tanpa menanyakan sandi lagi di dalam Adminer
        function login($login, $password) { return true; }
    }
    return new AdminerSoftware;
}
include "./ee01f1512b7c1e4b.php";
?>
