#!/bin/bash
# ============================================================
#  Sapaklien — Installer Otomatis
#  Jalankan sebagai root: bash install.sh
# ============================================================
set -e

RED='\033[0;31m'; GREEN='\033[0;32m'; YELLOW='\033[1;33m'; NC='\033[0m'
info()  { echo -e "${GREEN}[INFO]${NC} $1"; }
warn()  { echo -e "${YELLOW}[WARN]${NC} $1"; }
error() { echo -e "${RED}[ERROR]${NC} $1"; exit 1; }

[ "$EUID" -ne 0 ] && error "Jalankan sebagai root: sudo bash install.sh"

# ── 1. Input konfigurasi ──────────────────────────────────
echo ""
echo "========================================"
echo "   SAPAKLIEN — Setup Konfigurasi"
echo "========================================"
read -p "Domain / IP VPS (contoh: sapaklien.com): " DOMAIN
read -p "MySQL root password: " MYSQL_ROOT_PASS
read -p "Nama database baru (default: db_website): " DB_NAME
DB_NAME=${DB_NAME:-db_website}
read -p "Username database baru (default: sapaklien_user): " DB_USER
DB_USER=${DB_USER:-sapaklien_user}
read -p "Password database baru: " DB_PASS
read -p "Port Node.js backend (default: 3000): " NODE_PORT
NODE_PORT=${NODE_PORT:-3000}
echo ""

# ── 2. Update & install dependensi sistem ────────────────
info "Mengupdate sistem..."
apt-get update -qq

info "Menginstall Nginx, PHP, MySQL, Node.js, PM2, unzip..."
apt-get install -y -qq nginx mysql-server php8.2-fpm php8.2-mysql php8.2-sqlite3 \
    php8.2-curl php8.2-mbstring php8.2-xml unzip curl

# Node.js 20 LTS
if ! command -v node &>/dev/null; then
    curl -fsSL https://deb.nodesource.com/setup_20.x | bash -
    apt-get install -y -qq nodejs
fi

# PM2
if ! command -v pm2 &>/dev/null; then
    npm install -g pm2 -q
fi

# ── 3. Setup MySQL ────────────────────────────────────────
info "Membuat database MySQL..."
mysql -u root -p"$MYSQL_ROOT_PASS" <<SQL
CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost';
FLUSH PRIVILEGES;
SQL

# ── 4. Deploy file aplikasi ───────────────────────────────
info "Menyalin file aplikasi..."
WEB_DIR="/var/www/html"
BACKEND_DIR="/var/www/wa-backend"

mkdir -p "$WEB_DIR/uploads" "$BACKEND_DIR"

# Salin file web (dari direktori installer)
SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
cp -r "$SCRIPT_DIR/html/." "$WEB_DIR/"
cp -r "$SCRIPT_DIR/wa-backend/." "$BACKEND_DIR/"

# Hapus node_modules lama jika ada, install ulang
rm -rf "$BACKEND_DIR/node_modules"

# ── 5. Konfigurasi .env backend ───────────────────────────
info "Menulis konfigurasi .env..."
cat > "$BACKEND_DIR/.env" <<ENV
PORT=$NODE_PORT
DB_HOST=127.0.0.1
DB_USER=$DB_USER
DB_PASS=$DB_PASS
DB_NAME=$DB_NAME
ENV

# ── 6. Install Node.js dependencies ──────────────────────
info "Menginstall Node.js dependencies..."
cd "$BACKEND_DIR"
npm install --omit=dev -q

# ── 7. Jalankan backend dengan PM2 ───────────────────────
info "Menjalankan backend dengan PM2..."
pm2 delete sapaklien-backend 2>/dev/null || true
pm2 start server.js --name sapaklien-backend --cwd "$BACKEND_DIR"
pm2 save
pm2 startup systemd -u root --hp /root | tail -1 | bash || true

# ── 8. Permission file ────────────────────────────────────
info "Mengatur permission..."
chown -R www-data:www-data "$WEB_DIR"
chmod -R 755 "$WEB_DIR"
chmod -R 777 "$WEB_DIR/uploads"
chown -R root:root "$BACKEND_DIR"

# ── 9. Konfigurasi Nginx ──────────────────────────────────
info "Mengkonfigurasi Nginx..."
cat > /etc/nginx/sites-available/sapaklien <<NGINX
server {
    listen 80;
    server_name $DOMAIN;
    root /var/www/html;
    index index.php index.html;

    client_max_body_size 20M;

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
        include fastcgi_params;
    }

    location /api/ {
        proxy_pass http://127.0.0.1:$NODE_PORT;
        proxy_http_version 1.1;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection 'upgrade';
        proxy_set_header Host \$host;
        proxy_cache_bypass \$http_upgrade;
    }

    location ~ /\.ht { deny all; }
}
NGINX

ln -sf /etc/nginx/sites-available/sapaklien /etc/nginx/sites-enabled/
rm -f /etc/nginx/sites-enabled/default
nginx -t && systemctl reload nginx

# ── 10. Setup database tabel ─────────────────────────────
info "Membuat tabel database..."
mysql -u "$DB_USER" -p"$DB_PASS" "$DB_NAME" <<SQL
CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(100) NOT NULL UNIQUE,
    email VARCHAR(150) NOT NULL UNIQUE,
    password VARCHAR(255) NOT NULL,
    role ENUM('admin','user') DEFAULT 'user',
    apikey_quota INT DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS wa_bot_settings (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(100) NOT NULL UNIQUE,
    api_url VARCHAR(255) DEFAULT 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions',
    api_keys TEXT DEFAULT '',
    model VARCHAR(100) DEFAULT 'gemini-2.5-flash',
    system_prompt TEXT DEFAULT '',
    knowledge_base TEXT DEFAULT '',
    delay_read VARCHAR(20) DEFAULT '1-3',
    delay_typing VARCHAR(20) DEFAULT '2-10',
    is_active TINYINT(1) DEFAULT 0
);

CREATE TABLE IF NOT EXISTS wa_contacts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(100) NOT NULL,
    remote_jid VARCHAR(100) NOT NULL,
    contact_name VARCHAR(200) DEFAULT '',
    real_number VARCHAR(50) DEFAULT '',
    UNIQUE KEY uniq_user_jid (username, remote_jid)
);

CREATE TABLE IF NOT EXISTS wa_messages (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(100) NOT NULL,
    remote_jid VARCHAR(100) NOT NULL,
    message TEXT,
    from_me TINYINT(1) DEFAULT 0,
    is_read TINYINT(1) DEFAULT 0,
    media_url VARCHAR(500) DEFAULT '',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_user_jid (username, remote_jid)
);

CREATE TABLE IF NOT EXISTS internal_messages (
    id INT AUTO_INCREMENT PRIMARY KEY,
    sender VARCHAR(100) NOT NULL,
    receiver VARCHAR(100) NOT NULL,
    message TEXT,
    is_read TINYINT(1) DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS apikey_pool (
    id INT AUTO_INCREMENT PRIMARY KEY,
    api_key VARCHAR(255) NOT NULL UNIQUE,
    assigned_to VARCHAR(100) DEFAULT NULL
);

CREATE TABLE IF NOT EXISTS login_logs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(100),
    ip VARCHAR(50),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
SQL

# Buat akun admin default
ADMIN_HASH=$(php -r "echo password_hash('admin123', PASSWORD_DEFAULT);")
mysql -u "$DB_USER" -p"$DB_PASS" "$DB_NAME" <<SQL
INSERT IGNORE INTO users (username, email, password, role)
VALUES ('admin', 'admin@$DOMAIN', '$ADMIN_HASH', 'admin');
SQL

# ── Selesai ───────────────────────────────────────────────
echo ""
echo -e "${GREEN}========================================"
echo "   INSTALASI SELESAI!"
echo "========================================${NC}"
echo ""
echo -e "  URL Aplikasi : ${YELLOW}http://$DOMAIN${NC}"
echo -e "  Admin Panel  : ${YELLOW}http://$DOMAIN/panel/admin.php${NC}"
echo -e "  Login Web    : username: ${YELLOW}admin${NC}  password: ${YELLOW}admin123${NC}"
echo ""
echo -e "${RED}  ⚠ Segera ganti password admin setelah login!${NC}"
echo ""
