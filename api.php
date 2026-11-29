<?php
declare(strict_types=1);

// -------------------------------------------------------------
// KONFIGURASI LINGKUNGAN, SESI AMAN, & HEADER KEAMANAN
// -------------------------------------------------------------
$envDataDir = in_array(PHP_SAPI, ['cli', 'cli-server'], true) ? (getenv('LEMBARLOKA_DATA_DIR') ?: '') : '';
$dir = $envDataDir !== '' ? rtrim($envDataDir, '/\\') : (__DIR__ . '/koleksi');
if (!is_dir($dir)) {
    @mkdir($dir, 0755, true);
}

function isHttpsRequest(): bool {
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') {
        return true;
    }
    return (int)($_SERVER['SERVER_PORT'] ?? 80) === 443;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');

$isHttps = isHttpsRequest();
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
if (empty($_SESSION['token'])) {
    $_SESSION['token'] = bin2hex(random_bytes(24));
}

function reply(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$action = $_GET['a'] ?? 'list';
$id = $_GET['id'] ?? '';
if ($id !== '' && !preg_match('/^[a-f0-9]{32}$/D', $id)) {
    reply(['error' => 'ID buku tidak valid.'], 400);
}

// -------------------------------------------------------------
// HELPER I/O JSON ATOMIK & TERKUNCI (ANTI RACE CONDITION)
// -------------------------------------------------------------
function ensureHtaccessDeny(string $folder): void {
    if (!is_dir($folder)) {
        @mkdir($folder, 0755, true);
    }
    $ht = rtrim($folder, '/\\') . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, "Require all denied\n");
    }
}

function readJsonFile(string $path, array $default = []): array {
    if (!is_file($path)) {
        return $default;
    }
    $lockPath = $path . '.lock';
    $lockFp = @fopen($lockPath, 'c+b');
    if ($lockFp) {
        @flock($lockFp, LOCK_SH);
    }
    try {
        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') {
            return $default;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : $default;
    } finally {
        if ($lockFp) {
            @flock($lockFp, LOCK_UN);
            @fclose($lockFp);
        }
    }
}

function writeJsonAtomic(string $path, $data): bool {
    $parent = dirname($path);
    if (!is_dir($parent) && !@mkdir($parent, 0755, true)) {
        return false;
    }
    try {
        $encoded = json_encode(
            $data,
            JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR
        );
    } catch (Throwable) {
        return false;
    }

    $tmp = $path . '.tmp.' . bin2hex(random_bytes(6));
    $fp = @fopen($tmp, 'wb');
    if (!$fp) {
        return false;
    }
    $written = fwrite($fp, $encoded);
    fflush($fp);
    fclose($fp);
    if ($written === false || $written !== strlen($encoded)) {
        @unlink($tmp);
        return false;
    }
    if (!@rename($tmp, $path)) {
        // Fallback Windows jika file target sempat terkunci sesaat
        usleep(10000);
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            return false;
        }
    }
    return true;
}

function updateJsonFileLocked(string $path, callable $mutator, array $default = []) {
    $parent = dirname($path);
    if (!is_dir($parent) && !@mkdir($parent, 0755, true)) {
        throw new RuntimeException('Direktori penyimpanan tidak dapat dibuat.');
    }
    $lockFp = @fopen($path . '.lock', 'c+b');
    if (!$lockFp || !@flock($lockFp, LOCK_EX)) {
        if ($lockFp) {
            @fclose($lockFp);
        }
        throw new RuntimeException('Gagal mengunci berkas data untuk transaksi.');
    }
    try {
        $current = $default;
        if (is_file($path)) {
            $raw = @file_get_contents($path);
            if ($raw !== false && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $current = $decoded;
                }
            }
        }
        [$newData, $result] = $mutator($current);
        if (!writeJsonAtomic($path, $newData)) {
            throw new RuntimeException('Gagal menyimpan perubahan data ke server.');
        }
        return $result;
    } finally {
        @flock($lockFp, LOCK_UN);
        @fclose($lockFp);
    }
}

function deleteDirRecursive(string $path): void {
    if (!file_exists($path)) {
        return;
    }
    if (is_file($path) || is_link($path)) {
        @unlink($path);
        return;
    }
    $items = scandir($path) ?: [];
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        deleteDirRecursive($path . DIRECTORY_SEPARATOR . $item);
    }
    @rmdir($path);
}

// -------------------------------------------------------------
// SANITASI TEKS, VALIDASI SANDI, & VALIDASI METADATA
// -------------------------------------------------------------
function cleanText(string $value, int $maxLen = 500): string {
    $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';
    $clean = trim($clean);
    if ($maxLen > 0 && mb_strlen($clean, 'UTF-8') > $maxLen) {
        $clean = mb_substr($clean, 0, $maxLen, 'UTF-8');
    }
    return $clean;
}

function validateStrongPassword(string $pwd): ?string {
    $len = strlen($pwd);
    if ($len < 8 || $len > 128) {
        return 'Kata sandi harus terdiri dari 8 hingga 128 karakter.';
    }
    if (!preg_match('/[a-zA-Z]/', $pwd) || !preg_match('/\d/', $pwd)) {
        return 'Kata sandi wajib mengandung minimal 1 huruf dan 1 angka.';
    }
    return null;
}

function validateIsbn(string $raw): bool {
    $val = trim($raw);
    if ($val === '' || $val === '-') {
        return true;
    }
    $compact = strtoupper(str_replace(['-', ' '], '', $val));
    if (preg_match('/^\d{9}[\dX]$/', $compact)) {
        $sum = 0;
        for ($i = 0; $i < 10; $i++) {
            $ch = $compact[$i];
            $digit = ($ch === 'X') ? 10 : (int)$ch;
            $sum += $digit * (10 - $i);
        }
        return ($sum % 11) === 0;
    }
    if (preg_match('/^(978|979)\d{10}$/', $compact)) {
        $sum = 0;
        for ($i = 0; $i < 13; $i++) {
            $digit = (int)$compact[$i];
            $sum += $digit * (($i % 2 === 0) ? 1 : 3);
        }
        return ($sum % 10) === 0;
    }
    return false;
}

function maskIpAddress(string $ip): string {
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $parts = explode('.', $ip);
        $parts[3] = 'xxx';
        return implode('.', $parts);
    }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        $parts = explode(':', $ip);
        return implode(':', array_slice($parts, 0, 3)) . ':****';
    }
    return '-';
}

// -------------------------------------------------------------
// AUDIT LOGGING APPEND-ONLY & RETENSI BULANAN (DATA-05)
// -------------------------------------------------------------
function getAuditDir(): string {
    global $dir;
    $auditDir = "$dir/.audit_logs";
    ensureHtaccessDeny($auditDir);
    return $auditDir;
}

function logAudit(string $actionName, string $detail, string $actor = '', string $result = 'success', bool $maskIp = false): void {
    $auditDir = getAuditDir();
    if (!$actor) {
        $actor = (string)($_SESSION['user']['username'] ?? 'Tamu/Publik');
    }
    $role = (string)($_SESSION['user']['role'] ?? 'guest');
    $ipRaw = (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
    $entry = [
        'id'        => bin2hex(random_bytes(8)),
        'timestamp' => date('Y-m-d H:i:s'),
        'actor'     => cleanText($actor, 80),
        'role'      => $role,
        'action'    => $actionName,
        'result'    => $result,
        'detail'    => cleanText($detail, 600),
        'ip'        => $maskIp ? maskIpAddress($ipRaw) : $ipRaw,
    ];
    $line = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($line === false) {
        return;
    }
    $file = "$auditDir/audit-" . date('Y-m') . '.jsonl';
    $fp = @fopen($file, 'ab');
    if ($fp) {
        if (@flock($fp, LOCK_EX)) {
            fwrite($fp, $line . "\n");
            fflush($fp);
            @flock($fp, LOCK_UN);
        }
        fclose($fp);
    }
}

// -------------------------------------------------------------
// RATE LIMITING (LOGIN, GANTI SANDI, & PENGADUAN PUBLIK)
// -------------------------------------------------------------
function isRateLimited(string $file, string $keyA, string $keyB, int $windowSec, int $maxCount): bool {
    $attempts = readJsonFile($file, []);
    $cutoff = time() - $windowSec;
    $countA = 0;
    $countB = 0;
    foreach ($attempts as $item) {
        if (($item['time'] ?? 0) <= $cutoff) {
            continue;
        }
        if ($keyA !== '' && ($item['keyA'] ?? '') === $keyA) {
            $countA++;
        }
        if ($keyB !== '' && ($item['keyB'] ?? '') === $keyB) {
            $countB++;
        }
    }
    return $countA >= $maxCount || $countB >= $maxCount;
}

function recordRateEvent(string $file, string $keyA, string $keyB, int $windowSec): void {
    $cutoff = time() - $windowSec;
    try {
        updateJsonFileLocked($file, function(array $attempts) use ($keyA, $keyB, $cutoff) {
            $filtered = array_values(array_filter($attempts, fn($a) => ($a['time'] ?? 0) > $cutoff));
            $filtered[] = [
                'keyA' => $keyA,
                'keyB' => $keyB,
                'time' => time(),
                'date' => date('Y-m-d H:i:s'),
            ];
            return [$filtered, true];
        }, []);
    } catch (Throwable) {
        // Non-fatal untuk pencatatan rate limit
    }
}

function clearRateEvents(string $file, string $keyA, string $keyB, int $windowSec): void {
    if (!is_file($file)) {
        return;
    }
    $cutoff = time() - $windowSec;
    try {
        updateJsonFileLocked($file, function(array $attempts) use ($keyA, $keyB, $cutoff) {
            $filtered = array_values(array_filter($attempts, function($a) use ($keyA, $keyB, $cutoff) {
                if (($a['time'] ?? 0) <= $cutoff) {
                    return false;
                }
                if ($keyA !== '' && ($a['keyA'] ?? '') === $keyA) {
                    return false;
                }
                if ($keyB !== '' && ($a['keyB'] ?? '') === $keyB) {
                    return false;
                }
                return true;
            }));
            return [$filtered, true];
        }, []);
    } catch (Throwable) {
        // Non-fatal
    }
}

function getAttemptsFile(): string {
    global $dir;
    return "$dir/.login_attempts.json";
}

function isLoginRateLimited(string $ip, string $username): bool {
    return isRateLimited(getAttemptsFile(), $ip, strtolower($username), 900, 5);
}

function recordFailedLogin(string $ip, string $username): void {
    recordRateEvent(getAttemptsFile(), $ip, strtolower($username), 900);
}

function clearLoginAttempts(string $ip, string $username): void {
    clearRateEvents(getAttemptsFile(), $ip, strtolower($username), 900);
}

// -------------------------------------------------------------
// KONFIGURASI SISTEM TUNGGAL & BATAS HOSTING NYATA (OPS-01, FUN-01..03)
// -------------------------------------------------------------
function parseIniBytes(string $val): int {
    $val = trim($val);
    if ($val === '' || $val === '0' || $val === '-1') {
        return 0; // Tak terbatas
    }
    $unit = strtolower(substr($val, -1));
    $num = (int)$val;
    if ($unit === 'g') return $num * 1024 * 1024 * 1024;
    if ($unit === 'm') return $num * 1024 * 1024;
    if ($unit === 'k') return $num * 1024;
    return (int)$val;
}

function getDefaultConfig(): array {
    return [
        'max_upload_size_mb'   => 10,
        'allowed_formats'      => ['PDF'],
        'allow_guest_browse'   => true,
        'default_downloadable' => true,
        'default_categories'   => ['Teknologi Informasi'],
        'system_name'          => 'LembarLoka Perpustakaan Digital',
        'whatsapp_number'      => '6285794766692',
        'updated_at'           => date('Y-m-d H:i:s'),
    ];
}

function getConfigFile(): string {
    global $dir;
    $file = "$dir/.config.json";
    if (!is_file($file)) {
        writeJsonAtomic($file, getDefaultConfig());
    }
    return $file;
}

function getSystemConfig(): array {
    $cfg = readJsonFile(getConfigFile(), getDefaultConfig());
    $merged = array_merge(getDefaultConfig(), $cfg);
    $merged['allow_guest_browse'] = filter_var($merged['allow_guest_browse'], FILTER_VALIDATE_BOOLEAN);
    $merged['default_downloadable'] = filter_var($merged['default_downloadable'], FILTER_VALIDATE_BOOLEAN);
    $merged['max_upload_size_mb'] = max(1, min(50, (int)($merged['max_upload_size_mb'] ?? 10)));
    if (!is_array($merged['default_categories']) || !count($merged['default_categories'])) {
        $merged['default_categories'] = ['Teknologi Informasi'];
    }
    $wa = preg_replace('/\D/', '', (string)($merged['whatsapp_number'] ?? ''));
    $merged['whatsapp_number'] = (strlen($wa) >= 8 && strlen($wa) <= 15) ? $wa : '6285794766692';
    return $merged;
}

function getEffectiveUploadLimits(array $cfg): array {
    $cfgMb = max(1, min(50, (int)($cfg['max_upload_size_mb'] ?? 10)));
    $phpUpBytes = parseIniBytes((string)ini_get('upload_max_filesize'));
    $phpPostBytes = parseIniBytes((string)ini_get('post_max_size'));
    $phpUpMb = $phpUpBytes > 0 ? max(1, (int)floor($phpUpBytes / (1024 * 1024))) : 100;
    $phpPostMb = $phpPostBytes > 0 ? max(1, (int)floor($phpPostBytes / (1024 * 1024))) : 100;
    $effectiveMb = max(1, min($cfgMb, $phpUpMb, $phpPostMb));
    return [
        'configured_max_upload_mb' => $cfgMb,
        'php_upload_max_mb'        => $phpUpMb,
        'php_post_max_mb'          => $phpPostMb,
        'effective_max_upload_mb'  => $effectiveMb,
    ];
}

function getPublicConfig(array $cfg): array {
    $limits = getEffectiveUploadLimits($cfg);
    return [
        'system_name'              => (string)$cfg['system_name'],
        'whatsapp_number'          => (string)$cfg['whatsapp_number'],
        'allow_guest_browse'       => (bool)$cfg['allow_guest_browse'],
        'default_downloadable'     => (bool)$cfg['default_downloadable'],
        'max_upload_size_mb'       => (int)$cfg['max_upload_size_mb'],
        'effective_max_upload_mb'  => $limits['effective_max_upload_mb'],
        'php_upload_max_mb'        => $limits['php_upload_max_mb'],
        'php_post_max_mb'          => $limits['php_post_max_mb'],
        'default_categories'       => array_values($cfg['default_categories']),
    ];
}

// -------------------------------------------------------------
// MANAJEMEN AKUN STAF TANPA KREDENSIAL BAWAAN (SEC-01)
// -------------------------------------------------------------
function getUsersFile(): string {
    global $dir;
    return "$dir/.users.json";
}

function loadUsers(): array {
    $file = getUsersFile();
    if (!is_file($file)) {
        // Bootstrap hanya bila env CLI/staging dikonfigurasi eksplisit (tidak pernah hardcode sandi)
        $initUser = strtolower(trim((string)(getenv('LEMBARLOKA_INIT_ADMIN_USER') ?: '')));
        $initPass = (string)(getenv('LEMBARLOKA_INIT_ADMIN_PASS') ?: '');
        if ($initUser !== '' && $initPass !== '' && validateStrongPassword($initPass) === null && preg_match('/^[a-z0-9._-]{3,32}$/', $initUser)) {
            $now = date('Y-m-d H:i:s');
            $seed = [
                $initUser => [
                    'id'              => 'USR-ADMIN01',
                    'username'        => $initUser,
                    'name'            => 'Administrator Sistem',
                    'email'           => $initUser . '@lembarloka.internal',
                    'role'            => 'admin',
                    'status_aktif'    => 'active',
                    'session_version' => 1,
                    'password_hash'   => password_hash($initPass, PASSWORD_DEFAULT),
                    'created_at'      => $now,
                    'updated_at'      => $now,
                ],
            ];
            writeJsonAtomic($file, $seed);
            return $seed;
        }
        return [];
    }
    return readJsonFile($file, []);
}

// -------------------------------------------------------------
// KONTROL SESI, CSRF TERPUSAT, & RBAC REAL-TIME (SEC-03..06, SEC-10)
// -------------------------------------------------------------
$GLOBALS['_syncCacheDone'] = false;
$GLOBALS['_syncCacheUser'] = null;

function resetSessionSyncCache(): void {
    $GLOBALS['_syncCacheDone'] = false;
    $GLOBALS['_syncCacheUser'] = null;
}

function requireCsrfToken(): void {
    $sessionTok = (string)($_SESSION['token'] ?? '');
    $headerTok = (string)($_SERVER['HTTP_X_BOOK_TOKEN'] ?? '');
    if ($sessionTok === '' || $headerTok === '' || !hash_equals($sessionTok, $headerTok)) {
        logAudit('CSRF_REJECTED', 'Permintaan ditolak karena token CSRF tidak cocok atau kedaluwarsa.', '', 'denied');
        reply(['error' => 'Token keamanan kedaluwarsa atau tidak valid. Muat ulang halaman.'], 403);
    }
}

function destroyAuthSession(): void {
    $isHttps = isHttpsRequest();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => '/',
            'secure'   => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        @session_destroy();
    }
    session_start();
    session_regenerate_id(true);
    $_SESSION['token'] = bin2hex(random_bytes(24));
    resetSessionSyncCache();
}

function normalizeStaffRole(string $raw): string {
    $r = strtolower(trim($raw));
    if ($r === 'librarian') {
        $r = 'pustakawan';
    }
    return in_array($r, ['admin', 'pustakawan'], true) ? $r : 'guest';
}

function syncSessionUser(): ?array {
    if ($GLOBALS['_syncCacheDone']) {
        return $GLOBALS['_syncCacheUser'];
    }
    $GLOBALS['_syncCacheDone'] = true;

    $sessUser = $_SESSION['user'] ?? null;
    if (!is_array($sessUser) || empty($sessUser['username'])) {
        $GLOBALS['_syncCacheUser'] = null;
        return null;
    }

    $now = time();
    $authAt = (int)($_SESSION['auth_at'] ?? 0);
    $lastAct = (int)($_SESSION['last_activity'] ?? 0);
    if (($authAt > 0 && ($now - $authAt) > 43200) || ($lastAct > 0 && ($now - $lastAct) > 7200)) {
        $uname = (string)$sessUser['username'];
        destroyAuthSession();
        logAudit('SESSION_EXPIRED', "Sesi berakhir karena batas waktu tidak aktif/maksimum.", $uname, 'denied');
        $GLOBALS['_syncCacheDone'] = true;
        $GLOBALS['_syncCacheUser'] = null;
        return null;
    }

    $username = strtolower((string)$sessUser['username']);
    $users = loadUsers();
    $fresh = $users[$username] ?? null;

    if (!is_array($fresh)) {
        destroyAuthSession();
        logAudit('SESSION_REVOKED', "Sesi dicabut: akun '$username' tidak lagi ditemukan.", $username, 'denied');
        $GLOBALS['_syncCacheDone'] = true;
        $GLOBALS['_syncCacheUser'] = null;
        return null;
    }

    if (($fresh['status_aktif'] ?? 'active') !== 'active') {
        destroyAuthSession();
        logAudit('SESSION_REVOKED', "Sesi dicabut: akun '$username' dinonaktifkan.", $username, 'denied');
        $GLOBALS['_syncCacheDone'] = true;
        $GLOBALS['_syncCacheUser'] = null;
        return null;
    }

    $freshRole = normalizeStaffRole((string)($fresh['role'] ?? ''));
    if ($freshRole === 'guest') {
        destroyAuthSession();
        logAudit('SESSION_REVOKED', "Sesi dicabut: peran akun '$username' tidak valid.", $username, 'denied');
        $GLOBALS['_syncCacheDone'] = true;
        $GLOBALS['_syncCacheUser'] = null;
        return null;
    }

    $freshVer = (int)($fresh['session_version'] ?? 1);
    $sessVer = (int)($sessUser['session_version'] ?? 1);
    if ($freshVer !== $sessVer) {
        destroyAuthSession();
        logAudit('SESSION_REVOKED', "Sesi dicabut: versi sesi akun '$username' telah diputar ulang.", $username, 'denied');
        $GLOBALS['_syncCacheDone'] = true;
        $GLOBALS['_syncCacheUser'] = null;
        return null;
    }

    $_SESSION['user'] = [
        'id'              => (string)($fresh['id'] ?? $sessUser['id'] ?? ''),
        'username'        => (string)$fresh['username'],
        'name'            => (string)($fresh['name'] ?? $username),
        'email'           => (string)($fresh['email'] ?? ''),
        'role'            => $freshRole,
        'session_version' => $freshVer,
    ];
    $_SESSION['last_activity'] = $now;
    $GLOBALS['_syncCacheUser'] = $_SESSION['user'];
    return $_SESSION['user'];
}

function getUserRole(): string {
    $user = syncSessionUser();
    if (!$user) {
        return 'guest';
    }
    return normalizeStaffRole((string)($user['role'] ?? 'guest'));
}

function isStaff(): bool {
    return in_array(getUserRole(), ['admin', 'pustakawan'], true);
}

function isAdmin(): bool {
    return getUserRole() === 'admin';
}

function requireRole(array $allowed): void {
    $user = syncSessionUser();
    if (!$user) {
        reply(['error' => 'Akses ditolak. Silakan masuk sebagai petugas terlebih dahulu.'], 401);
    }
    $role = normalizeStaffRole((string)($user['role'] ?? 'guest'));
    if (!in_array($role, $allowed, true)) {
        logAudit('ACCESS_DENIED', "Penolakan akses peran '$role' pada endpoint '{$_GET['a']}'.", $user['username'], 'denied');
        reply(['error' => 'Akses ditolak. Wewenang akun Anda tidak mencukupi untuk tindakan ini.'], 403);
    }
}

function getComplaintsFile(): string {
    global $dir;
    return "$dir/.complaints.json";
}

// -------------------------------------------------------------
// VALIDASI BERKAS PDF, SAMPUL, & METADATA BIBLIOGRAFI (SEC-07, GOV-03)
// -------------------------------------------------------------
function validateUploadedPdf(string $tmpPath, string $origName, int $size, int $maxBytes): ?string {
    if ($origName !== '' && strtolower(pathinfo($origName, PATHINFO_EXTENSION)) !== 'pdf') {
        return 'Ekstensi berkas dokumen harus .pdf.';
    }
    if ($size < 100) {
        return 'Berkas PDF kosong atau terlalu kecil.';
    }
    if ($size > $maxBytes) {
        $mb = round($maxBytes / (1024 * 1024), 1);
        return "Ukuran berkas PDF melampaui batas maksimal {$mb} MB.";
    }
    if (class_exists('finfo')) {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = (string)$finfo->file($tmpPath);
        if (!in_array($mime, ['application/pdf', 'application/x-pdf'], true)) {
            return 'Tipe MIME berkas tidak dikenali sebagai dokumen PDF yang sah.';
        }
    }

    $fp = @fopen($tmpPath, 'rb');
    if (!$fp) {
        return 'Berkas PDF tidak dapat dibaca oleh server.';
    }
    try {
        $head = (string)fread($fp, 1024);
        if (!preg_match('/^%PDF-[12]\.\d/', $head)) {
            return 'Header berkas tidak memenuhi spesifikasi PDF (%PDF-1.x / 2.x).';
        }
        $tailStart = max(0, $size - 4096);
        fseek($fp, $tailStart);
        $tail = (string)fread($fp, 4096);
        if (!str_contains($tail, '%%EOF')) {
            return 'Struktur akhir PDF tidak utuh (penanda %%EOF tidak ditemukan).';
        }

        // Pemindaian chunk untuk struktur dasar & blokir skrip/aksi berbahaya
        fseek($fp, 0);
        $hasObj = false;
        $overlap = '';
        $bytesScanned = 0;
        $scanLimit = min($size, 32 * 1024 * 1024);
        while (!feof($fp) && $bytesScanned < $scanLimit) {
            $chunk = fread($fp, 65536);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $bytesScanned += strlen($chunk);
            $window = $overlap . $chunk;
            if (!$hasObj && (str_contains($window, ' obj') || str_contains($window, '/Type'))) {
                $hasObj = true;
            }
            if (preg_match('/(?:\/JavaScript\b|\/JS[\s\[(<\/]|\/Launch\b|\/SubmitForm\b|\/ImportData\b|\/RichMedia\b)/i', $window)) {
                return 'Berkas PDF ditolak karena memuat skrip atau aksi tertanam yang tidak diizinkan.';
            }
            if (preg_match('/\/Encrypt\b/', $window)) {
                return 'Berkas PDF terenkripsi/terkunci kata sandi tidak dapat diproses.';
            }
            $overlap = substr($window, -128);
        }
        if (!$hasObj) {
            return 'Struktur objek PDF tidak valid atau rusak.';
        }
    } finally {
        fclose($fp);
    }
    return null;
}

function sanitizeAndSaveCover(string $tmpPath, int $size, string $targetPath, bool $allowPng = true): ?string {
    if ($size < 100 || $size > 5 * 1024 * 1024) {
        return 'Ukuran gambar sampul harus antara 100 byte hingga 5 MB.';
    }
    $allowedMimes = $allowPng ? ['image/jpeg', 'image/png'] : ['image/jpeg'];
    if (class_exists('finfo')) {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = (string)$finfo->file($tmpPath);
        if (!in_array($mime, $allowedMimes, true)) {
            return 'Tipe MIME gambar sampul tidak diizinkan.';
        }
    }
    $info = @getimagesize($tmpPath);
    if (!$info || empty($info[0]) || empty($info[1])) {
        return 'Berkas sampul bukan gambar yang valid.';
    }
    $w = (int)$info[0];
    $h = (int)$info[1];
    $type = (int)$info[2];
    $allowedTypes = $allowPng ? [IMAGETYPE_JPEG, IMAGETYPE_PNG] : [IMAGETYPE_JPEG];
    if ($w < 50 || $h < 50 || $w > 6000 || $h > 6000 || !in_array($type, $allowedTypes, true)) {
        return 'Dimensi atau format gambar sampul tidak memenuhi syarat.';
    }

    if (function_exists('imagecreatefromjpeg') && function_exists('imagejpeg')) {
        $src = ($type === IMAGETYPE_PNG && function_exists('imagecreatefrompng'))
            ? @imagecreatefrompng($tmpPath)
            : @imagecreatefromjpeg($tmpPath);
        if (!$src) {
            return 'Gagal memproses ulang gambar sampul.';
        }
        $dst = imagecreatetruecolor($w, $h);
        if ($dst) {
            $white = imagecolorallocate($dst, 255, 255, 255);
            imagefill($dst, 0, 0, $white);
            imagecopy($dst, $src, 0, 0, 0, 0, $w, $h);
            $ok = @imagejpeg($dst, $targetPath, 88);
            imagedestroy($dst);
            imagedestroy($src);
            if ($ok) {
                return null;
            }
        } else {
            imagedestroy($src);
        }
        return 'Gagal menyimpan gambar sampul hasil sanitasi.';
    }

    if (!@move_uploaded_file($tmpPath, $targetPath) && !@copy($tmpPath, $targetPath)) {
        return 'Gagal menyimpan berkas sampul ke server.';
    }
    return null;
}

function isPlaceholderRightsEvidence(string $ev): bool {
    return (bool)preg_match('/^Internal Archival Record\b/i', trim($ev));
}

function validateBookMetadata(array $post, bool $isPublishing): array {
    $errors = [];

    $title = cleanText((string)($post['title'] ?? ''), 300);
    if (mb_strlen($title, 'UTF-8') < 2) {
        $errors['title'] = 'Judul koleksi minimal 2 karakter (maks 300).';
    }

    $category = cleanText((string)($post['category'] ?? ''), 80);
    if (mb_strlen($category, 'UTF-8') < 2) {
        $errors['category'] = 'Kategori utama minimal 2 karakter (maks 80).';
    }

    $creator = cleanText((string)($post['creator'] ?? ''), 200) ?: 'Anonim';
    $publisher = cleanText((string)($post['publisher'] ?? ''), 150) ?: '-';

    $yearRaw = cleanText((string)($post['publication_year'] ?? ''), 10);
    $maxYear = (int)date('Y') + 1;
    if ($yearRaw !== '') {
        if (!preg_match('/^\d{4}$/', $yearRaw) || (int)$yearRaw < 1450 || (int)$yearRaw > $maxYear) {
            $errors['publication_year'] = "Tahun terbit harus 4 digit antara 1450 hingga $maxYear.";
        }
    } else {
        $yearRaw = date('Y');
    }

    $lang = strtolower(cleanText((string)($post['language'] ?? 'id'), 10));
    $allowedLangs = ['id', 'en', 'zh', 'ar', 'ms', 'fr', 'de', 'ja', 'other'];
    if (!in_array($lang, $allowedLangs, true)) {
        $errors['language'] = 'Kode bahasa tidak valid.';
    }

    $isbn = cleanText((string)($post['isbn'] ?? ''), 40);
    if ($isbn === '') {
        $isbn = '-';
    } elseif (!validateIsbn($isbn)) {
        $errors['isbn'] = 'Format atau checksum ISBN-10/ISBN-13 tidak valid (kosongkan atau isi "-" jika tidak memiliki ISBN).';
    }

    $sourceUrl = cleanText((string)($post['source_url'] ?? ''), 500);
    if ($sourceUrl !== '') {
        $validUrl = filter_var($sourceUrl, FILTER_VALIDATE_URL);
        $scheme = strtolower((string)parse_url($sourceUrl, PHP_URL_SCHEME));
        if (!$validUrl || !in_array($scheme, ['http', 'https'], true)) {
            $errors['source_url'] = 'URL sumber harus berupa tautan http:// atau https:// yang sah.';
        }
    }

    $subject = cleanText((string)($post['subject'] ?? ''), 300) ?: $category;
    $abstract = cleanText((string)($post['abstract'] ?? ''), 5000) ?: 'Koleksi dokumen digital perpustakaan LembarLoka.';
    $keywords = cleanText((string)($post['keywords'] ?? ''), 400) ?: "$category, perpustakaan digital, $title";

    $licenseType = cleanText((string)($post['license_type'] ?? 'Akses Terbuka (Open Access)'), 120);
    if ($licenseType === '') {
        $errors['license_type'] = 'Jenis lisensi wajib dipilih.';
    }

    $rightsHolder = cleanText((string)($post['rights_holder'] ?? ''), 150);
    $rightsEvidence = cleanText((string)($post['rights_evidence'] ?? ''), 300);
    if ($rightsEvidence !== '' && preg_match('#^https?://#i', $rightsEvidence)) {
        if (!filter_var($rightsEvidence, FILTER_VALIDATE_URL)) {
            $errors['rights_evidence'] = 'Tautan bukti izin tidak valid.';
        }
    }
    $rightsVerified = filter_var($post['rights_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);

    if ($isPublishing) {
        if ($rightsHolder === '' || $rightsHolder === '-') {
            $errors['rights_holder'] = 'Pemegang hak cipta wajib diisi sebelum koleksi diterbitkan ke publik.';
        }
        if (mb_strlen($rightsEvidence, 'UTF-8') < 5 || isPlaceholderRightsEvidence($rightsEvidence)) {
            $errors['rights_evidence'] = 'Bukti/dasar izin publikasi asli wajib diisi (minimal 5 karakter, bukan catatan otomatis).';
        }
        if (!$rightsVerified) {
            $errors['rights_verified'] = 'Kurator wajib mencentang verifikasi kelayakan hak cipta dan metadata sebelum menerbitkan.';
        }
    }

    $accessPolicy = cleanText((string)($post['access_policy'] ?? 'Public (Bebas Baca & Unduh)'), 100);
    $edition = cleanText((string)($post['edition'] ?? 'Edisi 1'), 60) ?: 'Edisi 1';
    $contribRole = cleanText((string)($post['contributor_role'] ?? 'Pengarang'), 60) ?: 'Pengarang';

    $data = [
        'title'            => $title,
        'category'         => $category,
        'creator'          => $creator,
        'contributor_role' => $contribRole,
        'publisher'        => $publisher,
        'publication_year' => $yearRaw,
        'edition'          => $edition,
        'isbn'             => $isbn,
        'language'         => $lang,
        'source_url'       => $sourceUrl,
        'subject'          => $subject,
        'abstract'         => $abstract,
        'keywords'         => $keywords,
        'license_type'     => $licenseType,
        'rights_holder'    => $rightsHolder,
        'rights_evidence'  => $rightsEvidence,
        'rights_verified'  => $rightsVerified,
        'access_policy'    => $accessPolicy,
    ];

    return [$data, $errors];
}

function verifyBookPdfIntegrity(string $bookDir, array $meta): string {
    $pdfPath = "$bookDir/book.pdf";
    if (!is_file($pdfPath)) {
        return 'missing_pdf';
    }
    $expected = strtolower((string)($meta['checksum_sha256'] ?? ''));
    if ($expected === '') {
        return 'no_checksum';
    }
    $actual = strtolower((string)hash_file('sha256', $pdfPath));
    return hash_equals($expected, $actual) ? 'ok' : 'corrupt';
}

// -------------------------------------------------------------
// PENYAJIAN BERKAS PDF, SAMPUL, & UNDUHAN TERKENDALI
// (SEC-04, SEC-10, FUN-01, FUN-04)
// -------------------------------------------------------------
if (in_array($action, ['pdf', 'cover', 'download'], true) && $id !== '') {
    $cfg = getSystemConfig();
    $isStaffMember = isStaff(); // Sinkronisasi penuh dengan status & peran user di .users.json
    if (!($cfg['allow_guest_browse'] ?? true) && !$isStaffMember) {
        reply(['error' => 'Akses katalog publik sedang dibatasi oleh Administrator. Silakan masuk sebagai petugas.'], 403);
    }

    $infoPath = "$dir/$id/info.json";
    if (!is_file($infoPath)) {
        reply(['error' => 'Buku tidak ditemukan.'], 404);
    }
    $meta = readJsonFile($infoPath, []);
    if (!$meta) {
        reply(['error' => 'Metadata buku tidak valid.'], 500);
    }

    $status = strtolower((string)($meta['publication_status'] ?? ($meta['status'] ?? 'published')));
    if (in_array($status, ['draft', 'archived'], true) && !$isStaffMember) {
        reply(['error' => 'Dokumen ini berada dalam status draf/arsip dan hanya dapat diakses petugas yang berwenang.'], 403);
    }

    $isDownloadable = (bool)($meta['is_downloadable'] ?? true);
    if ($action === 'download') {
        if (!$isDownloadable && !$isStaffMember) {
            reply(['error' => 'Pengunduhan dokumen ini dinonaktifkan oleh kurator sesuai ketentuan lisensi.'], 403);
        }
        $path = "$dir/$id/book.pdf";
        if (!is_file($path)) {
            reply(['error' => 'Berkas PDF tidak ditemukan.'], 404);
        }
        if (verifyBookPdfIntegrity("$dir/$id", $meta) === 'corrupt') {
            reply(['error' => 'Berkas PDF gagal melewati verifikasi integritas SHA-256.'], 500);
        }
        $fileName = preg_replace('/[^a-zA-Z0-9_-]/', '_', (string)($meta['title'] ?? 'dokumen')) . '.pdf';
        session_write_close();
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $fileName . '"');
        header('Content-Length: ' . filesize($path));
        readfile($path);
        exit;
    }

    $isPdf = ($action === 'pdf');
    $path = "$dir/$id/" . ($isPdf ? 'book.pdf' : 'cover.jpg');
    if (!is_file($path)) {
        reply(['error' => 'Berkas tidak ditemukan.'], 404);
    }
    if ($isPdf && verifyBookPdfIntegrity("$dir/$id", $meta) === 'corrupt') {
        reply(['error' => 'Berkas PDF terdeteksi rusak saat verifikasi integritas SHA-256. Hubungi petugas.'], 500);
    }

    session_write_close();
    header('Content-Type: ' . ($isPdf ? 'application/pdf' : 'image/jpeg'));
    if ($isPdf) {
        $fileName = preg_replace('/[^a-zA-Z0-9_-]/', '_', (string)($meta['title'] ?? 'dokumen')) . '.pdf';
        header('Content-Disposition: inline; filename="' . $fileName . '"');
    }
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

// -------------------------------------------------------------
// ENDPOINT AUTENTIKASI & SESI STAF (ADMIN & PUSTAKAWAN)
// -------------------------------------------------------------

// Cek status sesi & konfigurasi publik
if ($action === 'auth_status') {
    $cfg = getSystemConfig();
    $user = syncSessionUser();
    $role = $user ? normalizeStaffRole((string)$user['role']) : 'guest';
    reply([
        'logged_in'       => $user !== null,
        'user'            => $user,
        'role'            => $role,
        'token'           => $_SESSION['token'],
        'whatsapp_number' => $cfg['whatsapp_number'],
        'public_config'   => getPublicConfig($cfg),
    ]);
}

// Keluar / Logout (Wajib POST + CSRF + Invalidasi Sesi Penuh — SEC-06)
if ($action === 'logout') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        reply(['error' => 'Gunakan metode POST untuk keluar dari sesi.'], 405);
    }
    requireCsrfToken();
    $user = syncSessionUser();
    $u = $user ? (string)$user['username'] : 'Petugas';
    logAudit('USER_LOGOUT', "Petugas keluar dari sesi: $u", $u, 'success');
    destroyAuthSession();
    reply(['ok' => true, 'token' => $_SESSION['token']]);
}

// Masuk / Login (SEC-03, rate limit, anti enumerasi)
if ($action === 'login') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        reply(['error' => 'Gunakan POST.'], 405);
    }
    requireCsrfToken();

    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
    $username = strtolower(trim((string)($_POST['username'] ?? '')));
    $password = (string)($_POST['password'] ?? '');

    if ($username === '' || $password === '') {
        reply(['error' => 'Nama pengguna dan kata sandi wajib diisi.'], 422);
    }

    if (isLoginRateLimited($ip, $username)) {
        logAudit('LOGIN_RATE_LIMITED', "Percobaan login diblokir sementara untuk akun: '$username'", $username, 'denied');
        reply(['error' => 'Terlalu banyak percobaan gagal. Silakan coba kembali dalam 15 menit.'], 429);
    }

    $users = loadUsers();
    $userData = $users[$username] ?? null;

    if (!is_array($userData) || empty($userData['password_hash']) || !password_verify($password, (string)$userData['password_hash'])) {
        recordFailedLogin($ip, $username);
        logAudit('LOGIN_FAILED', "Percobaan masuk gagal (kredensial tidak cocok).", $username, 'failed');
        reply(['error' => 'Nama pengguna atau kata sandi tidak cocok. Mohon periksa kembali kredensial Anda.'], 401);
    }

    if (($userData['status_aktif'] ?? 'active') !== 'active') {
        logAudit('LOGIN_BLOCKED', "Akun nonaktif mencoba masuk: '$username'", $username, 'denied');
        reply(['error' => 'Nama pengguna atau kata sandi tidak cocok, atau akun tidak aktif.'], 403);
    }

    $userRole = normalizeStaffRole((string)($userData['role'] ?? ''));
    if ($userRole === 'guest') {
        reply(['error' => 'Hanya akun Admin dan Pustakawan yang memiliki hak akses login ini.'], 403);
    }

    clearLoginAttempts($ip, $username);
    session_regenerate_id(true);
    $_SESSION['token'] = bin2hex(random_bytes(24));
    $_SESSION['auth_at'] = time();
    $_SESSION['last_activity'] = time();
    $_SESSION['user'] = [
        'id'              => (string)($userData['id'] ?? ('USR-' . strtoupper(substr(md5($username), 0, 6)))),
        'username'        => (string)$userData['username'],
        'name'            => (string)($userData['name'] ?? $username),
        'email'           => (string)($userData['email'] ?? ($username . '@lembarloka.internal')),
        'role'            => $userRole,
        'session_version' => (int)($userData['session_version'] ?? 1),
    ];
    resetSessionSyncCache();

    $cfg = getSystemConfig();
    logAudit('USER_LOGIN', "Petugas berhasil masuk: {$_SESSION['user']['name']} [{$userRole}]", $userData['username'], 'success');
    reply([
        'ok'              => true,
        'user'            => $_SESSION['user'],
        'role'            => $userRole,
        'token'           => $_SESSION['token'],
        'whatsapp_number' => $cfg['whatsapp_number'],
        'public_config'   => getPublicConfig($cfg),
    ]);
}

// Ganti Kata Sandi Staf (SEC-05: wajib POST + CSRF + rate limit + sandi kuat + rotasi versi sesi)
if ($action === 'change_password') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        reply(['error' => 'Gunakan POST.'], 405);
    }
    requireCsrfToken();

    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
    $username = strtolower(trim((string)($_POST['username'] ?? '')));
    $oldPassword = (string)($_POST['old_password'] ?? '');
    $newPassword = (string)($_POST['new_password'] ?? '');

    if ($username === '' || $oldPassword === '' || $newPassword === '') {
        reply(['error' => 'Semua kolom wajib diisi.'], 422);
    }

    if (isLoginRateLimited($ip, $username)) {
        logAudit('CHANGE_PWD_RATE_LIMITED', "Ganti kata sandi diblokir sementara untuk '$username'.", $username, 'denied');
        reply(['error' => 'Terlalu banyak percobaan gagal. Silakan coba kembali dalam 15 menit.'], 429);
    }

    $pwdErr = validateStrongPassword($newPassword);
    if ($pwdErr !== null) {
        reply(['error' => $pwdErr], 422);
    }
    if ($oldPassword === $newPassword) {
        reply(['error' => 'Kata sandi baru harus berbeda dari kata sandi saat ini.'], 422);
    }

    $usersFile = getUsersFile();
    $users = loadUsers();
    if (!isset($users[$username]) || !password_verify($oldPassword, (string)($users[$username]['password_hash'] ?? ''))) {
        recordFailedLogin($ip, $username);
        logAudit('CHANGE_PASSWORD_FAILED', "Gagal verifikasi ganti sandi untuk '$username'.", $username, 'failed');
        reply(['error' => 'Nama pengguna atau kata sandi saat ini tidak cocok.'], 401);
    }
    if (($users[$username]['status_aktif'] ?? 'active') !== 'active') {
        logAudit('CHANGE_PASSWORD_DENIED', "Akun nonaktif mencoba ganti sandi: '$username'.", $username, 'denied');
        reply(['error' => 'Nama pengguna atau kata sandi saat ini tidak cocok.'], 403);
    }

    $newVer = 1;
    try {
        $newVer = updateJsonFileLocked($usersFile, function(array $cur) use ($username, $newPassword) {
            if (!isset($cur[$username])) {
                throw new RuntimeException('Akun tidak ditemukan.');
            }
            $ver = (int)($cur[$username]['session_version'] ?? 1) + 1;
            $cur[$username]['password_hash'] = password_hash($newPassword, PASSWORD_DEFAULT);
            $cur[$username]['session_version'] = $ver;
            $cur[$username]['updated_at'] = date('Y-m-d H:i:s');
            return [$cur, $ver];
        }, []);
    } catch (Throwable $e) {
        reply(['error' => 'Gagal memperbarui kata sandi: ' . $e->getMessage()], 500);
    }

    clearLoginAttempts($ip, $username);

    // Perbarui sesi aktif jika pengguna yang login adalah dirinya sendiri
    $newToken = $_SESSION['token'];
    if (isset($_SESSION['user']['username']) && strtolower((string)$_SESSION['user']['username']) === $username) {
        session_regenerate_id(true);
        $_SESSION['token'] = bin2hex(random_bytes(24));
        $_SESSION['user']['session_version'] = $newVer;
        $_SESSION['auth_at'] = time();
        $_SESSION['last_activity'] = time();
        $newToken = $_SESSION['token'];
        resetSessionSyncCache();
    }

    logAudit('CHANGE_PASSWORD', "Kata sandi staf '$username' berhasil diperbarui.", $username, 'success');
    reply(['ok' => true, 'message' => 'Kata sandi staf berhasil diperbarui!', 'token' => $newToken]);
}

// -------------------------------------------------------------
// KATALOG & LIST KOLEKSI (PUBLIK / STAFF-FILTERED, QUERY SERVER-SIDE OPSIONAL)
// -------------------------------------------------------------
if ($action === 'list') {
    $cfg = getSystemConfig();
    $user = syncSessionUser();
    $role = $user ? normalizeStaffRole((string)$user['role']) : 'guest';
    $isStaffMember = in_array($role, ['admin', 'pustakawan'], true);

    if (!($cfg['allow_guest_browse'] ?? true) && !$isStaffMember) {
        reply([
            'books'                 => [],
            'total_all'             => 0,
            'categories'            => [],
            'guest_browse_disabled' => true,
            'token'                 => $_SESSION['token'],
            'role'                  => 'guest',
            'whatsapp_number'       => $cfg['whatsapp_number'],
            'public_config'         => getPublicConfig($cfg),
            'governance'            => [
                'principles' => ['Mengacu prinsip GB/T 28220', 'Mengacu prinsip GB/T 26816', 'UU No. 28/2014 & UU No. 27/2022', 'RBAC 2-Peran'],
                'total'      => 0,
            ],
        ]);
    }

    $visibleBooks = [];
    $categoriesMap = [];
    foreach (glob("$dir/*/info.json") ?: [] as $file) {
        $meta = readJsonFile($file, []);
        if (!$meta || empty($meta['id'])) {
            continue;
        }
        $pubStatus = strtolower((string)($meta['publication_status'] ?? ($meta['status'] ?? 'published')));
        if (in_array($pubStatus, ['draft', 'archived'], true) && !$isStaffMember) {
            continue;
        }

        $meta['status'] = $pubStatus;
        $meta['publication_status'] = ucfirst($pubStatus);
        $meta['is_downloadable'] = (bool)($meta['is_downloadable'] ?? true);
        $meta['rights_verified'] = (bool)($meta['rights_verified'] ?? false);
        if (!empty($meta['updated'])) {
            $meta['cover'] = "api.php?a=cover&id={$meta['id']}&t={$meta['updated']}";
        } else {
            $meta['cover'] = "api.php?a=cover&id={$meta['id']}";
        }
        $meta['pdf'] = "api.php?a=pdf&id={$meta['id']}";
        $meta['_locked'] = false;

        $catVal = trim((string)($meta['category'] ?? ''));
        if ($catVal !== '') {
            $categoriesMap[$catVal] = true;
        }
        $visibleBooks[] = $meta;
    }

    $totalAll = count($visibleBooks);
    $allCategories = array_keys($categoriesMap);
    sort($allCategories, SORT_LOCALE_STRING);

    // Filter & Sort Server-Side Opsional (FUN-08)
    $q = mb_strtolower(trim((string)($_GET['q'] ?? '')), 'UTF-8');
    $catFilter = trim((string)($_GET['category'] ?? ''));
    $sortParam = (string)($_GET['sort'] ?? 'latest');

    $filtered = array_values(array_filter($visibleBooks, function(array $b) use ($q, $catFilter) {
        if ($catFilter !== '' && ($b['category'] ?? '') !== $catFilter) {
            return false;
        }
        if ($q !== '') {
            $haystack = mb_strtolower(
                ($b['title'] ?? '') . ' ' .
                ($b['creator'] ?? '') . ' ' .
                ($b['isbn'] ?? '') . ' ' .
                ($b['subject'] ?? '') . ' ' .
                ($b['category'] ?? ''),
                'UTF-8'
            );
            if (!str_contains($haystack, $q)) {
                return false;
            }
        }
        return true;
    }));

    if ($sortParam === 'title_asc') {
        usort($filtered, fn($a, $b) => strcasecmp((string)($a['title'] ?? ''), (string)($b['title'] ?? '')));
    } elseif ($sortParam === 'title_desc') {
        usort($filtered, fn($a, $b) => strcasecmp((string)($b['title'] ?? ''), (string)($a['title'] ?? '')));
    } elseif ($sortParam === 'year_desc') {
        usort($filtered, fn($a, $b) => (int)($b['publication_year'] ?? 0) <=> (int)($a['publication_year'] ?? 0));
    } else {
        usort($filtered, fn($a, $b) => ($b['added'] ?? 0) <=> ($a['added'] ?? 0));
    }

    $totalFiltered = count($filtered);
    $paginationInfo = null;
    $outBooks = $filtered;
    if (isset($_GET['page'])) {
        $page = max(1, (int)$_GET['page']);
        $perPage = max(1, min(48, (int)($_GET['per_page'] ?? 8)));
        $totalPages = max(1, (int)ceil($totalFiltered / $perPage));
        $page = min($page, $totalPages);
        $offset = ($page - 1) * $perPage;
        $outBooks = array_slice($filtered, $offset, $perPage);
        $paginationInfo = [
            'page'        => $page,
            'per_page'    => $perPage,
            'total_items' => $totalFiltered,
            'total_pages' => $totalPages,
        ];
    }

    reply([
        'books'                 => $outBooks,
        'total_all'             => $totalAll,
        'total_filtered'        => $totalFiltered,
        'categories'            => $allCategories,
        'pagination'            => $paginationInfo,
        'guest_browse_disabled' => false,
        'token'                 => $_SESSION['token'],
        'role'                  => $role,
        'whatsapp_number'       => $cfg['whatsapp_number'],
        'public_config'         => getPublicConfig($cfg),
        'governance'            => [
            'principles' => ['Mengacu prinsip GB/T 28220', 'Mengacu prinsip GB/T 26816', 'UU No. 28/2014 & UU No. 27/2022', 'RBAC 2-Peran'],
            'total'      => $totalAll,
        ],
    ]);
}

// -------------------------------------------------------------
// STATISTIK KOLEKSI & PEMERIKSAAN INTEGRITAS (Pustakawan & Admin)
// -------------------------------------------------------------
if ($action === 'stats') {
    requireRole(['pustakawan', 'admin']);
    $total = 0; $published = 0; $archived = 0; $draft = 0;
    $categories = [];

    foreach (glob("$dir/*/info.json") ?: [] as $file) {
        $meta = readJsonFile($file, []);
        if (!$meta) continue;
        $total++;
        $st = strtolower((string)($meta['publication_status'] ?? ($meta['status'] ?? 'published')));
        if ($st === 'archived') $archived++;
        elseif ($st === 'draft') $draft++;
        else $published++;

        $cat = (string)($meta['category'] ?? 'Umum');
        $categories[$cat] = ($categories[$cat] ?? 0) + 1;
    }

    $complaints = readJsonFile(getComplaintsFile(), []);
    reply([
        'total'         => $total,
        'published'     => $published,
        'archived'      => $archived,
        'draft'         => $draft,
        'reports_count' => count($complaints),
        'categories'    => $categories,
    ]);
}

// Verifikasi Integritas SHA-256 Berkas Koleksi (DATA-04)
if ($action === 'verify_integrity') {
    requireRole(['pustakawan', 'admin']);
    $results = [];
    $okCount = 0;
    $issueCount = 0;

    foreach (glob("$dir/*/info.json") ?: [] as $file) {
        $meta = readJsonFile($file, []);
        if (!$meta || empty($meta['id'])) {
            continue;
        }
        $bookDir = dirname($file);
        $bookId = (string)$meta['id'];
        $pdfStatus = verifyBookPdfIntegrity($bookDir, $meta);
        $hasCover = is_file("$bookDir/cover.jpg");
        $rightsOk = (bool)($meta['rights_verified'] ?? false) && !isPlaceholderRightsEvidence((string)($meta['rights_evidence'] ?? ''));

        if ($pdfStatus === 'ok' && $hasCover) {
            $okCount++;
        } else {
            $issueCount++;
        }

        $results[] = [
            'id'              => $bookId,
            'collection_id'   => (string)($meta['collection_id'] ?? ''),
            'title'           => (string)($meta['title'] ?? ''),
            'status'          => (string)($meta['status'] ?? 'published'),
            'pdf_integrity'   => $pdfStatus,
            'has_cover'       => $hasCover,
            'rights_verified' => $rightsOk,
            'checksum_sha256' => (string)($meta['checksum_sha256'] ?? ''),
        ];
    }

    logAudit('VERIFY_INTEGRITY', "Pemeriksaan integritas SHA-256: $okCount sehat, $issueCount bermasalah.");
    reply([
        'ok'           => true,
        'checked_at'   => date('Y-m-d H:i:s'),
        'total'        => count($results),
        'healthy'      => $okCount,
        'issues_count' => $issueCount,
        'items'        => $results,
    ]);
}

// Health Check Sistem (OPS-04 — Khusus Admin)
if ($action === 'health') {
    requireRole(['admin']);
    $cfg = getSystemConfig();
    $limits = getEffectiveUploadLimits($cfg);
    $freeBytes = @disk_free_space($dir);
    $complaints = readJsonFile(getComplaintsFile(), []);
    $openReports = count(array_filter($complaints, fn($c) => ($c['status'] ?? 'Menunggu') !== 'Selesai'));

    reply([
        'ok'               => true,
        'checked_at'       => date('Y-m-d H:i:s'),
        'php_version'      => PHP_VERSION,
        'data_writable'    => is_writable($dir),
        'disk_free_mb'     => $freeBytes !== false ? round($freeBytes / (1024 * 1024), 1) : null,
        'extensions'       => [
            'zip'     => class_exists('ZipArchive'),
            'finfo'   => class_exists('finfo'),
            'gd'      => function_exists('imagecreatefromjpeg'),
            'openssl' => extension_loaded('openssl'),
        ],
        'upload_limits'    => $limits,
        'open_reports'     => $openReports,
        'audit_months'     => count(glob(getAuditDir() . '/audit-*.jsonl') ?: []),
    ]);
}

// -------------------------------------------------------------
// AUDIT LOGS VIEWER & EKSPOR — HANYA ADMIN (DATA-05)
// -------------------------------------------------------------
if ($action === 'audit_logs') {
    requireRole(['admin']);
    $auditDir = getAuditDir();
    $monthFilter = trim((string)($_GET['month'] ?? ''));

    $monthFiles = glob("$auditDir/audit-*.jsonl") ?: [];
    rsort($monthFiles);
    $availableMonths = [];
    foreach ($monthFiles as $mf) {
        if (preg_match('/audit-(\d{4}-\d{2})\.jsonl$/', $mf, $m)) {
            $availableMonths[] = $m[1];
        }
    }

    $logs = [];
    foreach ($monthFiles as $mf) {
        if ($monthFilter !== '' && !str_ends_with($mf, "audit-$monthFilter.jsonl")) {
            continue;
        }
        $lines = @file($mf, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        // Baca terbaru dulu per file
        for ($idx = count($lines) - 1; $idx >= 0; $idx--) {
            $entry = json_decode($lines[$idx], true);
            if (is_array($entry)) {
                $logs[] = [
                    'id'        => (string)($entry['id'] ?? ''),
                    'timestamp' => (string)($entry['timestamp'] ?? ''),
                    'actor'     => (string)($entry['actor'] ?? ''),
                    'role'      => (string)($entry['role'] ?? ''),
                    'action'    => (string)($entry['action'] ?? ''),
                    'result'    => (string)($entry['result'] ?? 'success'),
                    'detail'    => (string)($entry['detail'] ?? ''),
                    'ip'        => (string)($entry['ip'] ?? ''),
                ];
            }
        }
    }

    // Gabungkan log legacy bila ada dan tidak sedang memfilter bulan tertentu
    $legacyFile = "$dir/.audit_log.json";
    if ($monthFilter === '' && is_file($legacyFile)) {
        $legacy = readJsonFile($legacyFile, []);
        foreach ($legacy as $entry) {
            if (!is_array($entry)) continue;
            $logs[] = [
                'id'        => (string)($entry['id'] ?? ''),
                'timestamp' => (string)($entry['timestamp'] ?? ''),
                'actor'     => (string)($entry['actor'] ?? ''),
                'role'      => (string)($entry['role'] ?? 'staff'),
                'action'    => (string)($entry['action'] ?? ''),
                'result'    => (string)($entry['result'] ?? 'success'),
                'detail'    => (string)($entry['detail'] ?? ''),
                'ip'        => (string)($entry['ip'] ?? ''),
            ];
        }
    }

    usort($logs, fn($a, $b) => strcmp($b['timestamp'], $a['timestamp']));

    if (($_GET['export'] ?? '') === '1') {
        header('Content-Disposition: attachment; filename="lembarloka-audit-logs-' . date('Ymd-His') . '.json"');
        reply([
            'exported_at'      => date('Y-m-d H:i:s'),
            'retention_months' => 12,
            'total_entries'    => count($logs),
            'logs'             => $logs,
        ]);
    }

    reply([
        'logs'             => array_slice($logs, 0, 500),
        'total_entries'    => count($logs),
        'months'           => $availableMonths,
        'retention_months' => 12,
    ]);
}

// -------------------------------------------------------------
// LAPORAN PENGADUAN & KENDALA (ANTI-SPAM, ATOMIK, ID UNIK — SEC-09)
// -------------------------------------------------------------
if ($action === 'complaints_list' || $action === 'reports') {
    requireRole(['pustakawan', 'admin']);
    $complaints = readJsonFile(getComplaintsFile(), []);
    reply(['complaints' => $complaints]);
}

if ($action === 'complaint_add' || $action === 'report_issue') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        reply(['error' => 'Gunakan POST.'], 405);
    }
    requireCsrfToken();

    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
    $user = syncSessionUser();
    $isStaffMember = $user !== null;
    $rateFile = "$dir/.complaint_rate.json";
    $maxPerWindow = $isStaffMember ? 30 : 5;

    if (isRateLimited($rateFile, $ip, '', 900, $maxPerWindow)) {
        logAudit('COMPLAINT_RATE_LIMITED', "Pengiriman pengaduan dibatasi sementara karena terlalu sering.", 'Pembaca', 'denied', true);
        reply(['error' => 'Terlalu banyak pengiriman laporan dalam waktu singkat. Coba lagi beberapa menit lagi.'], 429);
    }

    if ($isStaffMember) {
        $reqType = cleanText((string)($_POST['reporter_type'] ?? ''), 30);
        $reporterType = in_array($reqType, ['Pembaca', 'Pustakawan', 'Admin'], true)
            ? $reqType
            : (normalizeStaffRole((string)$user['role']) === 'admin' ? 'Admin' : 'Pustakawan');
    } else {
        $reporterType = 'Pembaca';
    }

    $reporterName = cleanText((string)($_POST['reporter_name'] ?? ($_POST['reporter'] ?? 'Pengguna WhatsApp')), 100) ?: 'Pembaca Umum';
    $category = cleanText((string)($_POST['category'] ?? 'Kendala membaca buku'), 100) ?: 'Kendala membaca buku';
    $bookTitle = cleanText((string)($_POST['book_title'] ?? ($_POST['title'] ?? '-')), 200) ?: '-';
    $message = cleanText((string)($_POST['message'] ?? ''), 2000);

    if (mb_strlen($message, 'UTF-8') < 5) {
        reply(['error' => 'Uraian laporan/pengaduan minimal 5 karakter (maks 2000).'], 422);
    }

    $idNum = 'LAP-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
    $entry = [
        'id'            => $idNum,
        'timestamp'     => date('Y-m-d H:i:s'),
        'reporter_type' => $reporterType,
        'reporter_name' => $reporterName,
        'category'      => $category,
        'book_title'    => $bookTitle,
        'message'       => $message,
        'status'        => 'Menunggu',
        'admin_notes'   => '',
    ];

    try {
        updateJsonFileLocked(getComplaintsFile(), function(array $cur) use ($entry) {
            array_unshift($cur, $entry);
            return [$cur, $entry];
        }, []);
    } catch (Throwable $e) {
        reply(['error' => 'Gagal menyimpan laporan pengaduan: ' . $e->getMessage()], 500);
    }

    recordRateEvent($rateFile, $ip, '', 900);
    logAudit('SUBMIT_COMPLAINT', "Laporan [$idNum] ($reporterType - $category) terkait '$bookTitle'", $reporterName, 'success', !$isStaffMember);
    reply(['ok' => true, 'complaint' => $entry], 201);
}

if ($action === 'complaint_update_status') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        reply(['error' => 'Gunakan POST.'], 405);
    }
    requireCsrfToken();
    requireRole(['admin']);

    $reportId = cleanText((string)($_POST['id'] ?? ''), 60);
    $newStatus = cleanText((string)($_POST['status'] ?? ''), 30);
    $adminNotes = cleanText((string)($_POST['admin_notes'] ?? ''), 1000);

    if (!in_array($newStatus, ['Menunggu', 'Diproses', 'Selesai'], true)) {
        reply(['error' => 'Status tidak valid (Pilih: Menunggu, Diproses, atau Selesai).'], 422);
    }

    try {
        $found = updateJsonFileLocked(getComplaintsFile(), function(array $complaints) use ($reportId, $newStatus, $adminNotes) {
            $hit = false;
            foreach ($complaints as &$item) {
                if (($item['id'] ?? '') === $reportId) {
                    $item['status'] = $newStatus;
                    if ($adminNotes !== '') {
                        $item['admin_notes'] = $adminNotes;
                    }
                    $item['updated_at'] = date('Y-m-d H:i:s');
                    $hit = true;
                    break;
                }
            }
            unset($item);
            return [$complaints, $hit];
        }, []);
    } catch (Throwable $e) {
        reply(['error' => 'Gagal memperbarui status laporan: ' . $e->getMessage()], 500);
    }

    if (!$found) {
        reply(['error' => 'Laporan tidak ditemukan.'], 404);
    }

    logAudit('UPDATE_COMPLAINT', "Status laporan [$reportId] diubah menjadi '$newStatus'.");
    reply(['ok' => true, 'id' => $reportId, 'status' => $newStatus]);
}

// -------------------------------------------------------------
// BACKUP & EKSPOR KATALOG V2 (DENGAN MANIFEST CHECKSUM — DATA-02, DATA-03)
// -------------------------------------------------------------
if ($action === 'backup') {
    requireRole(['pustakawan', 'admin']);
    $books = [];
    foreach (glob("$dir/*/info.json") ?: [] as $file) {
        $meta = readJsonFile($file, []);
        if ($meta) $books[] = $meta;
    }
    $backupData = [
        'system'         => 'LembarLoka Digital Library Platform',
        'schema_version' => '2.0',
        'export_date'    => date('Y-m-d H:i:s'),
        'scope'          => 'Metadata katalog buku saja (tidak mencakup berkas PDF biner atau akun staf).',
        'total_items'    => count($books),
        'items'          => $books,
    ];
    header('Content-Disposition: attachment; filename="lembarloka-catalog-metadata-' . date('YmdHis') . '.json"');
    reply($backupData);
}

if ($action === 'backup_full') {
    requireRole(['pustakawan', 'admin']);
    if (!class_exists('ZipArchive')) {
        reply(['error' => 'Ekstensi PHP ZipArchive tidak aktif pada server.'], 500);
    }

    $zipFile = tempnam(sys_get_temp_dir(), 'lembarloka_backup_') . '.zip';
    $zip = new ZipArchive();
    if ($zip->open($zipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        reply(['error' => 'Gagal membuat arsip ZIP di server.'], 500);
    }

    $catalog = [];
    $filesManifest = [];
    $addLocalFile = function(string $localPath, string $zipPath) use ($zip, &$filesManifest): void {
        if (is_file($localPath)) {
            $zip->addFile($localPath, $zipPath);
            $filesManifest[$zipPath] = strtolower((string)hash_file('sha256', $localPath));
        }
    };

    foreach (glob("$dir/*/info.json") ?: [] as $file) {
        $meta = readJsonFile($file, []);
        if ($meta && !empty($meta['id'])) {
            $catalog[] = $meta;
            $bookDir = dirname($file);
            $bookId = basename($bookDir);
            if (!preg_match('/^[a-f0-9]{32}$/', $bookId)) {
                continue;
            }
            $addLocalFile($file, "koleksi/$bookId/info.json");
            $addLocalFile("$bookDir/book.pdf", "koleksi/$bookId/book.pdf");
            $addLocalFile("$bookDir/cover.jpg", "koleksi/$bookId/cover.jpg");
        }
    }

    $addLocalFile(getComplaintsFile(), 'system/.complaints.json');
    $addLocalFile(getConfigFile(), 'system/.config.json');
    if (is_file("$dir/.audit_log.json")) {
        $addLocalFile("$dir/.audit_log.json", 'system/.audit_log.json');
    }
    foreach (glob(getAuditDir() . '/audit-*.jsonl') ?: [] as $auditFile) {
        $addLocalFile($auditFile, 'system/audit_logs/' . basename($auditFile));
    }

    // Ringkasan akun tanpa password_hash demi keamanan (DATA-02)
    $accountsSummary = [];
    foreach (loadUsers() as $u) {
        $accountsSummary[] = [
            'id'           => (string)($u['id'] ?? ''),
            'username'     => (string)($u['username'] ?? ''),
            'name'         => (string)($u['name'] ?? ''),
            'role'         => (string)($u['role'] ?? ''),
            'status_aktif' => (string)($u['status_aktif'] ?? 'active'),
        ];
    }

    $backupId = 'BKP-' . date('Ymd-His') . '-' . strtoupper(bin2hex(random_bytes(3)));
    $manifest = [
        'schema_version'   => '2.0',
        'backup_id'        => $backupId,
        'system'           => 'LembarLoka Digital Library Platform',
        'backup_type'      => 'Full Archive (Koleksi PDF, Sampul, Metadata, Konfigurasi, Pengaduan, Log Audit)',
        'export_date'      => date('Y-m-d H:i:s'),
        'total_books'      => count($catalog),
        'scope'            => [
            'included'              => ['koleksi/*/info.json', 'koleksi/*/book.pdf', 'koleksi/*/cover.jpg', 'system/.config.json', 'system/.complaints.json', 'system/audit_logs/*.jsonl'],
            'excluded_for_security' => ['koleksi/.users.json (hash kata sandi tidak diekspor)', 'koleksi/.login_attempts.json'],
            'account_recovery_note' => 'Saat memulihkan pada server baru, buat ulang akun admin melalui CLI scripts/init_staff.php atau variabel lingkungan.',
        ],
        'accounts_summary' => $accountsSummary,
        'files'            => $filesManifest,
    ];
    $zip->addFromString('manifest.json', json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    $zip->close();

    $zipSize = (int)filesize($zipFile);
    $outName = 'lembarloka-full-backup-' . date('Ymd-His') . '.zip';
    logAudit('BACKUP_FULL', "Backup penuh v2.0 ($backupId) diunduh ($outName, " . count($catalog) . " buku).");
    session_write_close();
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $outName . '"');
    header('Content-Length: ' . $zipSize);
    readfile($zipFile);
    @unlink($zipFile);
    exit;
}

// -------------------------------------------------------------
// MANAJEMEN PENGGUNA STAF & KONFIGURASI — HANYA ADMIN
// -------------------------------------------------------------
if ($action === 'users_list') {
    requireRole(['admin']);
    $users = loadUsers();
    $list = [];
    foreach ($users as $u) {
        $list[] = [
            'id'           => $u['id'] ?? '',
            'username'     => $u['username'],
            'name'         => $u['name'],
            'email'        => $u['email'] ?? '',
            'role'         => normalizeStaffRole((string)($u['role'] ?? 'pustakawan')),
            'status_aktif' => $u['status_aktif'] ?? 'active',
            'created_at'   => $u['created_at'] ?? '-',
            'updated_at'   => $u['updated_at'] ?? '-',
        ];
    }
    reply(['users' => $list]);
}

if ($action === 'config_get') {
    requireRole(['admin']);
    $cfg = getSystemConfig();
    reply(['config' => $cfg, 'limits' => getEffectiveUploadLimits($cfg)]);
}

// -------------------------------------------------------------
// OPERASI POST MANAGEMENT (WAJIB POST + CSRF + SESI STAF TERVALIDASI + RBAC)
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    reply(['error' => 'Gunakan POST.'], 405);
}
requireCsrfToken();

$activeUser = syncSessionUser();
if (!$activeUser) {
    reply(['error' => 'Akses ditolak. Silakan masuk sebagai staf yang aktif.'], 401);
}
if (!is_writable($dir)) {
    reply(['error' => 'Folder koleksi harus tersedia dan dapat ditulis oleh server.'], 500);
}

// -------------------------------------------------------------
// RESTORE ARSIP BACKUP ZIP V2 (WHITELIST KETAT, KUOTA, DRY-RUN, & ROLLBACK — SEC-08, DATA-03)
// -------------------------------------------------------------
if ($action === 'backup_restore_full') {
    requireRole(['admin']);
    if (!class_exists('ZipArchive')) {
        reply(['error' => 'Ekstensi PHP ZipArchive tidak aktif pada server.'], 500);
    }
    if (!isset($_FILES['backup_zip']) || ($_FILES['backup_zip']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        reply(['error' => 'Berkas arsip cadangan (.zip) wajib diunggah.'], 422);
    }

    $zipSize = (int)($_FILES['backup_zip']['size'] ?? 0);
    $maxZipUploadBytes = 50 * 1024 * 1024;
    if ($zipSize < 22 || $zipSize > $maxZipUploadBytes) {
        reply(['error' => 'Ukuran arsip ZIP tidak valid atau melampaui batas maksimal 50 MB.'], 422);
    }

    $tmpPath = (string)$_FILES['backup_zip']['tmp_name'];
    $zip = new ZipArchive();
    if ($zip->open($tmpPath) !== true) {
        reply(['error' => 'Berkas yang diunggah bukan format arsip ZIP yang sah.'], 422);
    }

    $dryRun = filter_var($_POST['dry_run'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $maxEntries = 2000;
    $maxTotalUncompressed = 150 * 1024 * 1024;
    $totalDeclaredUncomp = 0;
    $seenNames = [];
    $manifestRaw = null;
    $entriesToExtract = [];

    if ($zip->numFiles < 1 || $zip->numFiles > $maxEntries) {
        $zip->close();
        reply(['error' => "Jumlah entri dalam arsip ZIP melebihi batas aman (maks $maxEntries entri)."], 422);
    }

    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        $entryName = (string)($stat['name'] ?? '');
        $uncompSize = (int)($stat['size'] ?? 0);
        $compSize = (int)($stat['comp_size'] ?? 0);

        // Tolak symlink Unix (mode 0120000)
        $opsys = 0;
        $extAttr = 0;
        if (method_exists($zip, 'getExternalAttributesIndex') && $zip->getExternalAttributesIndex($i, $opsys, $extAttr)) {
            $unixMode = ($extAttr >> 16) & 0170000;
            if ($unixMode === 0120000) {
                $zip->close();
                logAudit('RESTORE_REJECTED', "Restore ditolak: arsip mengandung symlink ('$entryName').", '', 'denied');
                reply(['error' => 'Arsip ditolak: symlink tidak diizinkan dalam paket backup.'], 422);
            }
        }

        // Tolak karakter berbahaya & path traversal
        if ($entryName === '' || str_contains($entryName, '..') || str_contains($entryName, '\\') ||
            str_contains($entryName, "\0") || str_contains($entryName, ':') || str_starts_with($entryName, '/')) {
            $zip->close();
            logAudit('RESTORE_REJECTED', "Restore ditolak: jalur path tidak aman ('$entryName').", '', 'denied');
            reply(['error' => "Arsip ditolak: terdapat path ilegal ('$entryName')."], 422);
        }

        if (isset($seenNames[$entryName])) {
            $zip->close();
            reply(['error' => "Arsip ditolak: entri duplikat terdeteksi ('$entryName')."], 422);
        }
        $seenNames[$entryName] = true;

        // Entri direktori diizinkan hanya jika sesuai awalan whitelist
        if (str_ends_with($entryName, '/')) {
            if (!preg_match('#^(?:koleksi/(?:[a-f0-9]{32}/)?|system/(?:audit_logs/)?)$#', $entryName)) {
                $zip->close();
                reply(['error' => "Arsip ditolak: direktori di luar whitelist ('$entryName')."], 422);
            }
            continue;
        }

        // Whitelist pola berkas ketat
        $isManifest = ($entryName === 'manifest.json');
        $isBookFile = (bool)preg_match('#^koleksi/[a-f0-9]{32}/(info\.json|book\.pdf|cover\.jpg)$#', $entryName);
        $isSysJson = in_array($entryName, ['system/.config.json', 'system/.complaints.json', 'system/.audit_log.json'], true);
        $isAuditJsonl = (bool)preg_match('#^system/audit_logs/audit-\d{4}-\d{2}\.jsonl$#', $entryName);

        if (!$isManifest && !$isBookFile && !$isSysJson && !$isAuditJsonl) {
            $zip->close();
            logAudit('RESTORE_REJECTED', "Restore ditolak: berkas di luar whitelist ('$entryName').", '', 'denied');
            reply(['error' => "Arsip ditolak: berkas '$entryName' tidak termasuk struktur backup yang diizinkan."], 422);
        }

        // Kuota ukuran per tipe file & deteksi rasio zip bomb
        $perFileLimit = 2 * 1024 * 1024;
        if (str_ends_with($entryName, '/book.pdf')) {
            $perFileLimit = 50 * 1024 * 1024;
        } elseif (str_ends_with($entryName, '/cover.jpg')) {
            $perFileLimit = 5 * 1024 * 1024;
        }
        if ($uncompSize < 0 || $uncompSize > $perFileLimit) {
            $zip->close();
            reply(['error' => "Arsip ditolak: ukuran '$entryName' melampaui batas wajar."], 422);
        }
        if ($compSize > 0 && $uncompSize > 1048576 && ($uncompSize / $compSize) > 100) {
            $zip->close();
            logAudit('RESTORE_REJECTED', "Restore ditolak: terindikasi rasio kompresi ekstrem pada '$entryName'.", '', 'denied');
            reply(['error' => 'Arsip ditolak: terdeteksi anomali rasio kompresi (zip bomb).'], 422);
        }

        $totalDeclaredUncomp += $uncompSize;
        if ($totalDeclaredUncomp > $maxTotalUncompressed) {
            $zip->close();
            reply(['error' => 'Arsip ditolak: total ukuran ekstraksi melampaui kuota maksimal 150 MB.'], 422);
        }

        if ($isManifest) {
            $manifestRaw = $zip->getFromIndex($i);
        } else {
            $entriesToExtract[] = [
                'name'  => $entryName,
                'limit' => $perFileLimit,
            ];
        }
    }

    if ($manifestRaw === null || $manifestRaw === false) {
        $zip->close();
        reply(['error' => 'Arsip ditolak: manifest.json wajib tersedia dalam paket backup v2.0.'], 422);
    }

    $manifest = json_decode((string)$manifestRaw, true);
    if (!is_array($manifest) || ($manifest['schema_version'] ?? '') !== '2.0' || !is_array($manifest['files'] ?? null)) {
        $zip->close();
        reply(['error' => 'Arsip ditolak: manifest.json tidak valid atau versi skema tidak didukung (harus v2.0).'], 422);
    }

    // Ekstrak seluruh file ke direktori staging terisolasi
    $stageDir = "$dir/.restore-stage-" . bin2hex(random_bytes(8));
    if (!@mkdir($stageDir, 0750, true)) {
        $zip->close();
        reply(['error' => 'Gagal menyiapkan ruang staging pemulihan di server.'], 500);
    }

    $zipClosed = false;
    $totalExtractedBytes = 0;
    $extractedFiles = [];
    try {
        foreach ($entriesToExtract as $item) {
            $entryName = $item['name'];
            $fileLimit = $item['limit'];
            $destPath = $stageDir . '/' . $entryName;
            $destParent = dirname($destPath);
            if (!is_dir($destParent) && !@mkdir($destParent, 0750, true)) {
                throw new RuntimeException("Gagal membuat direktori staging untuk '$entryName'.");
            }

            $inStream = $zip->getStream($entryName);
            $outFp = @fopen($destPath, 'wb');
            if (!$inStream || !$outFp) {
                if ($inStream) fclose($inStream);
                if ($outFp) fclose($outFp);
                throw new RuntimeException("Gagal membaca entri arsip '$entryName'.");
            }

            $written = 0;
            while (!feof($inStream)) {
                $chunk = fread($inStream, 65536);
                if ($chunk === false) {
                    fclose($inStream);
                    fclose($outFp);
                    throw new RuntimeException("Gagal mendekode stream entri '$entryName'.");
                }
                $written += strlen($chunk);
                $totalExtractedBytes += strlen($chunk);
                if ($written > $fileLimit || $totalExtractedBytes > $maxTotalUncompressed) {
                    fclose($inStream);
                    fclose($outFp);
                    throw new RuntimeException("Ukuran aktual berkas '$entryName' melampaui batas kuota.");
                }
                fwrite($outFp, $chunk);
            }
            fclose($inStream);
            fclose($outFp);
            $extractedFiles[$entryName] = $destPath;
        }
        $zip->close();
        $zipClosed = true;

        // Verifikasi kecocokan penuh dengan daftar & SHA-256 pada manifest.json (DATA-03)
        $manifestFiles = $manifest['files'];
        if (count($manifestFiles) !== count($extractedFiles)) {
            throw new RuntimeException('Jumlah berkas dalam arsip tidak sesuai dengan daftar manifest.json.');
        }
        foreach ($manifestFiles as $relPath => $expectedHash) {
            if (!isset($extractedFiles[$relPath])) {
                throw new RuntimeException("Berkas '$relPath' yang tercatat di manifest hilang dari arsip.");
            }
            $actualHash = strtolower((string)hash_file('sha256', $extractedFiles[$relPath]));
            if (!hash_equals(strtolower((string)$expectedHash), $actualHash)) {
                throw new RuntimeException("Checksum SHA-256 berkas '$relPath' tidak cocok (arsip korup/diubah).");
            }
        }

        // Validasi isi koleksi di staging (metadata + PDF + sampul)
        $stagedBookDirs = glob("$stageDir/koleksi/*", GLOB_ONLYDIR) ?: [];
        $booksCount = 0;
        foreach ($stagedBookDirs as $bDir) {
            $bId = basename($bDir);
            $infoFile = "$bDir/info.json";
            if (!is_file($infoFile)) {
                throw new RuntimeException("Folder koleksi '$bId' di arsip tidak memiliki info.json.");
            }
            $bMeta = json_decode((string)@file_get_contents($infoFile), true);
            if (!is_array($bMeta) || ($bMeta['id'] ?? '') !== $bId) {
                throw new RuntimeException("Metadata info.json pada koleksi '$bId' tidak valid.");
            }
            if (is_file("$bDir/book.pdf")) {
                $pdfErr = validateUploadedPdf("$bDir/book.pdf", 'book.pdf', (int)filesize("$bDir/book.pdf"), 50 * 1024 * 1024);
                if ($pdfErr !== null) {
                    throw new RuntimeException("PDF koleksi '$bId' gagal validasi: $pdfErr");
                }
                if (!empty($bMeta['checksum_sha256'])) {
                    $pdfHash = strtolower((string)hash_file('sha256', "$bDir/book.pdf"));
                    if (!hash_equals(strtolower((string)$bMeta['checksum_sha256']), $pdfHash)) {
                        throw new RuntimeException("Checksum PDF pada koleksi '$bId' tidak sesuai dengan info.json.");
                    }
                }
            }
            if (is_file("$bDir/cover.jpg")) {
                $imgInfo = @getimagesize("$bDir/cover.jpg");
                if (!$imgInfo || (int)$imgInfo[2] !== IMAGETYPE_JPEG) {
                    throw new RuntimeException("Sampul cover.jpg koleksi '$bId' bukan JPEG valid.");
                }
            }
            $booksCount++;
        }

        // Jika Dry-Run: laporkan hasil tanpa menyentuh live
        if ($dryRun) {
            deleteDirRecursive($stageDir);
            $bkpId = (string)($manifest['backup_id'] ?? '-');
            logAudit('RESTORE_DRY_RUN', "Uji validasi ZIP ($bkpId) lulus: $booksCount buku, " . count($extractedFiles) . " file terverifikasi.");
            reply([
                'ok'             => true,
                'dry_run'        => true,
                'backup_id'      => $bkpId,
                'books_count'    => $booksCount,
                'files_verified' => count($extractedFiles),
                'message'        => "Uji validasi berhasil! Arsip sah ($bkpId): $booksCount buku & " . count($extractedFiles) . " file terverifikasi SHA-256. Tidak ada data live yang diubah.",
            ]);
        }

        // Restore nyata dengan snapshot rollback (DATA-03)
        $rollbackDir = "$dir/.restore-rollback-" . bin2hex(random_bytes(8));
        if (!@mkdir($rollbackDir, 0750, true)) {
            throw new RuntimeException('Gagal membuat direktori snapshot rollback.');
        }

        $rollbackOps = [];
        try {
            foreach ($stagedBookDirs as $bDir) {
                $bId = basename($bDir);
                $liveBookDir = "$dir/$bId";
                $rbBookDir = "$rollbackDir/$bId";
                if (is_dir($liveBookDir)) {
                    if (!@rename($liveBookDir, $rbBookDir)) {
                        throw new RuntimeException("Gagal mencadangkan folder koleksi '$bId' untuk rollback.");
                    }
                    $rollbackOps[] = ['live' => $liveBookDir, 'backup' => $rbBookDir];
                } else {
                    $rollbackOps[] = ['live' => $liveBookDir, 'backup' => null];
                }
                if (!@rename($bDir, $liveBookDir)) {
                    throw new RuntimeException("Gagal memulihkan folder koleksi '$bId' ke direktori aktif.");
                }
            }

            foreach (['.config.json', '.complaints.json', '.audit_log.json'] as $sysFile) {
                $stagedSys = "$stageDir/system/$sysFile";
                if (!is_file($stagedSys)) {
                    continue;
                }
                $liveSys = "$dir/$sysFile";
                $rbSys = "$rollbackDir/$sysFile";
                if (is_file($liveSys)) {
                    @copy($liveSys, $rbSys);
                    $rollbackOps[] = ['live' => $liveSys, 'backup' => $rbSys, 'is_file' => true];
                } else {
                    $rollbackOps[] = ['live' => $liveSys, 'backup' => null, 'is_file' => true];
                }
                if (!@rename($stagedSys, $liveSys)) {
                    throw new RuntimeException("Gagal memulihkan konfigurasi '$sysFile'.");
                }
            }

            foreach (glob("$stageDir/system/audit_logs/audit-*.jsonl") ?: [] as $stagedAudit) {
                $liveAudit = getAuditDir() . '/' . basename($stagedAudit);
                @copy($stagedAudit, $liveAudit);
            }

            deleteDirRecursive($rollbackDir);
            deleteDirRecursive($stageDir);
        } catch (Throwable $swapErr) {
            // Rollback otomatis ke kondisi sebelum restore
            foreach (array_reverse($rollbackOps) as $op) {
                if (!empty($op['is_file'])) {
                    if ($op['backup'] && is_file($op['backup'])) {
                        @rename($op['backup'], $op['live']);
                    } else {
                        @unlink($op['live']);
                    }
                } else {
                    if (is_dir($op['live'])) {
                        deleteDirRecursive($op['live']);
                    }
                    if ($op['backup'] && is_dir($op['backup'])) {
                        @rename($op['backup'], $op['live']);
                    }
                }
            }
            deleteDirRecursive($rollbackDir);
            throw $swapErr;
        }

        $bkpId = (string)($manifest['backup_id'] ?? '-');
        logAudit('RESTORE_FULL', "Pemulihan arsip backup ZIP v2.0 berhasil ($bkpId: $booksCount buku, " . count($extractedFiles) . " file terverifikasi).");
        reply([
            'ok'          => true,
            'dry_run'     => false,
            'backup_id'   => $bkpId,
            'books_count' => $booksCount,
            'message'     => "Pemulihan berhasil ($bkpId)! Sebanyak $booksCount judul buku dan " . count($extractedFiles) . " berkas dipulihkan terverifikasi SHA-256.",
        ]);
    } catch (Throwable $e) {
        if (!$zipClosed) {
            @$zip->close();
        }
        deleteDirRecursive($stageDir);
        logAudit('RESTORE_FAILED', "Pemulihan ZIP gagal/dibatalkan: " . $e->getMessage(), '', 'failed');
        reply(['error' => $e->getMessage()], 422);
    }
}

// Pembersihan Log Audit Lama (> 12 bulan) — HANYA Admin (DATA-05)
if ($action === 'audit_prune') {
    requireRole(['admin']);
    $auditDir = getAuditDir();
    $cutoffMonth = date('Y-m', strtotime('-12 months'));
    $removedFiles = 0;
    foreach (glob("$auditDir/audit-*.jsonl") ?: [] as $mf) {
        if (preg_match('/audit-(\d{4}-\d{2})\.jsonl$/', $mf, $m)) {
            if ($m[1] < $cutoffMonth && @unlink($mf)) {
                $removedFiles++;
            }
        }
    }
    logAudit('AUDIT_PRUNE', "Pembersihan arsip log audit lebih tua dari $cutoffMonth ($removedFiles berkas dihapus).");
    reply(['ok' => true, 'removed_files' => $removedFiles, 'cutoff_month' => $cutoffMonth]);
}

// Simpan Konfigurasi Sistem — HANYA Admin
if ($action === 'config_save') {
    requireRole(['admin']);
    $configFile = getConfigFile();
    $maxMb = (int)($_POST['max_upload_size_mb'] ?? 10);
    if ($maxMb < 1 || $maxMb > 50) {
        reply(['error' => 'Batas ukuran unggah harus antara 1 hingga 50 MB.'], 422);
    }
    $sysName = cleanText((string)($_POST['system_name'] ?? 'LembarLoka Perpustakaan Digital'), 120);
    if ($sysName === '') {
        $sysName = 'LembarLoka Perpustakaan Digital';
    }
    $waRaw = preg_replace('/\D/', '', (string)($_POST['whatsapp_number'] ?? ''));
    if (strlen($waRaw) < 8 || strlen($waRaw) > 15) {
        reply(['error' => 'Nomor WhatsApp harus berisi 8 sampai 15 digit angka (misal: 6285794766692).'], 422);
    }

    $allowGuest = filter_var($_POST['allow_guest_browse'] ?? true, FILTER_VALIDATE_BOOLEAN);
    $defaultDl = filter_var($_POST['default_downloadable'] ?? true, FILTER_VALIDATE_BOOLEAN);

    try {
        $savedCfg = updateJsonFileLocked($configFile, function(array $cur) use ($maxMb, $sysName, $waRaw, $allowGuest, $defaultDl) {
            $merged = array_merge(getDefaultConfig(), $cur);
            $merged['max_upload_size_mb'] = $maxMb;
            $merged['system_name'] = $sysName;
            $merged['whatsapp_number'] = $waRaw;
            $merged['allow_guest_browse'] = $allowGuest;
            $merged['default_downloadable'] = $defaultDl;
            $merged['updated_at'] = date('Y-m-d H:i:s');
            return [$merged, $merged];
        }, getDefaultConfig());
    } catch (Throwable $e) {
        reply(['error' => 'Gagal menyimpan konfigurasi: ' . $e->getMessage()], 500);
    }

    logAudit('CONFIG_UPDATE', "Konfigurasi diperbarui oleh Admin (max_upload={$maxMb}MB, guest={$allowGuest}, default_dl={$defaultDl}).");
    reply(['ok' => true, 'config' => $savedCfg, 'public_config' => getPublicConfig($savedCfg)]);
}

// Tambah / Edit Pengguna Staf — HANYA Admin
if ($action === 'user_save') {
    requireRole(['admin']);
    $usersFile = getUsersFile();

    $username = strtolower(trim((string)($_POST['username'] ?? '')));
    $name = cleanText((string)($_POST['name'] ?? ''), 120);
    $email = cleanText((string)($_POST['email'] ?? ''), 150);
    $role = normalizeStaffRole((string)($_POST['role'] ?? 'pustakawan'));
    $statusAktif = trim((string)($_POST['status_aktif'] ?? 'active'));
    $password = (string)($_POST['password'] ?? '');
    $isEdit = !empty($_POST['is_edit']) && $_POST['is_edit'] !== '0';

    if (!preg_match('/^[a-z0-9._-]{3,32}$/', $username)) {
        reply(['error' => 'Username staf harus 3–32 karakter (huruf kecil, angka, titik, atau garis bawah).'], 422);
    }
    if ($name === '') {
        reply(['error' => 'Nama lengkap staf wajib diisi.'], 422);
    }
    if ($role === 'guest') {
        reply(['error' => 'Peran staf hanya boleh Admin atau Pustakawan.'], 422);
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        reply(['error' => 'Format alamat email tidak valid.'], 422);
    }
    if ($password !== '') {
        $pwdErr = validateStrongPassword($password);
        if ($pwdErr !== null) {
            reply(['error' => $pwdErr], 422);
        }
    } elseif (!$isEdit) {
        reply(['error' => 'Kata sandi wajib diisi untuk akun baru (min 8 karakter huruf & angka).'], 422);
    }

    $currentActor = strtolower((string)$activeUser['username']);
    if ($isEdit && $username === $currentActor && $statusAktif === 'inactive') {
        reply(['error' => 'Tidak dapat menonaktifkan akun yang sedang Anda gunakan.'], 403);
    }
    if ($isEdit && $username === $currentActor && $role !== 'admin') {
        reply(['error' => 'Tidak dapat menurunkan peran Administrator Anda sendiri.'], 403);
    }

    try {
        $savedUser = updateJsonFileLocked($usersFile, function(array $users) use ($username, $name, $email, $role, $statusAktif, $password, $isEdit) {
            if (!$isEdit && isset($users[$username])) {
                throw new InvalidArgumentException('Username staf sudah digunakan.', 409);
            }
            if ($isEdit && !isset($users[$username])) {
                throw new InvalidArgumentException('Username staf tidak ditemukan.', 404);
            }
            $existing = $users[$username] ?? [];
            $oldVer = (int)($existing['session_version'] ?? 1);
            $newStatus = in_array($statusAktif, ['active', 'inactive'], true) ? $statusAktif : 'active';

            $shouldBumpVer = ($password !== '') ||
                ($isEdit && ($existing['role'] ?? '') !== $role) ||
                ($isEdit && ($existing['status_aktif'] ?? 'active') !== $newStatus);

            $userData = [
                'id'              => $existing['id'] ?? ('USR-' . strtoupper(bin2hex(random_bytes(3)))),
                'username'        => $username,
                'name'            => $name,
                'email'           => $email ?: ($username . '@lembarloka.internal'),
                'role'            => $role,
                'status_aktif'    => $newStatus,
                'session_version' => $shouldBumpVer ? ($oldVer + 1) : $oldVer,
                'password_hash'   => $password !== '' ? password_hash($password, PASSWORD_DEFAULT) : ($existing['password_hash'] ?? ''),
                'created_at'      => $existing['created_at'] ?? date('Y-m-d H:i:s'),
                'updated_at'      => date('Y-m-d H:i:s'),
            ];
            $users[$username] = $userData;
            return [$users, $userData];
        }, []);
    } catch (InvalidArgumentException $e) {
        reply(['error' => $e->getMessage()], $e->getCode() ?: 422);
    } catch (Throwable $e) {
        reply(['error' => 'Gagal menyimpan akun staf: ' . $e->getMessage()], 500);
    }

    // Jika mengedit akun sendiri (misal password diubah), sinkronkan session_version sesi aktif
    if ($username === $currentActor && isset($_SESSION['user'])) {
        $_SESSION['user']['session_version'] = $savedUser['session_version'];
        resetSessionSyncCache();
    }

    logAudit('USER_SAVE', "Akun staf '$username' ($role, {$savedUser['status_aktif']}) disimpan/diperbarui.");
    reply([
        'ok'   => true,
        'user' => [
            'id'           => $savedUser['id'],
            'username'     => $savedUser['username'],
            'name'         => $savedUser['name'],
            'email'        => $savedUser['email'],
            'role'         => $savedUser['role'],
            'status_aktif' => $savedUser['status_aktif'],
        ],
    ]);
}

// Hapus Pengguna Staf — HANYA Admin
if ($action === 'user_delete') {
    requireRole(['admin']);
    $usersFile = getUsersFile();
    $targetUsername = strtolower(trim((string)($_POST['username'] ?? '')));
    if ($targetUsername === 'admin' || $targetUsername === strtolower((string)$activeUser['username'])) {
        reply(['error' => 'Tidak dapat menghapus akun Administrator utama atau akun yang sedang aktif.'], 403);
    }

    try {
        updateJsonFileLocked($usersFile, function(array $users) use ($targetUsername) {
            if ($targetUsername === '' || !isset($users[$targetUsername])) {
                throw new InvalidArgumentException('Pengguna tidak ditemukan.', 404);
            }
            unset($users[$targetUsername]);
            return [$users, true];
        }, []);
    } catch (InvalidArgumentException $e) {
        reply(['error' => $e->getMessage()], $e->getCode() ?: 404);
    } catch (Throwable $e) {
        reply(['error' => 'Gagal menghapus akun staf: ' . $e->getMessage()], 500);
    }

    logAudit('USER_DELETE', "Akun staf '$targetUsername' dihapus oleh Admin.");
    reply(['ok' => true]);
}

// Toggle Status Pengguna Staf — HANYA Admin (langsung memutus sesi aktif melalui session_version)
if ($action === 'user_toggle_status') {
    requireRole(['admin']);
    $usersFile = getUsersFile();
    $targetUsername = strtolower(trim((string)($_POST['username'] ?? '')));
    if ($targetUsername === strtolower((string)$activeUser['username'])) {
        reply(['error' => 'Tidak dapat menonaktifkan akun sendiri.'], 403);
    }

    try {
        $newStatus = updateJsonFileLocked($usersFile, function(array $users) use ($targetUsername) {
            if ($targetUsername === '' || !isset($users[$targetUsername])) {
                throw new InvalidArgumentException('Pengguna tidak ditemukan.', 404);
            }
            $currentStatus = $users[$targetUsername]['status_aktif'] ?? 'active';
            $nextStatus = ($currentStatus === 'active') ? 'inactive' : 'active';
            $users[$targetUsername]['status_aktif'] = $nextStatus;
            $users[$targetUsername]['session_version'] = (int)($users[$targetUsername]['session_version'] ?? 1) + 1;
            $users[$targetUsername]['updated_at'] = date('Y-m-d H:i:s');
            return [$users, $nextStatus];
        }, []);
    } catch (InvalidArgumentException $e) {
        reply(['error' => $e->getMessage()], $e->getCode() ?: 404);
    } catch (Throwable $e) {
        reply(['error' => 'Gagal mengubah status akun: ' . $e->getMessage()], 500);
    }

    logAudit('USER_TOGGLE_STATUS', "Status akun staf '$targetUsername' diubah menjadi '$newStatus' (sesi aktif diputar ulang).");
    reply(['ok' => true, 'status_aktif' => $newStatus]);
}

// -------------------------------------------------------------
// PENGARSIPAN (SOFT DELETE) & PEMULIHAN TERKENDALI (FUN-06)
// -------------------------------------------------------------
if ($action === 'archive' && $id !== '') {
    requireRole(['pustakawan', 'admin']);
    $infoFile = "$dir/$id/info.json";
    if (!is_file($infoFile)) {
        reply(['error' => 'Buku tidak ditemukan.'], 404);
    }

    try {
        $title = updateJsonFileLocked($infoFile, function(array $meta) use ($activeUser) {
            $prevStatus = strtolower((string)($meta['status'] ?? ($meta['publication_status'] ?? 'published')));
            if ($prevStatus !== 'archived') {
                $meta['previous_status'] = $prevStatus;
            }
            $meta['status'] = 'archived';
            $meta['publication_status'] = 'Archived';
            $meta['updated'] = time();
            $hist = is_array($meta['revision_history'] ?? null) ? $meta['revision_history'] : [];
            array_unshift($hist, [
                'at'      => date('Y-m-d H:i:s'),
                'by'      => (string)$activeUser['username'],
                'status'  => 'archived',
                'summary' => 'Diarsipkan (soft delete)',
            ]);
            $meta['revision_history'] = array_slice($hist, 0, 20);
            return [$meta, (string)($meta['title'] ?? $id)];
        }, []);
    } catch (Throwable $e) {
        reply(['error' => 'Gagal mengarsipkan dokumen: ' . $e->getMessage()], 500);
    }

    logAudit('ARCHIVE_BOOK', "Mengarsipkan dokumen (soft delete): '$title' (ID: $id)");
    reply(['ok' => true, 'message' => 'Dokumen berhasil diarsipkan dan disembunyikan dari pembaca umum.']);
}

if ($action === 'restore' && $id !== '') {
    requireRole(['pustakawan', 'admin']);
    $infoFile = "$dir/$id/info.json";
    if (!is_file($infoFile)) {
        reply(['error' => 'Buku tidak ditemukan.'], 404);
    }

    try {
        $res = updateJsonFileLocked($infoFile, function(array $meta) use ($dir, $id, $activeUser) {
            $curStatus = strtolower((string)($meta['status'] ?? ($meta['publication_status'] ?? 'published')));
            if ($curStatus === 'draft') {
                throw new InvalidArgumentException('Dokumen masih berstatus Draft. Tinjau dan verifikasi hak publikasi melalui menu Edit sebelum menerbitkan.', 422);
            }

            $rightsEvidence = trim((string)($meta['rights_evidence'] ?? ''));
            $rightsVerified = (bool)($meta['rights_verified'] ?? false);
            $rightsHolder = trim((string)($meta['rights_holder'] ?? ''));
            $prevStatus = strtolower((string)($meta['previous_status'] ?? 'draft'));
            $pdfOk = verifyBookPdfIntegrity("$dir/$id", $meta) === 'ok';

            $canPublish = ($prevStatus === 'published') && $rightsVerified &&
                $rightsHolder !== '' && $rightsHolder !== '-' &&
                mb_strlen($rightsEvidence, 'UTF-8') >= 5 &&
                !isPlaceholderRightsEvidence($rightsEvidence) && $pdfOk;

            $targetStatus = $canPublish ? 'published' : 'draft';
            $meta['status'] = $targetStatus;
            $meta['publication_status'] = ucfirst($targetStatus);
            $meta['updated'] = time();
            $hist = is_array($meta['revision_history'] ?? null) ? $meta['revision_history'] : [];
            array_unshift($hist, [
                'at'      => date('Y-m-d H:i:s'),
                'by'      => (string)$activeUser['username'],
                'status'  => $targetStatus,
                'summary' => $canPublish ? 'Dipulihkan ke katalog publik (hak terverifikasi)' : 'Dipulihkan ke Draft untuk verifikasi hak publikasi/integritas',
            ]);
            $meta['revision_history'] = array_slice($hist, 0, 20);
            return [$meta, ['title' => (string)($meta['title'] ?? $id), 'status' => $targetStatus]];
        }, []);
    } catch (InvalidArgumentException $e) {
        reply(['error' => $e->getMessage()], $e->getCode() ?: 422);
    } catch (Throwable $e) {
        reply(['error' => 'Gagal memulihkan dokumen: ' . $e->getMessage()], 500);
    }

    $msg = ($res['status'] === 'published')
        ? 'Dokumen berhasil dipulihkan kembali ke katalog publik.'
        : 'Dokumen dipulihkan ke status Draft karena bukti izin publikasi atau integritas belum terverifikasi.';
    logAudit('RESTORE_BOOK', "Memulihkan dokumen '{$res['title']}' (ID: $id) ke status '{$res['status']}'.");
    reply(['ok' => true, 'status' => $res['status'], 'message' => $msg]);
}

// -------------------------------------------------------------
// HAPUS PERMANEN (HARD DELETE) — HANYA ADMIN!
// -------------------------------------------------------------
function clearBook(string $path): void {
    foreach (['info.json', 'info.json.lock', 'cover.jpg', 'book.pdf'] as $name) {
        if (is_file("$path/$name")) {
            @unlink("$path/$name");
        }
    }
    @rmdir($path);
}

if ($action === 'delete' && $id !== '') {
    requireRole(['admin']);
    $infoFile = "$dir/$id/info.json";
    $bookTitle = $id;
    if (is_file($infoFile)) {
        $meta = readJsonFile($infoFile, []);
        if (!empty($meta['title'])) {
            $bookTitle = (string)$meta['title'];
        }
    }
    $removed = "$dir/.hapus-" . bin2hex(random_bytes(10));
    if (!@rename("$dir/$id", $removed)) {
        reply(['error' => 'Buku sudah terhapus atau folder terkunci.'], 409);
    }
    clearBook($removed);
    logAudit('DELETE_BOOK_HARD', "Penghapusan permanen dokumen oleh Admin: '$bookTitle' (ID: $id)");
    reply(['ok' => true]);
}

// -------------------------------------------------------------
// EDIT METADATA & ALUR VERIFIKASI PUBLIKASI (DATA-01, FUN-06, FUN-07, GOV-03)
// -------------------------------------------------------------
if ($action === 'edit' && $id !== '') {
    requireRole(['pustakawan', 'admin']);
    $infoFile = "$dir/$id/info.json";
    if (!is_file($infoFile)) {
        reply(['error' => 'Buku tidak ditemukan.'], 404);
    }

    $stat = strtolower(trim((string)($_POST['status'] ?? ($_POST['publication_status'] ?? 'draft'))));
    if (!in_array($stat, ['published', 'archived', 'draft'], true)) {
        reply(['error' => 'Status publikasi tidak valid.'], 422);
    }
    $isPublishing = ($stat === 'published');

    [$cleanMeta, $fieldErrors] = validateBookMetadata($_POST, $isPublishing);
    if (!empty($fieldErrors)) {
        reply([
            'error'        => reset($fieldErrors),
            'field_errors' => $fieldErrors,
        ], 422);
    }

    $expectedUpdated = isset($_POST['expected_updated']) && $_POST['expected_updated'] !== '' ? (int)$_POST['expected_updated'] : null;
    $hasDlParam = isset($_POST['is_downloadable']);
    $dlFlag = $hasDlParam ? filter_var($_POST['is_downloadable'], FILTER_VALIDATE_BOOLEAN) : null;

    try {
        $updatedBook = updateJsonFileLocked($infoFile, function(array $meta) use ($dir, $id, $cleanMeta, $stat, $isPublishing, $expectedUpdated, $hasDlParam, $dlFlag, $activeUser) {
            if ($expectedUpdated !== null && $expectedUpdated !== (int)($meta['updated'] ?? 0)) {
                throw new InvalidArgumentException('Metadata dokumen telah diubah oleh petugas lain. Muat ulang katalog sebelum menyimpan.', 409);
            }

            if ($isPublishing) {
                $integrity = verifyBookPdfIntegrity("$dir/$id", $meta);
                if ($integrity === 'corrupt' || $integrity === 'missing_pdf') {
                    throw new InvalidArgumentException('Berkas PDF tidak dapat diterbitkan karena gagal verifikasi integritas SHA-256 atau hilang.', 422);
                }
            }

            foreach ($cleanMeta as $k => $v) {
                $meta[$k] = $v;
            }
            $meta['status'] = $stat;
            $meta['publication_status'] = ucfirst($stat);
            if ($hasDlParam) {
                $meta['is_downloadable'] = $dlFlag;
            }
            if ($cleanMeta['rights_verified']) {
                $meta['verified_by'] = (string)$activeUser['username'];
                $meta['verified_at'] = date('Y-m-d H:i:s');
            } else {
                $meta['verified_by'] = null;
                $meta['verified_at'] = null;
            }
            if ($isPublishing) {
                $meta['published_by'] = (string)$activeUser['username'];
                $meta['published_at'] = $meta['published_at'] ?? date('Y-m-d H:i:s');
            }
            $meta['updated'] = time();

            $hist = is_array($meta['revision_history'] ?? null) ? $meta['revision_history'] : [];
            array_unshift($hist, [
                'at'      => date('Y-m-d H:i:s'),
                'by'      => (string)$activeUser['username'],
                'status'  => $stat,
                'summary' => 'Pembaruan metadata & status publikasi',
            ]);
            $meta['revision_history'] = array_slice($hist, 0, 20);
            return [$meta, $meta];
        }, []);
    } catch (InvalidArgumentException $e) {
        reply(['error' => $e->getMessage()], $e->getCode() ?: 422);
    } catch (Throwable $e) {
        reply(['error' => 'Gagal menyimpan metadata: ' . $e->getMessage()], 500);
    }

    logAudit('UPDATE_METADATA', "Memperbarui metadata '{$updatedBook['title']}' (ID: $id, Status: $stat)");
    reply(['ok' => true, 'book' => $updatedBook]);
}

// Pembaruan Sampul Buku — Pustakawan & Admin (SEC-07)
if ($action === 'update_cover' && $id !== '') {
    requireRole(['pustakawan', 'admin']);
    $infoFile = "$dir/$id/info.json";
    if (!is_dir("$dir/$id") || !is_file($infoFile)) {
        reply(['error' => 'Buku tidak ditemukan.'], 404);
    }
    $cover = $_FILES['cover'] ?? [];
    if (($cover['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        reply(['error' => 'Unggah sampul gagal.'], 413);
    }
    $target = "$dir/$id/cover.jpg";
    $coverErr = sanitizeAndSaveCover((string)$cover['tmp_name'], (int)($cover['size'] ?? 0), $target, true);
    if ($coverErr !== null) {
        reply(['error' => $coverErr], 422);
    }

    try {
        updateJsonFileLocked($infoFile, function(array $info) use ($activeUser) {
            $info['updated'] = time();
            $hist = is_array($info['revision_history'] ?? null) ? $info['revision_history'] : [];
            array_unshift($hist, [
                'at'      => date('Y-m-d H:i:s'),
                'by'      => (string)$activeUser['username'],
                'status'  => (string)($info['status'] ?? 'draft'),
                'summary' => 'Memperbarui gambar sampul',
            ]);
            $info['revision_history'] = array_slice($hist, 0, 20);
            return [$info, true];
        }, []);
    } catch (Throwable) {
        // Metadata timestamp tetap terupdate pada kasus umum
    }

    logAudit('UPDATE_COVER', "Mengganti sampul dokumen ID: $id");
    reply(['ok' => true]);
}

// -------------------------------------------------------------
// UNGGAH & TAMBAH KOLEKSI BARU (DEFAULT DRAFT, VALIDASI LENGKAP — SEC-07, OPS-01, FUN-02, FUN-06, FUN-07)
// -------------------------------------------------------------
if ($action !== 'add') {
    reply(['error' => 'Aksi tidak dikenal.'], 400);
}
requireRole(['pustakawan', 'admin']);

$cfg = getSystemConfig();
$limits = getEffectiveUploadLimits($cfg);
$maxMb = $limits['effective_max_upload_mb'];
$maxBytes = $maxMb * 1024 * 1024;

if (!$_POST && !$_FILES && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    reply(['error' => "Unggahan melampaui batas kapasitas server saat ini ({$limits['php_post_max_mb']} MB)."], 413);
}

$initStatus = strtolower(trim((string)($_POST['status'] ?? 'draft')));
if (!in_array($initStatus, ['published', 'draft', 'archived'], true)) {
    $initStatus = 'draft';
}
$isPublishing = ($initStatus === 'published');

[$cleanMeta, $fieldErrors] = validateBookMetadata($_POST, $isPublishing);
if (!empty($fieldErrors)) {
    reply([
        'error'        => reset($fieldErrors),
        'field_errors' => $fieldErrors,
    ], 422);
}

$pdf = $_FILES['pdf'] ?? [];
$cover = $_FILES['cover'] ?? [];
if (($pdf['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    $errCode = (int)($pdf['error'] ?? UPLOAD_ERR_NO_FILE);
    if (in_array($errCode, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
        reply(['error' => "Ukuran file PDF melampaui batas maksimal server ({$maxMb} MB)."], 413);
    }
    reply(['error' => 'Unggah berkas PDF gagal atau berkas belum dipilih.'], 422);
}
if (($cover['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    reply(['error' => 'Gambar sampul halaman pertama wajib disertakan dan valid.'], 422);
}

$pdfErr = validateUploadedPdf(
    (string)$pdf['tmp_name'],
    (string)($pdf['name'] ?? 'document.pdf'),
    (int)($pdf['size'] ?? 0),
    $maxBytes
);
if ($pdfErr !== null) {
    $httpCode = str_contains($pdfErr, 'melampaui batas') ? 413 : 422;
    reply(['error' => $pdfErr], $httpCode);
}

$checksumSha256 = strtolower((string)hash_file('sha256', (string)$pdf['tmp_name']));

// Deteksi duplikasi koleksi berdasarkan SHA-256, judul, atau ISBN (DATA-04, UAT-18)
$allowDuplicate = filter_var($_POST['allow_duplicate'] ?? false, FILTER_VALIDATE_BOOLEAN);
if (!$allowDuplicate) {
    $duplicates = [];
    $normTitle = mb_strtolower($cleanMeta['title'], 'UTF-8');
    $normIsbn = $cleanMeta['isbn'] !== '-' ? strtoupper(str_replace(['-', ' '], '', $cleanMeta['isbn'])) : '';

    foreach (glob("$dir/*/info.json") ?: [] as $existingFile) {
        $ex = readJsonFile($existingFile, []);
        if (!$ex || empty($ex['id'])) continue;
        $reasons = [];
        if (strtolower((string)($ex['checksum_sha256'] ?? '')) === $checksumSha256) {
            $reasons[] = 'Berkas PDF identik (SHA-256 sama)';
        }
        if (mb_strtolower((string)($ex['title'] ?? ''), 'UTF-8') === $normTitle) {
            $reasons[] = 'Judul koleksi sama';
        }
        if ($normIsbn !== '' && !empty($ex['isbn']) && $ex['isbn'] !== '-') {
            $exIsbn = strtoupper(str_replace(['-', ' '], '', (string)$ex['isbn']));
            if ($exIsbn === $normIsbn) {
                $reasons[] = 'Nomor ISBN sama';
            }
        }
        if (!empty($reasons)) {
            $duplicates[] = [
                'id'      => (string)$ex['id'],
                'title'   => (string)($ex['title'] ?? ''),
                'reasons' => $reasons,
            ];
        }
    }
    if (!empty($duplicates)) {
        $first = $duplicates[0];
        reply([
            'error'      => 'Terdeteksi kemungkinan duplikasi dengan koleksi "' . $first['title'] . '" (' . implode(', ', $first['reasons']) . ').',
            'duplicate'  => true,
            'duplicates' => $duplicates,
        ], 409);
    }
}

$id = bin2hex(random_bytes(16));
$tmp = "$dir/.baru-$id";
if (!@mkdir($tmp, 0750)) {
    reply(['error' => 'Folder staging dokumen gagal dibuat di server.'], 500);
}

$coverErr = sanitizeAndSaveCover((string)$cover['tmp_name'], (int)($cover['size'] ?? 0), "$tmp/cover.jpg", true);
if ($coverErr !== null) {
    clearBook($tmp);
    reply(['error' => $coverErr], 422);
}

$collectionId = 'LL-' . strtoupper(substr($id, 0, 8));
$defaultDl = (bool)($cfg['default_downloadable'] ?? true);
$isDownloadable = isset($_POST['is_downloadable'])
    ? filter_var($_POST['is_downloadable'], FILTER_VALIDATE_BOOLEAN)
    : $defaultDl;

$book = array_merge($cleanMeta, [
    'id'                 => $id,
    'collection_id'      => $collectionId,
    'resource_type'      => 'Book / E-book',
    'format'             => 'PDF',
    'file_size'          => (int)$pdf['size'],
    'checksum_sha256'    => $checksumSha256,
    'integrity_status'   => 'ok',
    'status'             => $initStatus,
    'publication_status' => ucfirst($initStatus),
    'is_downloadable'    => $isDownloadable,
    'verified_by'        => $cleanMeta['rights_verified'] ? (string)$activeUser['username'] : null,
    'verified_at'        => $cleanMeta['rights_verified'] ? date('Y-m-d H:i:s') : null,
    'published_by'       => $isPublishing ? (string)$activeUser['username'] : null,
    'published_at'       => $isPublishing ? date('Y-m-d H:i:s') : null,
    'uploaded_by'        => (string)$activeUser['username'],
    'added'              => time(),
    'created_at'         => date('Y-m-d H:i:s'),
    'updated'            => time(),
    'pdf'                => "api.php?a=pdf&id=$id",
    'cover'              => "api.php?a=cover&id=$id",
    'revision_history'   => [
        [
            'at'      => date('Y-m-d H:i:s'),
            'by'      => (string)$activeUser['username'],
            'status'  => $initStatus,
            'summary' => 'Unggah koleksi baru',
        ],
    ],
]);

$movedPdf = @move_uploaded_file((string)$pdf['tmp_name'], "$tmp/book.pdf");
if (!$movedPdf && in_array(PHP_SAPI, ['cli', 'cli-server'], true) && is_uploaded_file((string)$pdf['tmp_name']) === false) {
    $movedPdf = false;
}
if (!$movedPdf || !writeJsonAtomic("$tmp/info.json", $book) || !@rename($tmp, "$dir/$id")) {
    clearBook($tmp);
    reply(['error' => 'Dokumen gagal disimpan ke repositori. Periksa izin tulis folder koleksi.'], 500);
}

logAudit('ADD_BOOK', "Menambahkan dokumen baru: '{$cleanMeta['title']}' ($collectionId) [Status: $initStatus]");
reply($book, 201);
