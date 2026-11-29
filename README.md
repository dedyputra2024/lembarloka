# 📚 LembarLoka - Perpustakaan Digital & Tata Kelola Dokumen Interaktif

[![PHP Version](https://img.shields.io/badge/PHP-8.1%2B-blue.svg)](https://www.php.net/)
[![License](https://img.shields.io/badge/License-MIT-green.svg)](LICENSE)
[![Security Audited](https://img.shields.io/badge/Security-Hardened%20%26%20Audited-success.svg)](#keamanan--tata-kelola)
[![Tests Passing](https://img.shields.io/badge/Tests-14%2F14%20Passed-brightgreen.svg)](tests/run_tests.php)

> **LembarLoka** adalah platform web perpustakaan digital modern yang dirancang untuk menyajikan koleksi buku digital interaktif langsung di peramban (tanpa aplikasi tambahan), dengan penegakan tata kelola hak cipta yang ketat (*Draft-First Curation*) serta arsitektur keamanan tingkat enterprise.

---

## 🌟 Fitur Utama

### 📖 1. Pengalaman Membaca Interaktif (Reader)
- **Flipbook & Vertical Flow Reader:** Akses membaca dokumen digital secara langsung menggunakan viewer berbasis [PDF.js](https://mozilla.github.io/pdf.js/) yang responsif.
- **Lazy Rendering & Memory Optimization:** Pemanfaatan `IntersectionObserver` untuk memuat halaman secara efisien pada perangkat dengan keterbatasan memori.
- **Pencarian & Kurasi Cepat:** Filter koleksi berbasis kategori, kata kunci, tajuk subjek, hingga tahun terbit.

### 🛡️ 2. Tata Kelola Hak Cipta (*Draft-First Governance*)
- **Alur Kurasi Ketat:** Setiap dokumen baru yang diunggah secara default masuk ke status `Draft` dan tidak dapat diakses oleh publik.
- **Verifikasi Hak Publikasi:** Dokumen hanya dapat diterbitkan (`Published`) setelah bukti izin/lisensi diisi dan diverifikasi oleh staf kurator (Pustakawan/Admin).
- **Integritas Berkas SHA-256:** Validasi checksum otomatis saat berkas diunggah serta fitur audit integritas berkas untuk mencegah kerusakan/manipulasi dokumen di penyimpanan.
- **Deteksi Duplikasi Cerdas:** Mencegah redundansi koleksi dengan memeriksa kesamaan judul, ISBN, dan hash isi dokumen.

### 🔒 3. Arsitektur Keamanan Teruji (*Hardened Security*)
- **Role-Based Access Control (RBAC):** Pemisahan hak akses antara publik (*Guest*), staf kurator (*Pustakawan*), dan pengelola sistem (*Admin*).
- **Proteksi CSRF & Rotasi Sesi:** Token CSRF dinamis pada semua endpoint mutasi state (`POST`) serta regenerasi ID sesi otomatis saat login dan logout.
- **Validasi Berkas Mendalam:** Pemindaian konten biner PDF untuk memblokir kode berbahaya tertanam (`/JavaScript`, `/Launch`, exploit payload) serta sanitasi sampul via pemrosesan ulang gambar GD.
- **Atomic File Lock:** Seluruh mutasi metadata data lokal menggunakan penguncian berkas `.lock` (`flock(LOCK_EX)`) demi mencegah *race condition*.
- **Audit Log Append-Only:** Seluruh aktivitas operasional dan insiden keamanan dicatat secara otomatis dalam format log bulanan NDJSON yang dapat diekspor.
- **Rate Limiting:** Proteksi serangan *brute force* pada login staf dan spam formulir pengaduan pembaca.

---

## 🛠️ Tech Stack

- **Backend:** PHP 8.x (Native & Modular Architecture)
- **Frontend:** Vanilla JavaScript (ES6+), HTML5 Semantik, Modern CSS & Tailwind utility concepts
- **PDF Engine:** Mozilla PDF.js & Canvas API
- **Penyimpanan:** Flat-File JSON Engine dengan *Atomic Lock mechanism*
- **Server Support:** Apache / LiteSpeed (dengan dukungan konfigurasi `.htaccess`)

---

## 🚀 Panduan Memulai Cepat (Local Development)

### 1. Prasyarat
- PHP 8.1 atau lebih tinggi dengan ekstensi aktif:
  - `fileinfo`
  - `gd`
  - `zip`
  - `openssl`
- Web server (Laragon, XAMPP, atau PHP Built-in Server).

### 2. Instalasi
Clone repositori ke direktori web server Anda:
```bash
git clone https://github.com/username-kamu/lembarloka.git
cd lembarloka
```

### 3. Inisialisasi Akun Staf (Admin & Pustakawan)
Sistem LembarLoka tidak menyertakan password hardcoded di dalam repositori. Jalankan perintah CLI berikut untuk membuat akun awal:

```bash
# Inisialisasi akun Administrator
php scripts/init_staff.php --username=admin --role=admin --name="Admin Perpustakaan" --password=PasswordKuat2026

# Inisialisasi akun Pustakawan
php scripts/init_staff.php --username=pustakawan --role=pustakawan --name="Pustakawan Kurator" --password=PasswordPustaka2026
```

### 4. Menjalankan Server Lokal
Jika menggunakan server bawaan PHP:
```bash
php -S 127.0.0.1:8000
```
Buka peramban Anda di `http://127.0.0.1:8000`.

---

## 🧪 Pengujian Otomatis (*Automated Staging Tests*)

LembarLoka dilengkapi dengan *test suite* mandiri yang menguji integritas API, keamanan autentikasi, serta siklus hidup dokumen secara terisolasi tanpa memengaruhi data produksi lokal:

```bash
php tests/run_tests.php
```

**Cakupan Pengujian (14 Skenario):**
- ✔️ `SEC-03 / UAT-05`: Bootstrap autentikasi aman & rotasi sesi.
- ✔️ `UAT-02 / UAT-03`: Penegakan otorisasi peran tamu dan staf (RBAC).
- ✔️ `SEC-07 / OPS-01`: Pencegahan injeksi payload/JavaScript pada PDF & validasi batas ukuran file.
- ✔️ `FUN-06 / FUN-07`: Alur kurasi Draft, validasi ISBN, dan *optimistic locking*.
- ✔️ `SEC-08 / DATA-02`: Backup & Restore ZIP v2 dengan perlindungan *path traversal*.
- ✔️ `DATA-04`: Deteksi kerusakan berkas via SHA-256 integrity check.
- ✔️ `DATA-05`: Verifikasi pencatatan audit log append-only.

---

## 📦 Deployment ke Cloud / Shared Hosting

Untuk menyinkronkan berkas runtime ke hosting produksi secara aman tanpa mengekspos kredensial ke Git:

1. Salin template konfigurasi:
   ```bash
   cp .deploy.env.example .lembarloka.env
   ```
2. Isi informasi host FTPS, username, dan password hosting pada file `.lembarloka.env` (file ini otomatis diabaikan oleh Git).
3. Jalankan skrip sinkronisasi otomatis:
   ```bash
   python deploy_live.py --cleanup-remote
   ```

---

## 📄 Lisensi & Hak Cipta

Proyek ini dikembangkan untuk kebutuhan akses literasi digital terbuka. Hak cipta dokumen dan buku digital yang ada di dalam repositori sepenuhnya milik masing-masing penulis/penerbit sesuai lisensi yang tertera pada setiap metadata karya.

Dikembangkan dengan dedikasi untuk ekosistem literasi digital yang aman dan akuntabel.
