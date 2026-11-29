import argparse
import ftplib
import os
import sys
from pathlib import Path

# Whitelist ketat berkas runtime yang diizinkan diunggah ke webroot publik.
# File data (.users.json, .config.json, .audit_logs, koleksi/*), skrip deployment,
# dokumentasi lokal, sumber dev, dan arsip ZIP TIDAK PERNAH diunggah secara otomatis.
RUNTIME_FILES = [
    "index.html",
    "api.php",
    ".htaccess",
    "koleksi/.htaccess",
]
RUNTIME_DIRS = [
    "assets",
    "vendor",
]
NON_RUNTIME_LEGACY_FILES = [
    "AKTIFKAN-STACK-DRAFT.bat",
    "BACA-DULU.txt",
    "package.json",
    "vite.config.js",
]


def load_env_file(env_path: Path) -> None:
    if not env_path.is_file():
        return
    for raw_line in env_path.read_text(encoding="utf-8").splitlines():
        line = raw_line.strip()
        if not line or line.startswith("#") or "=" not in line:
            continue
        k, v = line.split("=", 1)
        k = k.strip()
        v = v.strip().strip('"').strip("'")
        if k and k not in os.environ:
            os.environ[k] = v


def get_ftp_config() -> dict:
    env_override = os.environ.get("LEMBARLOKA_DEPLOY_ENV", "").strip()
    if env_override:
        load_env_file(Path(env_override))
    else:
        default_home_env = Path.home() / ".lembarloka.env"
        if default_home_env.is_file():
            load_env_file(default_home_env)

    host = os.environ.get("LEMBARLOKA_FTP_HOST", "").strip()
    user = os.environ.get("LEMBARLOKA_FTP_USER", "").strip()
    passwd = os.environ.get("LEMBARLOKA_FTP_PASS", "").strip()
    port = int(os.environ.get("LEMBARLOKA_FTP_PORT", "21") or "21")
    remote_root = os.environ.get("LEMBARLOKA_REMOTE_ROOT", "htdocs").strip("/") or "htdocs"
    use_tls = os.environ.get("LEMBARLOKA_FTP_TLS", "1").strip() != "0"

    if not host or not user or not passwd:
        print(
            "[!] Kredensial deployment belum disetel.\n"
            "    Setel variabel lingkungan LEMBARLOKA_FTP_HOST, LEMBARLOKA_FTP_USER, dan LEMBARLOKA_FTP_PASS,\n"
            "    atau simpan di berkas %USERPROFILE%\\.lembarloka.env (di luar folder web).\n"
            "    Lihat contoh pada .deploy.env.example.",
            file=sys.stderr,
        )
        sys.exit(1)

    return {
        "host": host,
        "port": port,
        "user": user,
        "passwd": passwd,
        "remote_root": remote_root,
        "use_tls": use_tls,
    }


def connect_ftp(cfg: dict) -> ftplib.FTP:
    host = cfg["host"]
    port = cfg["port"]
    print(f"[*] Menghubungkan ke {host}:{port} (TLS={'ON' if cfg['use_tls'] else 'OFF'})...")
    if cfg["use_tls"]:
        ftp = ftplib.FTP_TLS()
        ftp.connect(host, port, timeout=30)
        try:
            ftp.auth()
            ftp.login(cfg["user"], cfg["passwd"])
            ftp.prot_p()
        except Exception as tls_err:
            print(f"[!] FTPS gagal ({tls_err}). Pastikan server mendukung TLS atau setel LEMBARLOKA_FTP_TLS=0.", file=sys.stderr)
            raise
    else:
        ftp = ftplib.FTP()
        ftp.connect(host, port, timeout=30)
        ftp.login(cfg["user"], cfg["passwd"])

    ftp.set_pasv(True)
    print(f"[+] Berhasil masuk ke server deployment.")
    return ftp


def ensure_remote_dir(ftp: ftplib.FTP, remote_dir: str) -> None:
    parts = [p for p in remote_dir.strip("/").split("/") if p]
    cur = ""
    for part in parts:
        cur += "/" + part
        try:
            ftp.cwd(cur)
        except ftplib.error_perm:
            ftp.mkd(cur)
            ftp.cwd(cur)


def is_whitelisted_runtime(rel_path: str) -> bool:
    norm = rel_path.replace("\\", "/")
    while norm.startswith("./"):
        norm = norm[2:]
    if norm in RUNTIME_FILES:
        return True
    for d in RUNTIME_DIRS:
        if norm.startswith(d + "/"):
            name = os.path.basename(norm)
            if name.startswith(".") or norm.endswith((".map", ".tmp", ".bak")):
                return False
            return True
    return False


def collect_runtime_files() -> list[str]:
    files = []
    for f in RUNTIME_FILES:
        if os.path.isfile(f):
            files.append(f)
    for d in RUNTIME_DIRS:
        if not os.path.isdir(d):
            continue
        for root, dirs, filenames in os.walk(d):
            dirs[:] = [sub for sub in dirs if not sub.startswith(".")]
            for fn in filenames:
                rel = os.path.relpath(os.path.join(root, fn), ".").replace("\\", "/")
                if is_whitelisted_runtime(rel):
                    files.append(rel)
    return sorted(files)


def upload_file(ftp: ftplib.FTP, local_path: str, remote_root: str) -> None:
    rel = os.path.relpath(local_path, ".").replace("\\", "/")
    if not is_whitelisted_runtime(rel):
        raise ValueError(f"Berkas '{rel}' tidak termasuk whitelist runtime dan diblokir demi keamanan.")

    remote_path = f"/{remote_root}/{rel}"
    remote_dir = os.path.dirname(remote_path).replace("\\", "/")
    filename = os.path.basename(remote_path)
    ensure_remote_dir(ftp, remote_dir)

    size = os.path.getsize(local_path)
    print(f"  [>] Mengunggah: {remote_path} ({size} bytes)...")
    with open(local_path, "rb") as f:
        ftp.storbinary(f"STOR {filename}", f)


def cleanup_remote_legacy(ftp: ftplib.FTP, remote_root: str) -> None:
    print("[*] Memeriksa berkas non-runtime lama di root hosting...")
    ftp.cwd(f"/{remote_root}")
    for legacy_name in NON_RUNTIME_LEGACY_FILES:
        try:
            ftp.delete(legacy_name)
            print(f"  [-] Dihapus dari hosting: /{remote_root}/{legacy_name}")
        except ftplib.error_perm:
            pass


def main() -> None:
    parser = argparse.ArgumentParser(description="Deploy terkendali berkas runtime LembarLoka ke hosting.")
    parser.add_argument("files", nargs="*", help="Daftar berkas runtime tertentu untuk diunggah (opsional).")
    parser.add_argument("--dry-run", action="store_true", help="Tampilkan daftar berkas whitelist tanpa mengunggah.")
    parser.add_argument("--cleanup-remote", action="store_true", help="Hapus berkas non-runtime lama di /htdocs.")
    args = parser.parse_args()

    targets = args.files if args.files else collect_runtime_files()
    for t in targets:
        if not os.path.isfile(t):
            print(f"[!] Berkas tidak ditemukan: {t}", file=sys.stderr)
            sys.exit(1)
        if not is_whitelisted_runtime(t):
            print(f"[!] Ditolak: '{t}' berada di luar whitelist berkas runtime.", file=sys.stderr)
            sys.exit(1)

    if args.dry_run:
        print("[DRY-RUN] Daftar berkas runtime yang akan disinkronkan:")
        for t in targets:
            print(" -", t.replace("\\", "/"))
        return

    cfg = get_ftp_config()
    ftp = connect_ftp(cfg)
    try:
        for t in targets:
            upload_file(ftp, t, cfg["remote_root"])
        if args.cleanup_remote:
            cleanup_remote_legacy(ftp, cfg["remote_root"])
        print(f"\n[+] Selesai! Sebanyak {len(targets)} berkas runtime telah diperbarui.")
    finally:
        try:
            ftp.quit()
        except Exception:
            pass


if __name__ == "__main__":
    main()
