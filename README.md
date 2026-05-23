# Sapaklien — Panduan Instalasi Docker Compose

Aplikasi SaaS chatbot multi-platform (WhatsApp & Telegram) dengan frontend PHP, dua backend Node.js, dan database MySQL.

## Struktur Proyek

```
/
├── html/               # Frontend PHP (Apache)
├── wa-backend/         # Backend WhatsApp (Node.js, port 3000)
├── tg-backend/         # Backend Telegram (Node.js, port 3001)
├── init.sql            # Inisialisasi database
├── docker-compose.yml  # Konfigurasi Docker Compose
└── README.md
```

## Prasyarat

- [Docker](https://docs.docker.com/get-docker/) versi 24+
- [Docker Compose](https://docs.docker.com/compose/install/) versi 2.20+

## Langkah Instalasi

### 1. Clone / Ekstrak Proyek

```bash
unzip sapaklien.zip -d sapaklien
cd sapaklien
```

### 2. Konfigurasi Environment

**wa-backend:**
```bash
cp wa-backend/.env.example wa-backend/.env
nano wa-backend/.env
```

**tg-backend:**
```bash
cp tg-backend/.env.example tg-backend/.env
nano tg-backend/.env
```

Isi nilai berikut di kedua file `.env`:

| Variabel | Keterangan |
|---|---|
| `DB_HOST` | Biarkan `db` (nama service Docker) |
| `DB_USER` | Username database |
| `DB_PASS` | Password database |
| `DB_NAME` | Nama database (default: `db_website`) |
| `INTERNAL_API_KEY` | Secret key acak untuk komunikasi internal |
| `ALLOWED_ORIGIN` | Domain frontend, contoh: `https://yourdomain.com` |

Khusus `wa-backend/.env`, isi juga:

| Variabel | Keterangan |
|---|---|
| `VAPID_PUBLIC_KEY` | Generate dengan `npx web-push generate-vapid-keys` |
| `VAPID_PRIVATE_KEY` | (sama seperti di atas) |
| `VAPID_EMAIL` | Email untuk Web Push |
| `MAIL_HOST` | SMTP host (contoh: `smtp.gmail.com`) |
| `MAIL_USER` | Email pengirim |
| `MAIL_PASS` | App password Gmail |
| `TRIPAY_API_KEY` | API key Tripay (opsional, untuk payment) |

### 3. Konfigurasi `html/db.php`

Pastikan path `.env` di `html/db.php` mengarah ke `/var/www/wa-backend/.env`:

```php
loadEnv('/var/www/wa-backend/.env');
```

> Jika menggunakan Docker, path ini sudah benar karena volume di-mount ke `/var/www/html`.

### 4. Jalankan Docker Compose

```bash
docker compose up -d --build
```

Perintah ini akan:
- Membangun image untuk `wa-backend` dan `tg-backend`
- Menjalankan MySQL dan mengeksekusi `init.sql` secara otomatis
- Menjalankan PHP dengan Apache
- Menginstall dependensi Composer secara otomatis

### 5. Verifikasi

Cek status semua container:
```bash
docker compose ps
```

Lihat log:
```bash
docker compose logs -f
```

Akses aplikasi:
- **Frontend PHP:** http://localhost
- **WA Backend API:** http://localhost:3000
- **TG Backend API:** http://localhost:3001

---

## Perintah Berguna

| Perintah | Fungsi |
|---|---|
| `docker compose up -d` | Jalankan semua service |
| `docker compose down` | Hentikan semua service |
| `docker compose down -v` | Hentikan + hapus volume (data DB hilang!) |
| `docker compose restart wa-backend` | Restart service tertentu |
| `docker compose logs -f wa-backend` | Lihat log wa-backend |
| `docker compose exec db mysql -u root -p` | Masuk ke MySQL |

---

## Konfigurasi Nginx (Opsional, untuk Production)

Jika menggunakan Nginx sebagai reverse proxy di depan Docker:

```nginx
server {
    listen 80;
    server_name yourdomain.com;

    location / {
        proxy_pass http://localhost:80;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
    }

    location /wa-api/ {
        proxy_pass http://localhost:3000/;
    }

    location /tg-api/ {
        proxy_pass http://localhost:3001/;
    }
}
```

---

## Troubleshooting

**Container PHP gagal start (Composer error):**
```bash
docker compose exec php bash
cd /var/www/html && composer install
```

**Database tidak terhubung:**
- Pastikan `DB_HOST=db` di file `.env` (bukan `localhost`)
- Tunggu beberapa detik setelah `docker compose up`, MySQL butuh waktu inisialisasi

**Generate VAPID Keys:**
```bash
npx web-push generate-vapid-keys
```

**Reset database (hapus semua data):**
```bash
docker compose down -v
docker compose up -d
```

---

## Catatan Keamanan

- Jangan commit file `.env` ke repository
- Ganti semua nilai default (`yourpassword`, `your_random_secret_key_here`) sebelum deploy
- Gunakan HTTPS di production
- Aktifkan firewall dan batasi akses port 3000/3001 hanya dari internal
