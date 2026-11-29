<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Akses ditolak. Skrip ini hanya boleh dijalankan melalui CLI.\n");
}

$dataDir = getenv('LEMBARLOKA_DATA_DIR') ?: (dirname(__DIR__) . '/koleksi');
if (!is_dir($dataDir) && !@mkdir($dataDir, 0755, true)) {
    fwrite(STDERR, "Gagal membuat direktori data: $dataDir\n");
    exit(1);
}
$htFile = rtrim($dataDir, '/\\') . '/.htaccess';
if (!is_file($htFile)) {
    @file_put_contents($htFile, "Require all denied\n");
}

$opts = getopt('', ['username:', 'role::', 'name::', 'email::', 'password::', 'help']);
if (isset($opts['help']) || empty($opts['username'])) {
    echo "Penggunaan: php scripts/init_staff.php --username=<user> [--role=admin|pustakawan] [--name=\"Nama Lengkap\"] [--email=...] [--password=...]\n";
    echo "Jika --password tidak diisi, skrip akan membaca dari input tersembunyi/stdin atau variabel lingkungan LEMBARLOKA_STAFF_PASS.\n";
    exit(isset($opts['help']) ? 0 : 1);
}

$username = strtolower(trim((string)$opts['username']));
if (!preg_match('/^[a-z0-9._-]{3,32}$/', $username)) {
    fwrite(STDERR, "Error: Username harus 3-32 karakter huruf kecil, angka, titik, atau garis bawah.\n");
    exit(1);
}

$role = strtolower(trim((string)($opts['role'] ?? 'admin')));
if (!in_array($role, ['admin', 'pustakawan'], true)) {
    fwrite(STDERR, "Error: Role harus 'admin' atau 'pustakawan'.\n");
    exit(1);
}

$name = trim((string)($opts['name'] ?? ($role === 'admin' ? 'Administrator Sistem' : 'Pustakawan Kurator')));
$email = trim((string)($opts['email'] ?? ($username . '@lembarloka.internal')));
$password = (string)($opts['password'] ?? (getenv('LEMBARLOKA_STAFF_PASS') ?: ''));

if ($password === '') {
    echo "Masukkan kata sandi baru untuk '$username' (min 8 karakter, huruf & angka): ";
    $line = fgets(STDIN);
    $password = $line !== false ? rtrim($line, "\r\n") : '';
}

if (strlen($password) < 8 || strlen($password) > 128 || !preg_match('/[a-zA-Z]/', $password) || !preg_match('/\d/', $password)) {
    fwrite(STDERR, "Error: Kata sandi wajib 8-128 karakter dan mengandung minimal 1 huruf serta 1 angka.\n");
    exit(1);
}

$usersFile = rtrim($dataDir, '/\\') . '/.users.json';
$lockFp = fopen($usersFile . '.lock', 'c+b');
if (!$lockFp || !flock($lockFp, LOCK_EX)) {
    fwrite(STDERR, "Error: Gagal mengunci berkas .users.json.\n");
    exit(1);
}

try {
    $users = [];
    if (is_file($usersFile)) {
        $raw = @file_get_contents($usersFile);
        $decoded = json_decode((string)$raw, true);
        if (is_array($decoded)) {
            $users = $decoded;
        }
    }

    $existing = $users[$username] ?? [];
    $ver = (int)($existing['session_version'] ?? 0) + 1;
    $now = date('Y-m-d H:i:s');

    $users[$username] = [
        'id'              => $existing['id'] ?? ('USR-' . strtoupper(bin2hex(random_bytes(3)))),
        'username'        => $username,
        'name'            => $name,
        'email'           => $email,
        'role'            => $role,
        'status_aktif'    => 'active',
        'session_version' => $ver,
        'password_hash'   => password_hash($password, PASSWORD_DEFAULT),
        'created_at'      => $existing['created_at'] ?? $now,
        'updated_at'      => $now,
    ];

    $encoded = json_encode($users, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    $tmp = $usersFile . '.tmp.' . bin2hex(random_bytes(6));
    file_put_contents($tmp, $encoded);
    if (!rename($tmp, $usersFile)) {
        @unlink($tmp);
        throw new RuntimeException('Gagal menyimpan .users.json secara atomik.');
    }

    echo "Berhasil: akun '$username' ($role) diperbarui dengan session_version=$ver.\n";
} finally {
    flock($lockFp, LOCK_UN);
    fclose($lockFp);
}
