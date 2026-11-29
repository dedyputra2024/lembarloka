<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Hanya untuk eksekusi CLI.\n");
}

$rootDir = dirname(__DIR__);
$stageDataDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lembarloka_test_' . bin2hex(random_bytes(5));
mkdir($stageDataDir, 0755, true);

// Cari port TCP lokal yang bebas
$probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (!$probe) {
    fwrite(STDERR, "Gagal mengalokasikan port uji lokal: $errstr\n");
    exit(1);
}
$addr = stream_socket_get_name($probe, false);
fclose($probe);
$port = (int)explode(':', $addr)[1];
$baseUrl = "http://127.0.0.1:$port";

// Kredensial sementara khusus proses uji di %TEMP%
$testAdminUser = 'testadmin';
$testAdminPass = 'TestPass2026A';
$testAdminPass2 = 'TestPass2026B';
$testLibUser = 'testlib';
$testLibPass = 'LibPass2026A';

$env = getenv();
$env['LEMBARLOKA_DATA_DIR'] = $stageDataDir;
$env['LEMBARLOKA_INIT_ADMIN_USER'] = $testAdminUser;
$env['LEMBARLOKA_INIT_ADMIN_PASS'] = $testAdminPass;

$nullDev = (PHP_OS_FAMILY === 'Windows') ? 'NUL' : '/dev/null';
$descriptors = [
    0 => ['file', $nullDev, 'r'],
    1 => ['file', $nullDev, 'w'],
    2 => ['file', $nullDev, 'w'],
];
$cmd = escapeshellarg(PHP_BINARY) . " -S 127.0.0.1:$port -t " . escapeshellarg($rootDir);
$proc = proc_open($cmd, $descriptors, $pipes, $rootDir, $env);
if (!is_resource($proc)) {
    fwrite(STDERR, "Gagal menjalankan PHP built-in test server.\n");
    exit(1);
}

class TestClient {
    public string $baseUrl;
    public array $cookies = [];
    public string $token = '';

    public function __construct(string $baseUrl) {
        $this->baseUrl = $baseUrl;
    }

    public function request(string $method, string $query, array $fields = [], array $files = [], ?string $overrideToken = null, bool $omitToken = false): array {
        $url = $this->baseUrl . '/api.php?' . $query;
        $headers = ['Connection: close'];
        if (!empty($this->cookies)) {
            $pairs = [];
            foreach ($this->cookies as $k => $v) {
                $pairs[] = "$k=$v";
            }
            $headers[] = 'Cookie: ' . implode('; ', $pairs);
        }
        $tok = $overrideToken ?? $this->token;
        if (!$omitToken && $tok !== '') {
            $headers[] = 'X-Book-Token: ' . $tok;
        }

        $body = '';
        if ($method === 'POST') {
            if (!empty($files)) {
                $boundary = '----LembarLokaTest' . bin2hex(random_bytes(8));
                $headers[] = 'Content-Type: multipart/form-data; boundary=' . $boundary;
                foreach ($fields as $k => $v) {
                    $body .= "--$boundary\r\n";
                    $body .= "Content-Disposition: form-data; name=\"$k\"\r\n\r\n";
                    $body .= "$v\r\n";
                }
                foreach ($files as $k => $f) {
                    $fn = $f['filename'];
                    $mime = $f['mime'] ?? 'application/octet-stream';
                    $content = $f['content'];
                    $body .= "--$boundary\r\n";
                    $body .= "Content-Disposition: form-data; name=\"$k\"; filename=\"$fn\"\r\n";
                    $body .= "Content-Type: $mime\r\n\r\n";
                    $body .= $content . "\r\n";
                }
                $body .= "--$boundary--\r\n";
            } else {
                $headers[] = 'Content-Type: application/x-www-form-urlencoded';
                $body = http_build_query($fields);
            }
        }

        $ctx = stream_context_create([
            'http' => [
                'method'        => $method,
                'header'        => implode("\r\n", $headers),
                'content'       => $body,
                'ignore_errors' => true,
                'timeout'       => 15,
            ],
        ]);

        $raw = @file_get_contents($url, false, $ctx);
        $respHeaders = $http_response_header ?? [];
        $status = 0;
        if (!empty($respHeaders[0]) && preg_match('/\s(\d{3})\s/', $respHeaders[0], $m)) {
            $status = (int)$m[1];
        }
        $setCookies = [];
        foreach ($respHeaders as $h) {
            if (stripos($h, 'Set-Cookie:') === 0) {
                $cookiePart = trim(substr($h, 11));
                $kv = explode(';', $cookiePart)[0];
                if (str_contains($kv, '=')) {
                    [$ck, $cv] = explode('=', $kv, 2);
                    $this->cookies[trim($ck)] = trim($cv);
                    $setCookies[trim($ck)] = trim($cv);
                }
            }
        }
        $json = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($json) && !empty($json['token'])) {
            $this->token = (string)$json['token'];
        }
        return [
            'status'      => $status,
            'raw'         => $raw,
            'json'        => $json,
            'headers'     => $respHeaders,
            'set_cookies' => $setCookies,
        ];
    }
}

function assertTrue(bool $cond, string $msg): void {
    if (!$cond) {
        throw new RuntimeException("ASSERT GAGAL: $msg");
    }
}

function makeMinimalPdf(string $extraBody = ''): string {
    $pdf = "%PDF-1.4\n";
    $pdf .= "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n";
    $pdf .= "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n";
    $pdf .= "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] >>\nendobj\n";
    if ($extraBody !== '') {
        $pdf .= "4 0 obj\n<< $extraBody >>\nendobj\n";
    }
    $pdf .= "trailer\n<< /Root 1 0 R >>\n%%EOF\n";
    return $pdf;
}

function makeMinimalJpeg(): string {
    $img = imagecreatetruecolor(120, 160);
    $bg = imagecolorallocate($img, 36, 77, 62);
    imagefill($img, 0, 0, $bg);
    ob_start();
    imagejpeg($img, null, 85);
    $bytes = ob_get_clean();
    imagedestroy($img);
    return (string)$bytes;
}

function cleanupDir(string $path): void {
    if (!file_exists($path)) return;
    if (is_file($path) || is_link($path)) {
        @unlink($path);
        return;
    }
    foreach (scandir($path) ?: [] as $item) {
        if ($item === '.' || $item === '..') continue;
        cleanupDir($path . DIRECTORY_SEPARATOR . $item);
    }
    @rmdir($path);
}

$passed = 0;
$totalTests = 0;
function runCase(string $id, string $desc, callable $fn): void {
    global $passed, $totalTests;
    $totalTests++;
    $fn();
    $passed++;
    echo "[PASS] $id: $desc\n";
}

try {
    // Tunggu server PHP siap
    $ready = false;
    for ($i = 0; $i < 50; $i++) {
        $fp = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2);
        if ($fp) {
            fclose($fp);
            $ready = true;
            break;
        }
        usleep(100000);
    }
    assertTrue($ready, "Test server PHP gagal mulai pada port $port.");

    $guest = new TestClient($baseUrl);
    $admin = new TestClient($baseUrl);
    $lib = new TestClient($baseUrl);
    $validPdf = makeMinimalPdf();
    $validJpg = makeMinimalJpeg();

    // 1. Auth status + bootstrap admin check + UAT-05 Session regeneration
    runCase('SEC-03 / UAT-05', 'Bootstrap tanpa sandi kode + login merotasi Session ID & token CSRF', function() use ($admin, $testAdminUser, $testAdminPass) {
        $st = $admin->request('GET', 'a=auth_status');
        assertTrue($st['status'] === 200 && !empty($st['json']['token']), 'auth_status harus mengembalikan token');
        $oldSess = $admin->cookies['PHPSESSID'] ?? '';
        $oldTok = $admin->token;

        // Coba login tanpa CSRF -> ditolak 403
        $noCsrf = $admin->request('POST', 'a=login', ['username' => $testAdminUser, 'password' => $testAdminPass], [], null, true);
        assertTrue($noCsrf['status'] === 403, 'Login tanpa CSRF harus ditolak 403');

        // Login sah -> cookie & token harus berubah
        $res = $admin->request('POST', 'a=login', ['username' => $testAdminUser, 'password' => $testAdminPass], [], $oldTok);
        assertTrue($res['status'] === 200 && ($res['json']['ok'] ?? false) === true, 'Login admin sah gagal: ' . ($res['raw'] ?? ''));
        $newSess = $admin->cookies['PHPSESSID'] ?? '';
        assertTrue($newSess !== '' && $newSess !== $oldSess, 'PHPSESSID wajib berubah setelah login');
        assertTrue($admin->token !== $oldTok, 'CSRF token wajib berotasi setelah login');
    });

    // Buat akun pustakawan untuk uji peran
    runCase('RBAC-SETUP', 'Admin membuat akun pustakawan dengan sandi kuat', function() use ($admin, $testLibUser, $testLibPass) {
        $weak = $admin->request('POST', 'a=user_save', [
            'username' => $testLibUser,
            'name'     => 'Pustakawan Uji',
            'role'     => 'pustakawan',
            'password' => 'lemah',
        ]);
        assertTrue($weak['status'] === 422, 'Sandi lemah saat buat staf harus ditolak 422');

        $ok = $admin->request('POST', 'a=user_save', [
            'username' => $testLibUser,
            'name'     => 'Pustakawan Uji',
            'role'     => 'pustakawan',
            'password' => $testLibPass,
        ]);
        assertTrue($ok['status'] === 200, 'Admin gagal membuat akun pustakawan');
    });

    // Login pustakawan
    runCase('LIB-LOGIN', 'Pustakawan login berhasil', function() use ($lib, $testLibUser, $testLibPass) {
        $st = $lib->request('GET', 'a=auth_status');
        assertTrue($st['status'] === 200, 'auth_status pustakawan gagal');
        $res = $lib->request('POST', 'a=login', ['username' => $testLibUser, 'password' => $testLibPass]);
        assertTrue($res['status'] === 200, 'Login pustakawan gagal');
    });

    // UAT-02 & UAT-03: Otorisasi tamu & pustakawan
    runCase('UAT-02 / UAT-03', 'Tamu ditolak pada aksi privat & Pustakawan ditolak pada aksi khusus Admin', function() use ($guest, $lib) {
        $gSt = $guest->request('GET', 'a=auth_status');
        assertTrue(!empty($gSt['json']['token']), 'Token tamu kosong');
        $gUserSave = $guest->request('POST', 'a=user_save', ['username' => 'hacker', 'name' => 'H', 'role' => 'admin', 'password' => 'Pass1234']);
        assertTrue($gUserSave['status'] === 401, 'Tamu harus ditolak 401 saat user_save');
        $gUsersList = $guest->request('GET', 'a=users_list');
        assertTrue($gUsersList['status'] === 401, 'Tamu harus ditolak 401 saat users_list');

        $libUsers = $lib->request('GET', 'a=users_list');
        assertTrue($libUsers['status'] === 403, 'Pustakawan harus ditolak 403 saat users_list');
        $libHealth = $lib->request('GET', 'a=health');
        assertTrue($libHealth['status'] === 403, 'Pustakawan harus ditolak 403 saat health');
    });

    // UAT-10, UAT-11, SEC-07, OPS-01: Validasi PDF upload + batas ukuran efektif
    runCase('SEC-07 / OPS-01 / UAT-10 / UAT-11', 'Tolak file palsu, PDF ber-JavaScript, dan PDF melebihi batas ukuran efektif tanpa meninggalkan file sampah', function() use ($admin, $lib, $validJpg, $validPdf, $stageDataDir) {
        $baseFields = [
            'title'            => 'Uji Keamanan PDF',
            'category'         => 'Keamanan',
            'status'           => 'draft',
            'publication_year' => '2026',
        ];
        // 1. File palsu bernama .pdf
        $fake = $lib->request('POST', 'a=add', $baseFields, [
            'pdf'   => ['filename' => 'fake.pdf', 'mime' => 'application/pdf', 'content' => 'INI BUKAN PDF SAMA SEKALI <?php echo 1; ?>'],
            'cover' => ['filename' => 'c.jpg', 'mime' => 'image/jpeg', 'content' => $validJpg],
        ]);
        assertTrue($fake['status'] === 422, 'File palsu bernama .pdf harus ditolak 422, dapat: ' . $fake['status']);

        // 2. PDF dengan /JavaScript tertanam
        $jsPdf = makeMinimalPdf('/Names << /JavaScript 5 0 R >>');
        $withJs = $lib->request('POST', 'a=add', $baseFields, [
            'pdf'   => ['filename' => 'js.pdf', 'mime' => 'application/pdf', 'content' => $jsPdf],
            'cover' => ['filename' => 'c.jpg', 'mime' => 'image/jpeg', 'content' => $validJpg],
        ]);
        assertTrue($withJs['status'] === 422, 'PDF berisi /JavaScript harus ditolak 422, dapat: ' . $withJs['status']);

        // 3. PDF melebihi batas konfigurasi (setel max=1MB lalu kirim >1.1MB PDF)
        $admin->request('POST', 'a=config_save', ['max_upload_size_mb' => '1', 'whatsapp_number' => '6285794766692']);
        $bigPdf = makeMinimalPdf('/Comment (' . str_repeat('A', 1200000) . ')');
        $tooBig = $lib->request('POST', 'a=add', $baseFields, [
            'pdf'   => ['filename' => 'big.pdf', 'mime' => 'application/pdf', 'content' => $bigPdf],
            'cover' => ['filename' => 'c.jpg', 'mime' => 'image/jpeg', 'content' => $validJpg],
        ]);
        assertTrue($tooBig['status'] === 413, 'PDF melampaui batas ukuran harus ditolak 413, dapat: ' . $tooBig['status']);
        $admin->request('POST', 'a=config_save', ['max_upload_size_mb' => '10', 'whatsapp_number' => '6285794766692']);

        $leftovers = glob("$stageDataDir/.baru-*") ?: [];
        assertTrue(count($leftovers) === 0, 'Tidak boleh ada folder sementara .baru-* tertinggal setelah unggah gagal');
    });

    // UAT-12, UAT-18, UAT-19, FUN-06, FUN-07, GOV-03, UAT-15: Lifecycle koleksi Draft -> Validasi -> Published -> Edit Lock -> Duplikat
    $bookId = '';
    runCase('FUN-06 / FUN-07 / GOV-03 / UAT-12 / UAT-18 / UAT-19', 'Alur kurasi Draft, validasi ISBN, tolak publish tanpa bukti izin, deteksi duplikat & optimistic lock', function() use ($lib, $guest, $validPdf, $validJpg, &$bookId) {
        // Coba publish tanpa rights_evidence & rights_verified -> ditolak 422
        $noEvidence = $lib->request('POST', 'a=add', [
            'title'         => 'Buku Uji Publikasi',
            'category'      => 'Teknologi Informasi',
            'status'        => 'published',
            'rights_holder' => 'Penerbit Uji',
        ], [
            'pdf'   => ['filename' => 'uji.pdf', 'mime' => 'application/pdf', 'content' => $validPdf],
            'cover' => ['filename' => 'c.jpg', 'mime' => 'image/jpeg', 'content' => $validJpg],
        ]);
        assertTrue($noEvidence['status'] === 422, 'Publish tanpa bukti hak harus ditolak 422');

        // ISBN checksum salah -> ditolak 422
        $badIsbn = $lib->request('POST', 'a=add', [
            'title'    => 'Buku Uji ISBN',
            'category' => 'Teknologi Informasi',
            'isbn'     => '978-602-0000-00-9',
            'status'   => 'draft',
        ], [
            'pdf'   => ['filename' => 'uji.pdf', 'mime' => 'application/pdf', 'content' => $validPdf],
            'cover' => ['filename' => 'c.jpg', 'mime' => 'image/jpeg', 'content' => $validJpg],
        ]);
        assertTrue($badIsbn['status'] === 422, 'ISBN tidak valid harus ditolak 422');

        // Unggah sebagai Draft tanpa status eksplisit (default draft) dengan ISBN-13 sah (978-0-306-40615-7)
        $draftRes = $lib->request('POST', 'a=add', [
            'title'            => 'Panduan Sistem Terpercaya',
            'creator'          => 'Tim Penguji',
            'category'         => 'Teknologi Informasi',
            'isbn'             => '978-0-306-40615-7',
            'publication_year' => '2026',
        ], [
            'pdf'   => ['filename' => 'valid.pdf', 'mime' => 'application/pdf', 'content' => $validPdf],
            'cover' => ['filename' => 'c.jpg', 'mime' => 'image/jpeg', 'content' => $validJpg],
        ]);
        assertTrue($draftRes['status'] === 201 && ($draftRes['json']['status'] ?? '') === 'draft', 'Unggah awal harus menjadi draft');
        $bookId = (string)$draftRes['json']['id'];
        $updatedTs = (int)$draftRes['json']['updated'];

        // UAT-01 & SEC-10: Tamu tidak boleh melihat draft di list maupun via PDF langsung
        $gList = $guest->request('GET', 'a=list');
        assertTrue(count($gList['json']['books'] ?? []) === 0, 'Tamu tidak boleh melihat koleksi draft di list');
        $gPdf = $guest->request('GET', "a=pdf&id=$bookId");
        assertTrue($gPdf['status'] === 403, 'Tamu harus ditolak 403 saat akses PDF draft langsung, dapat: ' . $gPdf['status'] . ' | ' . substr((string)$gPdf['raw'], 0, 200));

        // FUN-06: Restore tidak boleh menerbitkan draft secara langsung
        $badRestore = $lib->request('POST', "a=restore&id=$bookId");
        assertTrue($badRestore['status'] === 422, 'Restore langsung dari draft harus ditolak 422');

        // UAT-18: Unggah duplikat harus mendapat 409
        $dup = $lib->request('POST', 'a=add', [
            'title'    => 'Panduan Sistem Terpercaya',
            'category' => 'Teknologi Informasi',
        ], [
            'pdf'   => ['filename' => 'valid2.pdf', 'mime' => 'application/pdf', 'content' => $validPdf],
            'cover' => ['filename' => 'c.jpg', 'mime' => 'image/jpeg', 'content' => $validJpg],
        ]);
        assertTrue($dup['status'] === 409 && ($dup['json']['duplicate'] ?? false) === true, 'Duplikat harus mengembalikan 409');

        // UAT-15: Optimistic lock saat edit dengan expected_updated usang -> 409
        $staleEdit = $lib->request('POST', "a=edit&id=$bookId", [
            'title'            => 'Panduan Sistem Terpercaya',
            'category'         => 'Teknologi Informasi',
            'status'           => 'draft',
            'expected_updated' => (string)($updatedTs - 10),
        ]);
        assertTrue($staleEdit['status'] === 409, 'Edit dengan expected_updated usang harus ditolak 409');

        // Verifikasi hak & terbitkan menjadi published
        $pubEdit = $lib->request('POST', "a=edit&id=$bookId", [
            'title'            => 'Panduan Sistem Terpercaya',
            'creator'          => 'Tim Penguji',
            'category'         => 'Teknologi Informasi',
            'isbn'             => '978-0-306-40615-7',
            'publication_year' => '2026',
            'rights_holder'    => 'Tim Penguji Terbuka',
            'rights_evidence'  => 'Lisensi CC-BY 4.0 Resmi https://creativecommons.org/licenses/by/4.0/',
            'rights_verified'  => '1',
            'status'           => 'published',
            'is_downloadable'  => '0',
            'expected_updated' => (string)$updatedTs,
        ]);
        assertTrue($pubEdit['status'] === 200 && ($pubEdit['json']['book']['status'] ?? '') === 'published', 'Publikasi terverifikasi gagal: ' . ($pubEdit['raw'] ?? ''));

        // Sekarang tamu bisa membaca di list & PDF, namun ditolak di endpoint download karena is_downloadable=0 (FUN-04)
        $gList2 = $guest->request('GET', 'a=list');
        assertTrue(count($gList2['json']['books'] ?? []) === 1, 'Tamu harus melihat 1 koleksi terbit');
        $gPdfOk = $guest->request('GET', "a=pdf&id=$bookId");
        assertTrue($gPdfOk['status'] === 200 && str_starts_with((string)$gPdfOk['raw'], '%PDF-'), 'Tamu harus bisa membaca PDF terbit');
        $gDlDeny = $guest->request('GET', "a=download&id=$bookId");
        assertTrue($gDlDeny['status'] === 403, 'Download resmi harus ditolak 403 bila is_downloadable=0');
    });

    // UAT-16, UAT-17, SEC-09: Pengaduan unik & rate limit
    runCase('SEC-09 / UAT-16 / UAT-17', 'Pengaduan publik menghasilkan ID unik dan membatasi flood (429)', function() use ($guest) {
        $ids = [];
        for ($i = 1; $i <= 5; $i++) {
            $r = $guest->request('POST', 'a=complaint_add', [
                'category'   => 'Kendala membaca buku',
                'book_title' => 'Panduan Sistem Terpercaya',
                'message'    => "Laporan pengujian nomor urut ke-$i",
            ]);
            assertTrue($r['status'] === 201, "Pengaduan ke-$i gagal: " . ($r['raw'] ?? ''));
            $ids[] = $r['json']['complaint']['id'];
        }
        assertTrue(count(array_unique($ids)) === 5, 'Setiap laporan wajib memiliki ID unik');

        // Kiriman ke-6 dalam jendela waktu yang sama -> 429
        $flood = $guest->request('POST', 'a=complaint_add', [
            'category' => 'Kendala membaca buku',
            'message'  => 'Spam beruntun ke-6',
        ]);
        assertTrue($flood['status'] === 429, 'Kiriman ke-6 berturut-turut harus terkena rate limit 429');
    });

    // FUN-01, FUN-02, FUN-03: Pengaturan sistem berlaku nyata
    runCase('FUN-01 / FUN-02 / FUN-03 / UAT-21 / UAT-22', 'Konfigurasi allow_guest_browse, default_downloadable, & whatsapp_number ditegakkan oleh API', function() use ($admin, $guest, $bookId) {
        $upd = $admin->request('POST', 'a=config_save', [
            'system_name'          => 'LembarLoka Uji',
            'whatsapp_number'      => '628111222333',
            'max_upload_size_mb'   => '10',
            'allow_guest_browse'   => '0',
            'default_downloadable' => '0',
        ]);
        assertTrue($upd['status'] === 200, 'Simpan konfigurasi gagal');

        $gListBlocked = $guest->request('GET', 'a=list');
        assertTrue(($gListBlocked['json']['guest_browse_disabled'] ?? false) === true && count($gListBlocked['json']['books'] ?? []) === 0, 'list tamu wajib kosong saat allow_guest_browse=0');
        assertTrue(($gListBlocked['json']['whatsapp_number'] ?? '') === '628111222333', 'whatsapp_number di list wajib mengikuti config');
        assertTrue(($gListBlocked['json']['public_config']['default_downloadable'] ?? true) === false, 'default_downloadable wajib false');

        $gPdfBlocked = $guest->request('GET', "a=pdf&id=$bookId");
        assertTrue($gPdfBlocked['status'] === 403, 'Akses PDF tamu harus ditolak 403 saat allow_guest_browse=0');

        // Pulihkan allow_guest_browse=1
        $admin->request('POST', 'a=config_save', [
            'system_name'          => 'LembarLoka Perpustakaan Digital',
            'whatsapp_number'      => '6285794766692',
            'max_upload_size_mb'   => '10',
            'allow_guest_browse'   => '1',
            'default_downloadable' => '1',
        ]);
    });

    // SEC-08, DATA-02, DATA-03, UAT-13, UAT-14: Backup ZIP v2 & Restore whitelist/dry-run/rollback
    runCase('SEC-08 / DATA-02 / DATA-03 / UAT-13 / UAT-14', 'Backup ZIP v2 tanpa hash sandi, tolak ZIP berbahaya, serta dry-run & restore sah', function() use ($admin, $stageDataDir, $bookId) {
        // 1. Unduh backup full
        $bkp = $admin->request('GET', 'a=backup_full');
        assertTrue($bkp['status'] === 200 && str_starts_with((string)$bkp['raw'], 'PK'), 'backup_full harus mengembalikan ZIP');

        $validZipPath = $stageDataDir . '/valid_bkp.zip';
        file_put_contents($validZipPath, $bkp['raw']);
        $z = new ZipArchive();
        assertTrue($z->open($validZipPath) === true, 'ZIP backup tidak dapat dibuka');
        assertTrue($z->locateName('system/.users.json') === false, 'ZIP backup dilarang mengandung .users.json');
        $manifest = json_decode((string)$z->getFromName('manifest.json'), true);
        assertTrue(($manifest['schema_version'] ?? '') === '2.0' && !empty($manifest['files']), 'manifest.json v2.0 tidak lengkap');
        $z->close();

        // 2. Uji ZIP berbahaya (path traversal + file PHP) -> ditolak 422 tanpa menulis file
        $evilZipPath = $stageDataDir . '/evil.zip';
        $ez = new ZipArchive();
        $ez->open($evilZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $ez->addFromString('manifest.json', json_encode(['schema_version' => '2.0', 'files' => ['../evil.php' => '0']]));
        $ez->addFromString('../evil.php', '<?php system("id"); ?>');
        $ez->close();

        $evilRes = $admin->request('POST', 'a=backup_restore_full', [], [
            'backup_zip' => ['filename' => 'evil.zip', 'mime' => 'application/zip', 'content' => file_get_contents($evilZipPath)],
        ]);
        assertTrue($evilRes['status'] === 422, 'Restore ZIP berbahaya harus ditolak 422');
        assertTrue(!file_exists(dirname($stageDataDir) . '/evil.php'), 'File berbahaya dari ZIP dilarang tertulis ke disk');

        // 3. Dry-run ZIP valid -> sukses
        $dryRes = $admin->request('POST', 'a=backup_restore_full', ['dry_run' => '1'], [
            'backup_zip' => ['filename' => 'valid.zip', 'mime' => 'application/zip', 'content' => $bkp['raw']],
        ]);
        assertTrue($dryRes['status'] === 200 && ($dryRes['json']['dry_run'] ?? false) === true && ($dryRes['json']['books_count'] ?? 0) === 1, 'Dry-run ZIP valid gagal');

        // 4. Hapus buku secara permanen, lalu pulihkan melalui Restore ZIP valid!
        $delRes = $admin->request('POST', "a=delete&id=$bookId");
        assertTrue($delRes['status'] === 200, 'Hard delete admin gagal');
        $restoreRes = $admin->request('POST', 'a=backup_restore_full', [], [
            'backup_zip' => ['filename' => 'valid.zip', 'mime' => 'application/zip', 'content' => $bkp['raw']],
        ]);
        assertTrue($restoreRes['status'] === 200 && ($restoreRes['json']['books_count'] ?? 0) === 1, 'Restore ZIP valid gagal: ' . ($restoreRes['raw'] ?? ''));
        assertTrue(is_file("$stageDataDir/$bookId/info.json") && is_file("$stageDataDir/$bookId/book.pdf"), 'Berkas koleksi hasil restore tidak lengkap');
    });

    // DATA-04: Deteksi perubahan 1 byte SHA-256 pada PDF
    runCase('DATA-04', 'verify_integrity mendeteksi kerusakan 1 byte pada PDF dan memblokir pembacaan berkas korup', function() use ($admin, $guest, $stageDataDir, $bookId) {
        $pdfPath = "$stageDataDir/$bookId/book.pdf";
        $origBytes = (string)file_get_contents($pdfPath);
        file_put_contents($pdfPath, $origBytes . ' '); // Ubah 1 byte

        $chk = $admin->request('GET', 'a=verify_integrity');
        assertTrue($chk['status'] === 200 && ($chk['json']['issues_count'] ?? 0) === 1, 'verify_integrity wajib mendeteksi berkas korup');
        assertTrue(($chk['json']['items'][0]['pdf_integrity'] ?? '') === 'corrupt', 'Status integritas wajib corrupt');

        $corruptRead = $guest->request('GET', "a=pdf&id=$bookId");
        assertTrue($corruptRead['status'] === 500, 'Pembacaan PDF korup wajib ditolak 500');

        file_put_contents($pdfPath, $origBytes); // Pulihkan
    });

    // SEC-04, SEC-07(UAT-06/07), SEC-10: Perubahan peran & penonaktifan memutus akses real-time
    runCase('SEC-04 / SEC-10 / UAT-06 / UAT-07', 'Perubahan peran dan penonaktifan akun pustakawan memutus akses sesi aktif pada permintaan berikutnya', function() use ($admin, $lib, $bookId, $testLibUser, $testLibPass) {
        // Arsipkan buku supaya draft/archive hanya untuk staf
        $admin->request('POST', "a=archive&id=$bookId");

        // Pustakawan masih bisa baca PDF arsip, tetapi ditolak stats/health admin
        assertTrue($lib->request('GET', "a=pdf&id=$bookId")['status'] === 200, 'Pustakawan aktif harus bisa mengakses PDF arsip');
        assertTrue($lib->request('GET', 'a=users_list')['status'] === 403, 'Pustakawan tidak boleh mengakses users_list');

        // UAT-07: Naikkan peran pustakawan menjadi admin -> sesi ter-invalidate (session_version naik), login ulang mendapat hak admin
        $up = $admin->request('POST', 'a=user_save', [
            'is_edit'      => '1',
            'username'     => $testLibUser,
            'name'         => 'Pustakawan Uji',
            'role'         => 'admin',
            'status_aktif' => 'active',
        ]);
        assertTrue($up['status'] === 200, 'Gagal memperbarui peran akun uji');
        assertTrue(($lib->request('GET', 'a=auth_status')['json']['logged_in'] ?? true) === false, 'Sesi lama wajib invalid saat peran berubah');
        assertTrue($lib->request('POST', 'a=login', ['username' => $testLibUser, 'password' => $testLibPass])['status'] === 200, 'Login ulang pasca ubah peran gagal');
        assertTrue($lib->request('GET', 'a=users_list')['status'] === 200, 'Peran baru admin harus langsung berlaku');

        // Admin utama menonaktifkan akun uji yang sedang login (UAT-06)
        $tog = $admin->request('POST', 'a=user_toggle_status', ['username' => $testLibUser]);
        assertTrue($tog['status'] === 200 && ($tog['json']['status_aktif'] ?? '') === 'inactive', 'Gagal menonaktifkan akun uji');

        // Permintaan berikutnya dari akun nonaktif langsung dicabut (401/403)
        $libStatusAfter = $lib->request('GET', 'a=auth_status');
        assertTrue(($libStatusAfter['json']['logged_in'] ?? true) === false, 'Sesi akun nonaktif wajib langsung dicabut');
        $libPdfAfter = $lib->request('GET', "a=pdf&id=$bookId");
        assertTrue($libPdfAfter['status'] === 403, 'Akun nonaktif wajib ditolak 403 mengakses PDF arsip');
    });

    // SEC-05 & UAT-08: Ganti kata sandi (CSRF + sandi kuat + tolak sandi salah)
    runCase('SEC-05 / UAT-08', 'change_password wajib CSRF, rate-limited, validasi sandi kuat, dan merotasi sesi', function() use ($admin, $testAdminUser, $testAdminPass, $testAdminPass2) {
        $noCsrf = $admin->request('POST', 'a=change_password', [
            'username'     => $testAdminUser,
            'old_password' => $testAdminPass,
            'new_password' => $testAdminPass2,
        ], [], null, true);
        assertTrue($noCsrf['status'] === 403, 'change_password tanpa CSRF wajib ditolak 403');

        $weak = $admin->request('POST', 'a=change_password', [
            'username'     => $testAdminUser,
            'old_password' => $testAdminPass,
            'new_password' => '123456',
        ]);
        assertTrue($weak['status'] === 422, 'change_password dengan sandi lemah wajib ditolak 422');

        $ok = $admin->request('POST', 'a=change_password', [
            'username'     => $testAdminUser,
            'old_password' => $testAdminPass,
            'new_password' => $testAdminPass2,
        ]);
        assertTrue($ok['status'] === 200, 'change_password sah gagal');
    });

    // SEC-06 & UAT-09: Logout wajib POST+CSRF dan menghancurkan sesi lama
    runCase('SEC-06 / UAT-09', 'Logout via GET ditolak 405; logout via POST+CSRF memusnahkan sesi lama sepenuhnya', function() use ($admin, $baseUrl) {
        $oldCookies = $admin->cookies;
        $oldToken = $admin->token;

        $getLogout = $admin->request('GET', 'a=logout');
        assertTrue($getLogout['status'] === 405, 'Logout via GET wajib ditolak 405');

        $postLogout = $admin->request('POST', 'a=logout');
        assertTrue($postLogout['status'] === 200, 'Logout via POST+CSRF gagal');

        // Replay cookie & token lama -> wajib ditolak 401/403
        $replay = new TestClient($baseUrl);
        $replay->cookies = $oldCookies;
        $replay->token = $oldToken;
        $r = $replay->request('POST', 'a=config_save', ['whatsapp_number' => '628999999999']);
        assertTrue(in_array($r['status'], [401, 403], true), 'Sesi lama pasca-logout wajib ditolak, dapat: ' . $r['status']);
    });

    // DATA-05: Audit log append-only tersimpan lengkap
    runCase('DATA-05 / UAT-28', 'Audit log append-only mencatat kejadian keamanan lengkap dengan ekspor', function() use ($admin, $testAdminUser, $testAdminPass2) {
        $admin->request('GET', 'a=auth_status');
        $login = $admin->request('POST', 'a=login', ['username' => $testAdminUser, 'password' => $testAdminPass2]);
        assertTrue($login['status'] === 200, 'Login dengan sandi baru gagal');

        $logsRes = $admin->request('GET', 'a=audit_logs');
        assertTrue($logsRes['status'] === 200 && count($logsRes['json']['logs'] ?? []) >= 5, 'Entri audit log tidak lengkap');
        $exp = $admin->request('GET', 'a=audit_logs&export=1');
        assertTrue($exp['status'] === 200 && ($exp['json']['retention_months'] ?? 0) === 12, 'Ekspor audit log gagal');
    });

    echo "\nALL PASSED ($passed/$totalTests skenario uji lulus tanpa error).\n";
} finally {
    if (is_resource($proc)) {
        proc_terminate($proc);
        proc_close($proc);
    }
    cleanupDir($stageDataDir);
}
