# 📚 LembarLoka - Perpustakaan Digital & Tata Kelola Dokumen Interaktif

[![PHP Version](https://img.shields.io/badge/PHP-8.1%2B-blue.svg)](https://www.php.net/)
[![React](https://img.shields.io/badge/React-18.3-61DAFB?logo=react&logoColor=white)](https://react.dev/)
[![Vite](https://img.shields.io/badge/Vite-5.4-646CFF?logo=vite&logoColor=white)](https://vitejs.dev/)
[![Tailwind CSS](https://img.shields.io/badge/Tailwind_CSS-3.4-06B6D4?logo=tailwindcss&logoColor=white)](https://tailwindcss.com/)
[![Accessibility](https://img.shields.io/badge/Accessibility-WCAG%202.1%20AA-orange.svg)](#-4-fitur-aksesibilitas-inklusif-disabilitas--ramah-baca)
[![License](https://img.shields.io/badge/License-MIT-green.svg)](LICENSE)
[![Security Audited](https://img.shields.io/badge/Security-Hardened%20%26%20Audited-success.svg)](#-3-arsitektur-keamanan-teruji-hardened-security)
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

### ♿ 4. Fitur Aksesibilitas Inklusif (Disabilitas & Ramah Baca)
- **Skala Ukuran Teks Fleksibel:** Pengaturan perbesaran teks dinamis (Kecil, Normal 100%, Besar 120%, hingga Sangat Besar 140%).
- **Mode Kontras Tinggi & Tema Visual:** Pilihan tema ramah mata dan disabilitas visual: *Default*, *Kontras Tinggi (Hitam/Hijau)*, *Kuning & Hitam*, serta *Sepia Lembut*.
- **Font Ramah Disleksia (Dyslexic-Friendly):** Opsi pergantian tipografi dengan huruf berbobot bawah khusus dan perluasan spasi antarbaris untuk mempermudah pembaca disleksia.
- **Alat Bantu Fokus & Navigasi:**
  - *Reading Ruler (Garis Pandu Horizon)* yang mengikuti kursor untuk menjaga fokus membaca baris demi baris.
  - *Kursor Penunjuk Besar & Kontras* untuk pengguna dengan keterbatasan motorik atau visual.
  - *Penyorot Tautan & Tombol* dengan garis bawah kontras tinggi.
  - *Reduced Motion Support* untuk mencegah pusing atau kejang fotosensitif akibat animasi.
- **Screen Reader Suara (Text-to-Speech / TTS):** Pembaca suara sintetis bahasa Indonesia terintegrasi untuk mendengarkan ringkasan katalog maupun halaman buku secara langsung.

---

## 🛠️ Tech Stack

- **Backend:** PHP 8.1+ (Native & Modular Architecture — `api.php`, `scripts/init_staff.php`)
- **Frontend:** React 18 (`src/stack.jsx`), Vite 5 (`vite.config.js`), Tailwind CSS 3 (`src/utilities.css`), Vanilla JavaScript ES6+ (`assets/app.js`, `assets/fold.js`, `assets/pdf-tools.js`), dan `page-flip`
- **PDF Engine:** Mozilla PDF.js (`vendor/pdfjs/`) & Canvas API
- **Penyimpanan:** Flat-File JSON Engine (`koleksi/`) dengan *Atomic Lock mechanism*
- **Server Support:** Apache / LiteSpeed (dengan dukungan konfigurasi `.htaccess`)

---

## 📁 Struktur Proyek

```text
lembarloka/
├── assets/                   # Aset runtime & bundle frontend (app.js, fold.js, pdf-tools.js, stack.js, style.css)
├── koleksi/                  # Penyimpanan flat-file JSON & dokumen PDF (terproteksi .htaccess)
├── scripts/                  # Utilitas CLI (init_staff.php untuk inisialisasi akun staf)
├── src/                      # Sumber komponen UI React & utilitas Tailwind CSS (stack.jsx, utilities.css)
├── tests/                    # Test suite terisolasi (run_tests.php)
├── vendor/pdfjs/             # Pustaka Mozilla PDF.js
├── .deploy.env.example       # Template variabel lingkungan untuk deployment FTPS
├── .htaccess                 # Aturan rewrite & hardening header Apache
├── BACA-DULU.txt             # Panduan operasional, staging, dan backup ZIP
├── LICENSE                   # Lisensi MIT
├── api.php                   # Backend REST API & kontrol keamanan PHP
├── deploy.bat                # Skrip bantu deployment Windows
├── deploy_live.py            # Skrip sinkronisasi deployment FTPS ke hosting
├── index.html                # Titik masuk aplikasi web
├── package.json              # Dependensi & skrip build frontend (Vite, React, Tailwind CSS, page-flip)
└── vite.config.js            # Konfigurasi build Vite (entry: src/stack.jsx -> assets/stack.js)
```

---

## 🚀 Instalasi & Setup Lokal

1. **Kloning repositori:**
   ```bash
   git clone https://github.com/dedyputra2024/lembarloka.git
   cd lembarloka
   ```
2. **Build aset frontend (opsional jika mengubah `src/`):**
   ```bash
   npm install
   npm run build
   ```
3. **Siapkan server PHP 8.1+ (Laragon / Apache / PHP built-in server):**
   - Pastikan ekstensi PHP `zip`, `fileinfo`, `gd`, dan `openssl` aktif serta folder `koleksi/` dapat ditulis oleh PHP.
4. **Buat akun staf awal melalui CLI** (tidak ada kredensial bawaan di kode sumber):
   ```bash
   php scripts/init_staff.php --username=admin --role=admin --name="Admin Sistem"
   php scripts/init_staff.php --username=pustakawan --role=pustakawan --name="Pustakawan"
   ```
5. **Buka aplikasi:** Akses `http://localhost/lembarloka/` (atau `php -S localhost:8000` untuk pengujian cepat) melalui peramban.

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

1. Salin template konfigurasi ke luar root web (atau ke file yang diabaikan Git):
   ```bash
   cp .deploy.env.example .lembarloka.env
   ```
2. Isi variabel konfigurasi pada `.lembarloka.env` sesuai kredensial FTPS hosting Anda:

| Variabel | Keterangan | Contoh |
| :--- | :--- | :--- |
| `LEMBARLOKA_FTP_HOST` | Hostname server FTP/FTPS | `ftpupload.net` |
| `LEMBARLOKA_FTP_PORT` | Port koneksi FTP | `21` |
| `LEMBARLOKA_FTP_USER` | Username akun FTP | `GANTI_DENGAN_USERNAME_FTP` |
| `LEMBARLOKA_FTP_PASS` | Password akun FTP | `GANTI_DENGAN_PASSWORD_FTP_BARU` |
| `LEMBARLOKA_REMOTE_ROOT` | Direktori root target di server | `htdocs` |
| `LEMBARLOKA_FTP_TLS` | Aktifkan FTPS TLS (`1` = aktif) | `1` |

3. Jalankan skrip sinkronisasi otomatis:
   ```bash
   python deploy_live.py --cleanup-remote
   ```

---

## 📄 Lisensi & Hak Cipta

Kode sumber proyek ini dilisensikan di bawah [MIT License](LICENSE) (Copyright © 2026 Dedy Saputra). Hak cipta dokumen dan buku digital yang disimpan di dalam koleksi sepenuhnya menjadi milik masing-masing penulis atau penerbit sesuai lisensi pada metadata karya.

Dikembangkan oleh [Dedy Saputra](https://github.com/dedyputra2024) dengan dedikasi untuk ekosistem literasi digital yang aman, inklusif, dan akuntabel.
