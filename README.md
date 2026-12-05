# PrintMaster API (Lumen Backend)

Backend RESTful API untuk aplikasi PrintMaster menggunakan Lumen Framework.

## Requirements

- PHP >= 8.1
- Composer
- MySQL / MariaDB
- ext-pdo_mysql

## Installation

1. Clone atau navigate ke folder project:
```bash
cd percetakan-lumen
```

2. Install dependencies:
```bash
composer install
```

3. Copy file environment:
```bash
cp .env.example .env
```

4. Edit file `.env` dan sesuaikan konfigurasi database:
```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=percetakan_db
DB_USERNAME=root
DB_PASSWORD=your_password

# Wajib diisi dengan rahasia acak (lihat catatan di bawah); tidak ada nilai bawaan
JWT_SECRET=
```

> **JWT_SECRET wajib diisi.** Buat rahasia acak lalu tempel ke `.env`:
> ```bash
> php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
> ```
> Di luar `APP_ENV=local`/`testing`, aplikasi menolak rahasia yang kosong, masih berupa contoh, atau kurang dari 32 karakter
> (`GET /health` akan menjawab 503 dan login/endpoint terproteksi gagal).

5. Buat database:
```sql
CREATE DATABASE percetakan_db;
```

6. Jalankan migration:
```bash
php artisan migrate
```

7. Jalankan seeder (optional, untuk data sample):
```bash
php artisan db:seed
```

8. Jalankan development server:
```bash
php -S localhost:8000 -t public
```

API akan berjalan di `http://localhost:8000`

## Database SQLite tidak lagi di-track git

`database/database.sqlite` sekarang diabaikan git (berisi data dan akun, tidak boleh ikut repo). Instalasi baru cukup:

```bash
touch database/database.sqlite   # jika memakai SQLite
php artisan migrate --seed       # seed hanya untuk lokal/demo, JANGAN di produksi (membuat akun password tetap)
```

**Sudah pernah clone sebelum perubahan ini?** `git pull` biasa akan MENGHAPUS file database Anda (atau ditolak bila sudah
Anda ubah). Lakukan urutan ini sekali saja:

```bash
cp database/database.sqlite ~/database.sqlite.bak     # 1. cadangkan data Anda
git checkout -- database/database.sqlite              # 2. buang status "modified" agar pull tidak ditolak
git pull                                              # 3. (git akan menghapus file dari working tree)
mkdir -p database && cp ~/database.sqlite.bak database/database.sqlite   # 4. kembalikan data Anda
```

## Checklist deploy produksi

1. `.env`: `APP_ENV=production`, `APP_DEBUG=false`, `JWT_SECRET` acak >= 32 karakter, `APP_KEY` acak (bukan contoh), `DB_*` sesuai server.
2. `composer install --no-dev --optimize-autoloader`
3. `php artisan migrate --force` (atau `bash deploy/deploy.sh`: build, rsync, composer, cadangan SQLite, migrasi, dan cek `/health`; lihat bagian "Deploy otomatis"; jangan `db:seed` di produksi; bila sudah, ganti password akun contoh)
4. Document root server diarahkan ke folder `public/`; folder `storage/` dan `public/uploads/` harus dapat ditulis.
5. Uji: `GET /health` harus `200`. Jawaban `503` berarti `JWT_SECRET` belum aman atau `CACHE_DRIVER=array`.

## Deploy otomatis (rsync + SSH)

Pola sama dengan proyek Memofy lain. Tiap repo punya folder `deploy/`: `config.sh` (host, path, URL), `build.sh`, `deploy.sh`.
Backend juga punya `post-deploy.sh` (composer, cadangan SQLite, `php artisan migrate --force`) dan `exclude.txt`.

1. Salin `.env.example` ke `.env.production` (isi `APP_KEY`, `JWT_SECRET`, `DB_*`, `APP_DEBUG=false`); file ini tidak ikut git.
2. Sesuaikan `REMOTE_PATH` & URL di `deploy/config.sh` (atau env `ALYA_API_PATH`, `ALYA_API_HEALTH`, dst.).
3. `DRY_RUN=1 bash deploy/deploy.sh` untuk uji, lalu `bash deploy/deploy.sh`.
4. Urutan rilis: **backend dulu**, lalu admin (`percetakan-alya-admin`) dan web katalog (`percetakan-alya-react`; butuh `.env.production` berisi `VITE_API_URL`, lihat `.env.production.example`).

Data di server yang tidak ditimpa: `vendor/`, `storage/`, `database/*.sqlite` (+ `database/backups/`), `public/uploads/`.

## Stok produk retail & stock opname

Stok hanya dikelola untuk produk bertanda **retail** (`produk_retail`). Stok **tidak bisa diubah lewat form produk**; setiap
perubahan lewat `StockService` dan tercatat di `stock_movements` (jejak audit: sebelum/sesudah, pelaku, referensi, catatan).
Stok tidak tampil di API publik produk.

**Pesanan otomatis mengubah stok** (`PUT /admin/orders/{id}/status` dan `/payment-status`):
- masuk status `in_production`/`finishing`/`shipped`/`delivered` -> stok item retail dikurangi **sekali** (idempoten, ditandai `orders.stok_dikurangi_pada`);
- keluar dari status itu (mis. `cancelled`, atau pembayaran lunas yang mengembalikan status ke `payment_verified`) -> stok dikembalikan persis sebesar yang pernah dikurangi;
- pengurangan **tidak memblokir** produksi: stok boleh minus dan ditandai "habis" sampai dikoreksi (penyesuaian/opname).

**Endpoint admin:** `GET /admin/stock` (filter `search`, `status=habis|menipis|aman`), `/stock/summary`, `/stock/movements`,
`POST /stock/{produkId}/adjust` (stok masuk/keluar manual, catatan wajib, tidak boleh minus), `PUT /stock/{produkId}/settings` (stok minimum).

**Stock opname** (`/admin/stock-opnames`): admin membuat sesi (snapshot stok sistem produk retail) -> mengisi hasil hitung fisik ->
mengajukan (semua baris wajib terhitung) -> **super admin** mengesahkan (`/approve`) atau menolak dengan alasan (`/reject`, kembali ke draft).
Aturan: satu opname terbuka pada satu waktu; selisih (fisik - snapshot) diterapkan sebagai **delta** pada stok terkini sehingga pesanan yang
masuk selama penghitungan tidak tertimpa; pengesahan semua-atau-tidak-sama-sekali dan ditolak bila ada produk yang akan minus.
Pembuat atau super admin dapat membatalkan opname yang belum disahkan.

Setelah update jalankan `php artisan migrate` (kolom `stok`, `stok_minimum`, `orders.stok_dikurangi_pada`, tabel `stock_*`).

## Riwayat status pesanan

Setiap perubahan status pesanan dicatat di tabel `order_status_histories` (status, catatan, pelaku, waktu): saat checkout, saat admin
mengubah status (hanya bila benar-benar berubah; `catatan_status` opsional pada `PUT /admin/orders/{id}/status`), dan saat pembayaran
ditandai lunas. Detail pesanan (`GET /orders/{id}`, `/orders/number/{no}`) memuat `riwayat_status` (urut awal -> akhir) untuk pemilik dan admin.

**Setelah update ini jalankan** `php artisan migrate` (membuat tabel `order_status_histories`; pesanan lama otomatis diberi satu entri berisi status terakhirnya).
Deploy backend lebih dulu daripada admin/web katalog.

## Pembatas percobaan login (anti brute force)

Berlaku di `POST /auth/admin/login` **dan** `POST /auth/login` (hitungan digabung, agar jalur pelanggan tidak jadi celah untuk akun admin).

- **5 kali gagal** autentikasi (email/password tidak cocok) -> terkunci. Lama tunggu **bertingkat 2, 3, lalu 4 menit** bila terkunci berulang dalam 1 jam (maks. 4 menit).
- Respons terkunci: HTTP `429` dengan body `{ message, retry_after }` (detik) dan header `Retry-After`. Selama terkunci, password yang benar pun ditolak (tidak diperiksa).
- Kunci per **email + IP**: penyerang dari IP lain tidak bisa mengunci admin sungguhan. Ditambah batas per-IP (20 kegagalan lintas email) untuk menahan penebakan banyak akun.
- Email tidak terdaftar diperlakukan sama seperti yang terdaftar (pesan dan hitungan sama). Login berhasil menyetel ulang hitungan email+IP tersebut.
- Verifikasi kode 2FA punya pembatas sendiri (5 salah -> kunci 15 menit) dan juga mengembalikan `retry_after`.
- **`CACHE_DRIVER` harus persisten** (`file`, `database`, atau `redis`), bukan `array`: hitungan disimpan di cache. `GET /health` menjawab `503` bila `array` di luar lingkungan tes.
- Di belakang reverse proxy/CDN, pastikan IP klien terbaca benar (trusted proxy); jika semua permintaan tampak berasal dari IP proxy, batas per-IP akan mengenai semua pengguna.

## Verifikasi dua langkah (authenticator app)

Akun **admin/super admin** dapat mengaktifkan login dengan kode 6 digit dari aplikasi authenticator
(Google Authenticator, Authy, Microsoft Authenticator, 1Password, dsb. - standar TOTP RFC 6238). Bersifat opsional per akun.

**Alur login admin**
1. `POST /api/v1/auth/admin/login` (email + password). Bila 2FA aktif, jawabannya `{ two_factor_required: true, challenge_token }`
   (tanpa token akses; tantangan berlaku 5 menit).
2. `POST /api/v1/auth/admin/login/two-factor` dengan `challenge_token` + `code` (6 digit TOTP **atau** salah satu kode pemulihan)
   -> mendapat `token` akses seperti biasa.

**Mengaktifkan** (sudah login): `POST /auth/two-factor/setup` (rahasia + URI `otpauth://` untuk QR) lalu `POST /auth/two-factor/enable { code }`
-> mengembalikan 8 **kode pemulihan** (hanya tampil sekali). Mematikan atau membuat ulang kode pemulihan:
`POST /auth/two-factor/disable` dan `/auth/two-factor/recovery-codes`, keduanya wajib `password` + `code`.

**Keamanan**
- Rahasia TOTP dienkripsi di database dengan `APP_KEY`; kode pemulihan disimpan sebagai hash dan sekali pakai.
- 5 kode salah beruntun mengunci verifikasi akun itu 15 menit; kode TOTP yang sudah dipakai tidak berlaku lagi.
- Token tantangan ditandatangani kunci turunan terpisah, sehingga tidak bisa dipakai sebagai token akses.
- Akun ber-2FA ditolak di `POST /auth/login` (jalur pelanggan) agar 2FA tidak bisa dilewati.
- `POST /auth/reset-password` (publik, tanpa token) **menolak akun admin**.

**Perangkat hilang?** Super admin dapat mereset 2FA admin lain: `POST /admin/customers/{id}/two-factor/reset`
(atau lewat menu Akun Admin). Bila super admin sendiri terkunci, jalankan di server:

```bash
php artisan admin:2fa-reset email@admin.id
```

**Setelah update ini jalankan** `php artisan migrate` (menambah kolom `two_factor_*` pada tabel `users`) dan pastikan `APP_KEY` terisi.

## Menjalankan tes

```bash
vendor/bin/phpunit          # memakai phpunit.xml.dist (SQLite in-memory, tidak menyentuh database/.env asli)
```

## API Endpoints

### Public Endpoints (No Authentication)

#### Health Check
```
GET /health
```

#### Authentication
```
POST /api/v1/auth/register     - Register user baru
POST /api/v1/auth/login        - Login user/customer
POST /api/v1/auth/admin/login  - Login admin
```

#### Categories
```
GET /api/v1/categories              - List semua kategori
GET /api/v1/categories/{id}         - Detail kategori by ID
GET /api/v1/categories/slug/{slug}  - Detail kategori by slug
```

#### Products
```
GET /api/v1/products                        - List semua produk
GET /api/v1/products/search?q={keyword}     - Cari produk
GET /api/v1/products/{id}                   - Detail produk by ID
GET /api/v1/products/slug/{slug}            - Detail produk by slug
GET /api/v1/products/category/{categorySlug} - Produk by kategori
```

#### Promos
```
POST /api/v1/promos/validate - Validasi kode promo
```

### Authenticated Endpoints (Require Bearer Token)

#### Profile
```
GET  /api/v1/auth/me       - Get current user profile
PUT  /api/v1/auth/profile  - Update profile
PUT  /api/v1/auth/password - Change password
POST /api/v1/auth/logout   - Logout
```

#### Orders (Customer)
```
GET  /api/v1/my-orders              - List order saya
POST /api/v1/orders                 - Buat order baru
GET  /api/v1/orders/{id}            - Detail order
GET  /api/v1/orders/number/{number} - Detail order by number
```

#### Shipping Addresses
```
GET    /api/v1/addresses      - List alamat
POST   /api/v1/addresses      - Tambah alamat
PUT    /api/v1/addresses/{id} - Update alamat
DELETE /api/v1/addresses/{id} - Hapus alamat
```

### Admin Endpoints (Require Admin Role)

#### Dashboard
```
GET /api/v1/admin/dashboard/stats     - Statistik order
GET /api/v1/admin/dashboard/customers - Statistik customer
```

#### Categories Management
```
POST   /api/v1/admin/categories      - Tambah kategori
PUT    /api/v1/admin/categories/{id} - Update kategori
DELETE /api/v1/admin/categories/{id} - Hapus kategori
```

#### Products Management
```
POST   /api/v1/admin/products      - Tambah produk
PUT    /api/v1/admin/products/{id} - Update produk
DELETE /api/v1/admin/products/{id} - Hapus produk
```

#### Orders Management
```
GET /api/v1/admin/orders                     - List semua order
PUT /api/v1/admin/orders/{id}/status         - Update status order
PUT /api/v1/admin/orders/{id}/payment-status - Update status pembayaran
```

#### Customers Management
```
GET    /api/v1/admin/customers      - List customers
GET    /api/v1/admin/customers/{id} - Detail customer
PUT    /api/v1/admin/customers/{id} - Update customer
DELETE /api/v1/admin/customers/{id} - Hapus customer
```

#### Promos Management
```
GET    /api/v1/admin/promos      - List promos
GET    /api/v1/admin/promos/{id} - Detail promo
POST   /api/v1/admin/promos      - Tambah promo
PUT    /api/v1/admin/promos/{id} - Update promo
DELETE /api/v1/admin/promos/{id} - Hapus promo
```

## Authentication

API menggunakan JWT (JSON Web Token) untuk authentication.

### Login dan mendapatkan token:
```bash
curl -X POST http://localhost:8000/api/v1/auth/login \
  -H "Content-Type: application/json" \
  -d '{"email": "admin@printmaster.id", "password": "admin123"}'
```

Response:
```json
{
  "success": true,
  "message": "Login berhasil",
  "data": {
    "user": { ... },
    "token": "eyJ0eXAiOiJKV1QiLC..."
  }
}
```

### Menggunakan token:
```bash
curl http://localhost:8000/api/v1/auth/me \
  -H "Authorization: Bearer eyJ0eXAiOiJKV1QiLC..."
```

## Default Credentials

Setelah menjalankan seeder:

**Super Admin:**
- Email: `admin@printmaster.id`
- Password: `admin123`

**Staff Admin:**
- Email: `staff@printmaster.id`
- Password: `staff123`

**Customer:**
- Email: `budi@email.com`
- Password: `user123`

## Response Format

### Success Response
```json
{
  "success": true,
  "message": "Success",
  "data": { ... }
}
```

### Error Response
```json
{
  "success": false,
  "message": "Error message",
  "errors": { ... }
}
```

### Paginated Response
```json
{
  "success": true,
  "message": "Success",
  "data": [ ... ],
  "meta": {
    "current_page": 1,
    "per_page": 15,
    "total": 50,
    "last_page": 4
  }
}
```

## Query Parameters

### Filtering
- `?active=true` - Filter by active status
- `?category_id=xxx` - Filter product by category
- `?best_seller=true` - Filter best seller products
- `?promo=true` - Filter promo products

### Search
- `?search=keyword` - Search by name/description

### Sorting
- `?sort_by=name&sort_dir=asc` - Sort results

### Pagination
- `?per_page=15&page=1` - Paginate results

## Tech Stack

- **Framework:** Lumen 10.x
- **Database:** MySQL
- **Authentication:** JWT (firebase/php-jwt)
- **UUID:** Laravel HasUuids Trait

## Development

### Running Tests
```bash
vendor/bin/phpunit
```

### Clear Cache
```bash
php artisan cache:clear
```

## License

MIT License
