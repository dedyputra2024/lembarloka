import {loadPdf, pageImage} from './pdf-tools.js';
import {localEngine} from './fold.js';
import {engine, renderShelf} from './stack.js';

const $ = id => document.getElementById(id);
// Icon SVG Standar (Sesuai Arahan Klien & Standar Desain UI Modern)
const SVG_ICONS = {
  book: '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1-2.5-2.5Z"/><path d="M6 2v20"/></svg>',
  info: '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>',
  edit: '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 3a2.85 2.85 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5Z"/><path d="m15 5 4 4"/></svg>',
  image: '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="18" height="18" x="3" y="3" rx="2" ry="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-3.086-3.086a2 2 0 0 0-2.828 0L6 21"/></svg>',
  archive: '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="20" height="5" x="2" y="3" rx="1"/><path d="M4 8v11a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8"/><path d="M10 12h4"/></svg>',
  restore: '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/></svg>',
  trash: '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18"/><path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/><path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/><line x1="10" x2="10" y1="11" y2="17"/><line x1="14" x2="14" y1="11" y2="17"/></svg>',
  eye: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>',
  eyeOff: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9.88 9.88a3 3 0 1 0 4.24 4.24"/><path d="M10.73 5.08A10.43 10.43 0 0 1 12 5c7 0 10 7 10 7a13.16 13.16 0 0 1-1.67 2.68"/><path d="M6.61 6.61A13.526 13.526 0 0 0 2 12s3 7 10 7a9.74 9.74 0 0 0 5.39-1.61"/><line x1="2" x2="22" y1="2" y2="22"/></svg>',
  expand: '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m21 3-6 6"/><path d="M21 9V3h-6"/><path d="M3 21l6-6"/><path d="M3 15v6h6"/></svg>',
  shrink: '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m3 3 6 6"/><path d="M9 3v6H3"/><path d="m21 21-6-6"/><path d="M15 21v-6h6"/></svg>'
};


// Konfigurasi Layanan Dinamis (Disinkronkan dari Server — FUN-01..03, OPS-01)
let systemConfig = {
  system_name: 'LembarLoka Perpustakaan Digital',
  whatsapp_number: '6285794766692',
  max_upload_size_mb: 10,
  effective_max_upload_mb: 10,
  php_upload_max_mb: 10,
  php_post_max_mb: 10,
  allow_guest_browse: true,
  default_downloadable: true,
  default_categories: ['Teknologi Informasi']
};

// Koleksi Demo Telah Dihapus Permanen Sesuai Instruksi Pengguna
const demos = [];

let books = [], token = '', active = null, audio = null;
let currentRole = 'guest'; // guest (publik tanpa login), pustakawan, admin
let currentUser = null;
let editingBookId = null;
let editingExpectedUpdated = null;
let allowDuplicateNext = false;
let selectedBook = null;
let guestBrowseDisabled = false;
let lastFocusedBeforeModal = null;

function applySystemConfig(cfg) {
  if (!cfg || typeof cfg !== 'object') return;
  systemConfig = {...systemConfig, ...cfg};
  const waNum = String(systemConfig.whatsapp_number || '6285794766692');
  document.querySelectorAll('.wa-number-text').forEach(node => {
    node.textContent = waNum;
  });
  if ($('footerSystemName') && systemConfig.system_name) {
    $('footerSystemName').textContent = systemConfig.system_name;
  }
  if ($('uploadSizeHint')) {
    const effMb = systemConfig.effective_max_upload_mb || systemConfig.max_upload_size_mb || 10;
    $('uploadSizeHint').textContent = `(Maksimal ${effMb} MB sesuai batas server, format PDF tanpa enkripsi)`;
  }
}

function openManagedDialog(dlg) {
  lastFocusedBeforeModal = document.activeElement;
  dlg.showModal();
}

document.querySelectorAll('dialog').forEach(dlg => {
  dlg.addEventListener('close', () => {
    if (lastFocusedBeforeModal && typeof lastFocusedBeforeModal.focus === 'function' && document.contains(lastFocusedBeforeModal)) {
      lastFocusedBeforeModal.focus();
      lastFocusedBeforeModal = null;
    }
  });

  // Delegasi klik penutup modal (semua tombol bertribut data-close di dalam dialog)
  dlg.querySelectorAll('[data-close]').forEach(btn => {
    btn.addEventListener('click', () => dlg.close());
  });

  // Tutup dialog saat klik di luar kotak modal (backdrop)
  dlg.addEventListener('click', e => {
    if (e.target === dlg) {
      dlg.close();
    }
  });
});

// Tutup sidebar secara default di perangkat seluler agar katalog langsung terlihat (UX-01)
if (window.innerWidth <= 960) {
  document.querySelectorAll('.catalog-sidebar details.sidebar-card').forEach(d => d.removeAttribute('open'));
}

// Efek Suara Lembar Halaman
let muted = false;
try { muted = localStorage.getItem('lembarloka.mute') === '1'; } catch {}
function soundButton() {
  $('sound').textContent = muted ? 'Suara mati' : 'Suara aktif';
  $('sound').setAttribute('aria-pressed', String(!muted));
}
function prime() {
  try { audio ??= new AudioContext(); audio.resume().catch(() => {}); } catch {}
}
function rustle() {
  if (muted || !audio || audio.state !== 'running') return;
  const duration = .28, buf = audio.createBuffer(1, Math.ceil(audio.sampleRate * duration), audio.sampleRate), out = buf.getChannelData(0);
  for (let i = 0; i < out.length; i++) {
    const t = i / out.length;
    out[i] = (Math.random() * 2 - 1) * Math.sin(t * Math.PI) ** 2 * (.4 + .6 * Math.abs(Math.sin(13 * t)));
  }
  const src = audio.createBufferSource(), filter = audio.createBiquadFilter(), gain = audio.createGain();
  src.buffer = buf; filter.type = 'bandpass'; filter.frequency.value = 2100; filter.Q.value = .65; gain.gain.value = .35;
  src.connect(filter).connect(gain).connect(audio.destination); src.start();
}
$('sound').onclick = () => {
  prime(); muted = !muted;
  try { localStorage.setItem('lembarloka.mute', muted ? '1' : '0'); } catch {}
  soundButton(); if (!muted) rustle();
};
soundButton();

// DOM Helper
function el(tag, cls, txt) {
  const n = document.createElement(tag);
  if (cls) n.className = cls;
  if (txt !== undefined) n.textContent = txt;
  return n;
}

// -------------------------------------------------------------
// INTEGRASI WHATSAPP PENGADUAN & LAPORAN (DINAMIS DARI KONFIGURASI)
// -------------------------------------------------------------

function openWhatsAppUrl(text) {
  const waNum = String(systemConfig.whatsapp_number || '6285794766692').replace(/\D/g, '') || '6285794766692';
  const url = `https://wa.me/${waNum}?text=${encodeURIComponent(text)}`;
  window.open(url, '_blank', 'noopener,noreferrer');
}

async function recordComplaintToSystem(reporterType, reporterName, category, bookTitle, message) {
  try {
    const fd = new FormData();
    fd.set('reporter_type', reporterType);
    fd.set('reporter_name', reporterName);
    fd.set('category', category);
    fd.set('book_title', bookTitle || '-');
    fd.set('message', message);
    await api('complaint_add', fd);
  } catch (err) {
    console.warn('Pencatatan laporan ke sistem lokal:', err.message);
  }
}

function openWhatsAppComplaintModal(prefilledBook = '', prefilledCategory = '') {
  $('waBookTitle').value = prefilledBook;
  if (prefilledCategory && $('waCategory')) {
    $('waCategory').value = prefilledCategory;
  }
  $('waMessage').value = '';
  $('waModalMsg').textContent = '';
  openManagedDialog($('waModal'));
}

$('waModal').querySelector('[data-close]').onclick = () => $('waModal').close();
$('waFloatingBtn').onclick = () => openWhatsAppComplaintModal('');
$('btnOpenWaFromInfo').onclick = () => {
  $('infoModal').close();
  openWhatsAppComplaintModal('');
};

$('waComplaintForm').onsubmit = async e => {
  e.preventDefault();
  const book = $('waBookTitle').value.trim() || 'Umum';
  const cat = $('waCategory').value;
  const msg = $('waMessage').value.trim();

  if (msg.length < 5) {
    $('waModalMsg').style.color = '#a32b2b';
    $('waModalMsg').textContent = 'Mohon tuliskan uraian kendala minimal 5 karakter.';
    return;
  }

  $('btnSubmitWa').disabled = true;
  $('waModalMsg').style.color = '#333';
  $('waModalMsg').textContent = 'Mencatat laporan ke sistem…';
  try {
    await api('complaint_add', (() => {
      const fd = new FormData();
      fd.set('reporter_type', 'Pembaca');
      fd.set('reporter_name', 'Pembaca Umum');
      fd.set('category', cat);
      fd.set('book_title', book);
      fd.set('message', msg);
      return fd;
    })());

    const waText = 
`*PENGADUAN LAYANAN LEMBARLOKA*
Halo Admin Perpustakaan Digital LembarLoka,

*Kategori:* ${cat}
*Koleksi Terkait:* ${book}
*Pelapor:* Pembaca Umum
*Uraian Kendala:*
${msg}

_Dikirim otomatis melalui Sistem Perpustakaan Digital LembarLoka_`;

    openWhatsAppUrl(waText);
    $('waModal').close();
  } catch (err) {
    $('waModalMsg').style.color = '#a32b2b';
    $('waModalMsg').textContent = err.message;
  } finally {
    $('btnSubmitWa').disabled = false;
  }
};

// -------------------------------------------------------------
// ROLE-BASED ACCESS CONTROL (RBAC) UI PERMISSIONS
// (HANYA DUA PERAN STAF: ADMIN DAN PUSTAKAWAN; PEMBACA TANPA LOGIN)
// -------------------------------------------------------------

function applyRolePermissions() {
  const role = currentUser ? (currentUser.role || 'guest') : currentRole;
  const isAdmin = (role === 'admin');
  const isPustakawan = (role === 'pustakawan' || role === 'librarian');
  const isStaff = isAdmin || isPustakawan;

  // Navigasi Dasbor Staf
  $('navAdmin').style.display = isAdmin ? 'inline-block' : 'none';
  $('navCurator').style.display = (isPustakawan && !isAdmin) ? 'inline-block' : 'none';

  // Tombol aksi manajemen katalog (Hanya Pustakawan & Admin)
  $('add').style.display = isStaff ? 'inline-flex' : 'none';
  $('btnBackup').style.display = isStaff ? 'inline-flex' : 'none';

  // Badge Status Login Staf di Header
  if (currentUser && isStaff) {
    const roleBadge = el('span', `badge-role badge-role-${currentUser.role}`, currentUser.role.toUpperCase());
    $('loggedUserName').replaceChildren(document.createTextNode(currentUser.name + ' '), roleBadge);
    $('loggedInUserBox').style.display = 'inline-flex';
    $('btnOpenAuth').style.display = 'none';
  } else {
    $('loggedInUserBox').style.display = 'none';
    $('btnOpenAuth').style.display = 'inline-flex';
  }

  render();
}

// -------------------------------------------------------------
// AUTENTIKASI PENGGUNA STAF (ADMIN & PUSTAKAWAN)
// -------------------------------------------------------------

async function checkAuthStatus() {
  try {
    const res = await api('auth_status');
    if (res.token) token = res.token;
    if (res.public_config) applySystemConfig(res.public_config);
    else if (res.whatsapp_number) applySystemConfig({whatsapp_number: res.whatsapp_number});

    if (res.logged_in && res.user && (res.user.role === 'admin' || res.user.role === 'pustakawan' || res.user.role === 'librarian')) {
      currentUser = res.user;
      let r = res.user.role;
      if (r === 'librarian') r = 'pustakawan';
      currentRole = r;
      currentUser.role = r;
    } else {
      currentUser = null;
      currentRole = 'guest';
    }
  } catch {
    currentUser = null;
    currentRole = 'guest';
  }

  // Katalog publik SELALU tampil di awal, form login tertutup
  $('authGate').style.display = 'none';
  $('mainApp').style.display = 'block';
  applyRolePermissions();
}

// Buka Gerbang Masuk Staf
$('btnOpenAuth').onclick = async () => {
  if (!token) await checkAuthStatus();
  $('authGate').style.display = 'flex';
  $('mainApp').style.display = 'none';
  $('loginForm').style.display = 'block';
  $('changePwdForm').style.display = 'none';
  $('authMsg').textContent = '';
  $('loginUsername').focus();
};

// Tombol Kembali ke Katalog Publik
$('btnBackToCatalog').onclick = () => {
  $('authGate').style.display = 'none';
  $('mainApp').style.display = 'block';
};
$('btnPwdBackToCatalog').onclick = () => {
  $('authGate').style.display = 'none';
  $('mainApp').style.display = 'block';
};

// Toggle Tampilkan / Sembunyikan Kata Sandi
function setupPasswordToggle(btnId, inputId) {
  const btn = $(btnId);
  const input = $(inputId);
  if (!btn || !input) return;
  btn.innerHTML = SVG_ICONS.eye;
  btn.onclick = () => {
    const isPwd = input.type === 'password';
    input.type = isPwd ? 'text' : 'password';
    btn.innerHTML = isPwd ? SVG_ICONS.eyeOff : SVG_ICONS.eye;
    btn.setAttribute('aria-label', isPwd ? 'Sembunyikan kata sandi' : 'Tampilkan kata sandi');
  };
}
setupPasswordToggle('btnToggleLoginPwd', 'loginPassword');
setupPasswordToggle('btnToggleOldPwd', 'pwdOld');
setupPasswordToggle('btnToggleNewPwd', 'pwdNew');

$('btnAuthChangePwd').onclick = () => {
  $('authGate').style.display = 'flex';
  $('mainApp').style.display = 'none';
  $('loginForm').style.display = 'none';
  $('changePwdForm').style.display = 'block';
  if (currentUser) $('pwdUsername').value = currentUser.username;
  $('pwdMsg').textContent = '';
};

$('btnSwitchChangePwd').onclick = () => {
  $('authMsg').textContent = '';
  $('pwdMsg').textContent = '';
  $('loginForm').style.display = 'none';
  $('changePwdForm').style.display = 'block';
  if ($('loginUsername').value) $('pwdUsername').value = $('loginUsername').value;
};

$('btnSwitchLogin').onclick = () => {
  $('authMsg').textContent = '';
  $('pwdMsg').textContent = '';
  $('changePwdForm').style.display = 'none';
  $('loginForm').style.display = 'block';
};

// Submit Form Masuk Staf
$('loginForm').onsubmit = async e => {
  e.preventDefault();
  $('authMsg').style.color = '#333';
  $('authMsg').textContent = 'Memverifikasi akun staf…';
  $('btnLoginSubmit').disabled = true;

  try {
    if (!token) await checkAuthStatus();
    const data = new FormData($('loginForm'));
    const res = await api('login', data);
    token = res.token || token;
    if (res.public_config) applySystemConfig(res.public_config);
    currentUser = res.user;
    let r = res.user.role;
    if (r === 'librarian') r = 'pustakawan';
    currentRole = r;
    currentUser.role = r;
    try { localStorage.setItem('lembarloka.auth_sync', String(Date.now())); } catch {}

    $('authGate').style.display = 'none';
    $('mainApp').style.display = 'block';
    applyRolePermissions();
    await refresh();
  } catch (err) {
    $('authMsg').style.color = '#a32b2b';
    $('authMsg').textContent = err.message;
  } finally {
    $('btnLoginSubmit').disabled = false;
  }
};

// Submit Ganti Kata Sandi Staf
$('changePwdForm').onsubmit = async e => {
  e.preventDefault();
  $('pwdMsg').style.color = '#333';
  $('pwdMsg').textContent = 'Menyimpan kata sandi baru…';
  $('btnSavePwdSubmit').disabled = true;
  try {
    if (!token) await checkAuthStatus();
    const data = new FormData($('changePwdForm'));
    const res = await api('change_password', data);
    if (res.token) token = res.token;
    $('pwdMsg').style.color = '#25603a';
    $('pwdMsg').textContent = res.message || 'Kata sandi berhasil diperbarui!';
    $('pwdOld').value = '';
    $('pwdNew').value = '';
    setTimeout(() => {
      $('btnSwitchLogin').click();
    }, 1200);
  } catch (err) {
    $('pwdMsg').style.color = '#a32b2b';
    $('pwdMsg').textContent = err.message;
  } finally {
    $('btnSavePwdSubmit').disabled = false;
  }
};

// Keluar / Logout (POST + CSRF + Sinkronisasi Lintas Tab)
$('btnLogout').onclick = async () => {
  if (!confirm('Apakah Anda yakin ingin keluar dari sesi staf?')) return;
  try {
    const res = await api('logout', new FormData());
    if (res.token) token = res.token;
    currentUser = null;
    currentRole = 'guest';
    try { localStorage.setItem('lembarloka.auth_sync', String(Date.now())); } catch {}
    applyRolePermissions();
    await refresh();
  } catch (err) {
    alert('Gagal keluar dari sesi: ' + err.message);
  }
};

window.addEventListener('storage', e => {
  if (e.key === 'lembarloka.auth_sync') {
    checkAuthStatus().then(refresh);
  }
});

// -------------------------------------------------------------
// API CLIENT
// -------------------------------------------------------------

async function api(action, body) {
  const r = await fetch('api.php?a=' + action, body ? {method: 'POST', headers: {'X-Book-Token': token}, body} : {cache: 'no-store'});
  let data;
  try { data = await r.json(); } catch { throw Error('Periksa koneksi jaringan atau hubungi administrator perpustakaan.'); }
  if (!r.ok) {
    const err = new Error(data.error || 'Permintaan gagal diproses.');
    err.status = r.status;
    err.data = data;
    throw err;
  }
  return data;
}

// -------------------------------------------------------------
// MUAT & REFRESH KATALOG
// -------------------------------------------------------------

async function refresh() {
  try {
    const result = await api('list');
    books = Array.isArray(result.books) ? [...result.books] : [];
    guestBrowseDisabled = Boolean(result.guest_browse_disabled);
    token = result.token || token;
    if (result.public_config) applySystemConfig(result.public_config);
    else if (result.whatsapp_number) applySystemConfig({whatsapp_number: result.whatsapp_number});
    $('status').textContent = '';
  } catch (e) {
    $('status').textContent = 'Koleksi belum dapat dimuat dari server: ' + e.message;
  }
  render();
}


// Pagination State (Sesuai Rekomendasi Klien)
let currentPage = 1;
const ITEMS_PER_PAGE = 8;

function updatePagination(totalItems) {
  const wrap = $('paginationWrap');
  if (!wrap) return;
  const totalPages = Math.ceil(totalItems / ITEMS_PER_PAGE) || 1;
  if (currentPage > totalPages) currentPage = totalPages;
  if (currentPage < 1) currentPage = 1;

  wrap.style.display = totalPages > 1 ? 'flex' : 'none';
  $('btnPrevPage').disabled = (currentPage <= 1);
  $('btnNextPage').disabled = (currentPage >= totalPages);

  const numbersWrap = $('pageNumbers');
  numbersWrap.innerHTML = '';
  for (let i = 1; i <= totalPages; i++) {
    const btn = el('button', 'page-num' + (i === currentPage ? ' active' : ''), String(i));
    btn.onclick = () => {
      currentPage = i;
      render();
      window.scrollTo({top: $('shelf').offsetTop - 100, behavior: 'smooth'});
    };
    numbersWrap.appendChild(btn);
  }

  $('btnPrevPage').onclick = () => {
    if (currentPage > 1) {
      currentPage--;
      render();
      window.scrollTo({top: $('shelf').offsetTop - 100, behavior: 'smooth'});
    }
  };

  $('btnNextPage').onclick = () => {
    if (currentPage < totalPages) {
      currentPage++;
      render();
      window.scrollTo({top: $('shelf').offsetTop - 100, behavior: 'smooth'});
    }
  };
}

// -------------------------------------------------------------
// RENDER KATALOG & KARTU KOLEKSI
// -------------------------------------------------------------

function render() {
  const role = currentUser ? (currentUser.role || 'guest') : currentRole;
  const isStaff = (role === 'admin' || role === 'pustakawan' || role === 'librarian');
  const isAdmin = (role === 'admin');

  if (guestBrowseDisabled && !isStaff) {
    $('categories').replaceChildren(new Option('Semua kategori', ''));
    $('count').textContent = 'Akses katalog publik sedang dibatasi oleh Administrator.';
    updatePagination(0);
    const emptyBox = el('div', 'empty-box');
    emptyBox.append(el('p', '', 'Katalog publik sedang dalam mode akses terbatas. Silakan masuk melalui tombol Masuk Petugas untuk mengelola dan membaca koleksi.'));
    $('shelf').replaceChildren(emptyBox);
    return;
  }

  // Ambil daftar kategori hanya dari buku yang tampil (FUN-10)
  const selectedCat = $('categories').value;
  const visibleForCat = books.filter(b => {
    const st = (b.status || b.publication_status || 'published').toLowerCase();
    return isStaff || (st !== 'draft' && st !== 'archived');
  });
  const categoriesSet = new Set(visibleForCat.map(b => b.category).filter(Boolean));
  const allCategories = Array.from(categoriesSet).sort((a, b) => a.localeCompare(b, 'id'));
  $('categories').replaceChildren(new Option('Semua kategori', ''), ...allCategories.map(c => new Option(c, c)));
  $('categories').value = allCategories.includes(selectedCat) ? selectedCat : '';

  const q = $('search').value.trim().toLocaleLowerCase('id');
  const cat = $('categories').value;
  const sort = $('sortSelector').value;

  // Filter Koleksi
  let rows = visibleForCat.filter(b => {
    const matchQ = !q ||
      (b.title && b.title.toLocaleLowerCase('id').includes(q)) ||
      (b.creator && b.creator.toLocaleLowerCase('id').includes(q)) ||
      (b.isbn && b.isbn.toLocaleLowerCase('id').includes(q)) ||
      (b.subject && b.subject.toLocaleLowerCase('id').includes(q));

    const matchCat = !cat || b.category === cat;
    return matchQ && matchCat;
  });

  // Urutkan
  if (sort === 'title_asc') rows.sort((a, b) => (a.title || '').localeCompare(b.title || '', 'id'));
  else if (sort === 'title_desc') rows.sort((a, b) => (b.title || '').localeCompare(a.title || '', 'id'));
  else if (sort === 'year_desc') rows.sort((a, b) => (parseInt(b.publication_year) || 0) - (parseInt(a.publication_year) || 0));
  else rows.sort((a, b) => (b.added || 0) - (a.added || 0));

  // Pagination Handler & Indikator Jumlah Akurat (FUN-09)
  const totalPages = Math.ceil(rows.length / ITEMS_PER_PAGE) || 1;
  updatePagination(rows.length);
  const startIdx = (currentPage - 1) * ITEMS_PER_PAGE;
  const pageRows = rows.slice(startIdx, startIdx + ITEMS_PER_PAGE);

  if (rows.length === 0) {
    $('count').textContent = `${books.length} koleksi terdaftar · 0 cocok dengan filter`;
  } else {
    $('count').textContent = `${books.length} koleksi terdaftar · ${rows.length} hasil (menampilkan ${startIdx + 1}–${startIdx + pageRows.length} · Hal. ${currentPage}/${totalPages})`;
  }

  // Render Kartu Koleksi
  $('shelf').replaceChildren(...pageRows.map(b => {
    const card = el('article', 'card');

    // Sampul & Badge Status Tunggal yang Jujur (FUN-05)
    const wrap = el('div', 'card-cover-wrap');
    const img = el('img', 'cover');
    img.src = b.cover;
    img.alt = b.title;
    img.loading = 'lazy';

    const st = (b.status || b.publication_status || 'published').toLowerCase();
    let badgeText = 'Terbit (Publik)';
    let badgeCls = 'badge-access badge-public';
    if (st === 'draft') {
      badgeText = 'Draf (Internal)';
      badgeCls = 'badge-access badge-draft';
    } else if (st === 'archived') {
      badgeText = 'Arsip (Nonpublik)';
      badgeCls = 'badge-access badge-archived';
    }
    const badge = el('span', badgeCls, badgeText);
    wrap.append(img, badge);

    // Chips Metadata & Hak Unduh Terpisah (FUN-05)
    const chipsWrap = el('div', 'card-chips');
    const chipFmt = el('span', 'chip-tag chip-pdf', (b.format || 'PDF').toUpperCase());
    const chipLang = el('span', 'chip-tag chip-lang', (b.language || 'ID').toUpperCase());
    chipsWrap.append(chipFmt, chipLang);
    if (b.file_size) {
      const mb = (b.file_size / (1024 * 1024)).toFixed(1) + ' MB';
      const chipSize = el('span', 'chip-tag chip-size', mb);
      chipsWrap.append(chipSize);
    }
    const dlAllowed = (b.is_downloadable !== false);
    const chipDl = el('span', `chip-tag ${dlAllowed ? 'chip-dl-yes' : 'chip-dl-no'}`, dlAllowed ? 'Bisa Unduh' : 'Baca Saja');
    chipsWrap.append(chipDl);

    // Judul & Metadata
    const title = el('h3', 'card-title', b.title);
    const creator = el('div', 'card-creator', b.creator || 'Anonim');
    const meta = el('div', 'card-metadata', `${b.category || 'Umum'} · ${b.publication_year || '-'}`);

    // Baris Aksi Utama (Baca & Detail)
    const actions = el('div', 'card-actions');

    const readBtn = el('button', 'primary btn-icon-flex');
    readBtn.innerHTML = `${SVG_ICONS.book}<span>Baca</span>`;
    readBtn.onclick = () => openBook(b);

    const detailBtn = el('button', 'btn-secondary btn-icon-flex');
    detailBtn.innerHTML = `${SVG_ICONS.info}<span>Detail</span>`;
    detailBtn.onclick = () => openDetailModal(b);
    actions.append(readBtn, detailBtn);

    card.append(wrap, chipsWrap, title, creator, meta, actions);

    // Baris Aksi Staf Terpisah (UX-01, FUN-06)
    if (isStaff && !b.demo) {
      const staffActions = el('div', 'card-staff-actions');

      const editBtn = el('button', 'btn-subtle btn-icon-flex');
      editBtn.innerHTML = `${SVG_ICONS.edit}<span>Edit</span>`;
      editBtn.onclick = () => openEditModal(b);

      const coverBtn = el('button', 'btn-subtle btn-icon-flex');
      coverBtn.innerHTML = `${SVG_ICONS.image}<span>Sampul</span>`;
      coverBtn.onclick = () => openCoverModal(b);
      staffActions.append(editBtn, coverBtn);

      if (st === 'published') {
        const archiveBtn = el('button', 'btn-subtle btn-archive btn-icon-flex');
        archiveBtn.innerHTML = `${SVG_ICONS.archive}<span>Arsipkan</span>`;
        archiveBtn.title = 'Sembunyikan dari pembaca umum (Soft Delete)';
        archiveBtn.onclick = () => archiveBook(b);
        staffActions.append(archiveBtn);
      } else if (st === 'draft') {
        const reviewBtn = el('button', 'btn-subtle btn-restore btn-icon-flex');
        reviewBtn.innerHTML = `${SVG_ICONS.edit}<span>Tinjau &amp; Terbitkan</span>`;
        reviewBtn.title = 'Periksa metadata dan bukti hak publikasi sebelum diterbitkan';
        reviewBtn.onclick = () => openEditModal(b);
        staffActions.append(reviewBtn);
      } else {
        const restoreBtn = el('button', 'btn-subtle btn-restore btn-icon-flex');
        restoreBtn.innerHTML = `${SVG_ICONS.restore}<span>Pulihkan</span>`;
        restoreBtn.title = 'Pulihkan dokumen (memerlukan verifikasi hak untuk terbit)';
        restoreBtn.onclick = () => restoreBook(b);
        staffActions.append(restoreBtn);
      }

      if (isAdmin) {
        const delBtn = el('button', 'btn-subtle btn-icon-flex');
        delBtn.innerHTML = SVG_ICONS.trash;
        delBtn.title = 'Hapus Permanen Dokumen (Hanya Admin)';
        delBtn.setAttribute('aria-label', `Hapus permanen ${b.title}`);
        delBtn.style.color = '#8b3232';
        delBtn.onclick = () => removeBookHard(b);
        staffActions.append(delBtn);
      }

      card.appendChild(staffActions);
    }

    return card;
  }));

  if (!rows.length) {
    const emptyBox = el('div', 'empty-box');
    emptyBox.append(el('p', '', 'Tidak ada koleksi yang cocok dengan filter atau kata kunci pencarian.'));
    $('shelf').replaceChildren(emptyBox);
  }
}

// Search & Filter Events
$('search').oninput = () => { currentPage = 1; render(); };
$('searchBtn').onclick = () => { currentPage = 1; render(); $('search').focus(); };
$('categories').onchange = () => { currentPage = 1; render(); };
$('sortSelector').onchange = () => { currentPage = 1; render(); };
$('btnResetFilter').onclick = () => {
  $('search').value = '';
  $('categories').value = '';
  $('sortSelector').value = 'latest';
  currentPage = 1;
  render();
};

// -------------------------------------------------------------
// TOP NAVIGASI MODAL
// -------------------------------------------------------------

$('navCatalog').onclick = () => {
  $('navCatalog').classList.add('active');
  $('navInfo').classList.remove('active');
  $('navAdmin').classList.remove('active');
  $('navCurator').classList.remove('active');
  window.scrollTo({top: $('shelf').offsetTop - 80, behavior: 'smooth'});
};

$('navInfo').onclick = () => openManagedDialog($('infoModal'));
$('navAdmin').onclick = () => openAdminPanel();
$('navCurator').onclick = () => openCuratorModal();

// -------------------------------------------------------------
// MODAL DETAIL DOKUMEN & INTEGRASI WHATSAPP PENGADUAN
// -------------------------------------------------------------

function openDetailModal(b) {
  selectedBook = b;
  $('detailCover').src = b.cover;
  $('detailCover').alt = b.title;
  $('detailTitle').textContent = b.title;

  const stLower = (b.status || b.publication_status || 'published').toLowerCase();
  if (stLower === 'draft') {
    $('detailAccessBadge').textContent = 'Draf (Internal)';
    $('detailAccessBadge').className = 'badge-access badge-draft';
  } else if (stLower === 'archived') {
    $('detailAccessBadge').textContent = 'Arsip (Nonpublik)';
    $('detailAccessBadge').className = 'badge-access badge-archived';
  } else {
    $('detailAccessBadge').textContent = 'Terbit (Publik)';
    $('detailAccessBadge').className = 'badge-access badge-public';
  }

  // Tags
  $('detailTags').replaceChildren(
    el('span', 'meta-tag', b.category || 'Umum'),
    el('span', 'meta-tag', b.language === 'zh' ? 'Mandarin (zh)' : (b.language === 'en' ? 'Inggris (en)' : (b.language || 'Indonesia (id)'))),
    el('span', 'meta-tag', b.resource_type || 'E-book')
  );

  $('detailAbstract').textContent = b.abstract || 'Belum ada ringkasan abstrak untuk dokumen ini.';

  // Table Bibliografis
  $('metaColId').textContent = b.collection_id || ('LL-' + (b.id || '000000').slice(0, 8).toUpperCase());
  $('metaCreator').textContent = `${b.creator || 'Anonim'} (${b.contributor_role || 'Pengarang'})`;
  $('metaPublisher').textContent = b.publisher || '-';
  $('metaYear').textContent = `${b.publication_year || '-'} / ${b.edition || 'Edisi 1'}`;
  $('metaIsbn').textContent = b.isbn || '-';
  $('metaLang').textContent = b.language || 'id';
  $('metaFormat').textContent = `${b.format || 'PDF'} · ${(b.file_size ? (b.file_size / (1024 * 1024)).toFixed(1) + ' MB' : 'Dokumen Digital')}`;
  $('metaSubject').textContent = b.subject || b.category || '-';

  if ($('metaSourceUrl')) {
    const srcCell = $('metaSourceUrl');
    srcCell.replaceChildren();
    if (b.source_url && /^https?:\/\//i.test(b.source_url)) {
      const a = el('a', '', b.source_url);
      a.href = b.source_url;
      a.target = '_blank';
      a.rel = 'noopener noreferrer';
      srcCell.appendChild(a);
    } else {
      srcCell.textContent = '-';
    }
  }

  // Table Legalitas & Hak Cipta
  const stText = (b.status || b.publication_status || 'Published');
  $('metaLicense').textContent = b.license_type || 'Akses Terbuka';
  $('metaRightsHolder').textContent = b.rights_holder || 'Belum dicatat';
  $('metaAccessPolicy').textContent = b.access_policy || 'Public';
  $('metaPubStatus').textContent = stText;
  $('metaChecksum').textContent = b.checksum_sha256 || 'Belum tersedia';

  if ($('metaRightsEvidence')) {
    const ev = (b.rights_evidence || '').trim();
    if (!ev) {
      $('metaRightsEvidence').textContent = 'Belum diisi / belum diverifikasi';
    } else if (/^Internal Archival Record/i.test(ev)) {
      $('metaRightsEvidence').textContent = `${ev} (Catatan lama — menunggu verifikasi kurator)`;
    } else {
      $('metaRightsEvidence').textContent = ev;
    }
  }

  if ($('metaRightsVerified')) {
    const isVer = Boolean(b.rights_verified);
    $('metaRightsVerified').textContent = isVer
      ? `Terverifikasi Kurator${b.verified_by ? ' (' + b.verified_by + ')' : ''}`
      : 'Belum diverifikasi kurator';
  }

  // Buka Dokumen
  $('detailBtnRead').innerHTML = `${SVG_ICONS.book}<span>Buka Dokumen</span>`;
  $('detailBtnRead').onclick = () => {
    $('detailModal').close();
    openBook(b);
  };

  // Unduh Berkas melalui Endpoint Resmi download (FUN-04)
  const isDownloadable = (b.is_downloadable !== false);
  const role = currentUser ? currentUser.role : currentRole;
  const isStaff = (role === 'admin' || role === 'pustakawan' || role === 'librarian');
  const canDownload = isDownloadable || isStaff;

  $('detailBtnDownload').innerHTML = `${SVG_ICONS.archive}<span>Unduh PDF</span>`;
  $('detailBtnDownload').disabled = !canDownload;
  $('detailBtnDownload').title = canDownload ? 'Unduh salinan PDF melalui endpoint resmi' : 'Pengunduhan dinonaktifkan oleh kurator sesuai lisensi';
  $('detailBtnDownload').onclick = () => {
    if (!canDownload) return;
    const a = document.createElement('a');
    a.href = `api.php?a=download&id=${encodeURIComponent(b.id)}`;
    a.download = (b.title || 'dokumen').replace(/[^a-zA-Z0-9_-]/g, '_') + '.pdf';
    a.click();
  };

  // Permohonan Takedown Konten / Hak Cipta
  if ($('detailBtnTakedown')) {
    $('detailBtnTakedown').onclick = () => {
      $('detailModal').close();
      openWhatsAppComplaintModal(b.title + ' (' + (b.collection_id || b.id) + ')', 'Klaim Hak Cipta / Permohonan Takedown Konten (UU 28/2014)');
    };
  }

  // Laporkan via WhatsApp
  $('detailBtnWaReport').onclick = () => {
    $('detailModal').close();
    openWhatsAppComplaintModal(b.title + ' (' + (b.collection_id || b.id) + ')');
  };

  openManagedDialog($('detailModal'));
}
$('detailModal').querySelector('[data-close]').onclick = () => $('detailModal').close();

// -------------------------------------------------------------
// FORM TAMBAH & EDIT KOLEKSI (Pustakawan & Admin)
// -------------------------------------------------------------

function updateCategoryOptions(selectedVal = '') {
  const sel = $('selectCategory');
  if (!sel) return;
  const defaults = Array.isArray(systemConfig.default_categories) ? systemConfig.default_categories : ['Teknologi Informasi'];
  const categoriesSet = new Set([...defaults, ...books.map(b => b.category).filter(Boolean)]);
  const allCats = Array.from(categoriesSet).sort((a, b) => a.localeCompare(b, 'id'));

  sel.replaceChildren(
    new Option('-- Pilih Kategori --', ''),
    ...allCats.map(c => new Option(c, c)),
    new Option('+ Tambah Kategori Baru...', '__NEW__')
  );

  if (selectedVal && allCats.includes(selectedVal)) {
    sel.value = selectedVal;
    $('newCategoryWrapper').style.display = 'none';
    $('inputCategory').value = selectedVal;
    $('inputNewCategory').value = '';
  } else if (selectedVal) {
    sel.value = '__NEW__';
    $('newCategoryWrapper').style.display = 'block';
    $('inputNewCategory').value = selectedVal;
    $('inputCategory').value = selectedVal;
  } else {
    sel.value = allCats[0] || '';
    $('newCategoryWrapper').style.display = 'none';
    $('inputCategory').value = sel.value;
    $('inputNewCategory').value = '';
  }
}

$('selectCategory').onchange = () => {
  if ($('selectCategory').value === '__NEW__') {
    $('newCategoryWrapper').style.display = 'block';
    $('inputNewCategory').value = '';
    $('inputNewCategory').focus();
    $('inputCategory').value = '';
  } else {
    $('newCategoryWrapper').style.display = 'none';
    $('inputCategory').value = $('selectCategory').value;
  }
};

$('inputNewCategory').oninput = () => {
  $('inputCategory').value = $('inputNewCategory').value.trim();
};

$('add').onclick = () => {
  if (!token) {
    $('status').textContent = 'Aktifkan sesi login terlebih dahulu untuk menyimpan dokumen.';
    return;
  }
  editingBookId = null;
  editingExpectedUpdated = null;
  allowDuplicateNext = false;
  $('formModalTitle').textContent = 'Tambah Koleksi Baru (Pustakawan/Admin)';
  $('inputPdfFile').required = true;
  $('form').reset();
  const defCat = (systemConfig.default_categories && systemConfig.default_categories[0]) || 'Teknologi Informasi';
  updateCategoryOptions(defCat);
  $('inputPubStatus').value = 'draft'; // Default Draft sampai kurator memverifikasi hak terbit (FUN-06)
  $('inputDownloadable').checked = Boolean(systemConfig.default_downloadable); // Ikuti setelan sistem (FUN-02)
  if ($('inputRightsHolder')) $('inputRightsHolder').value = '';
  if ($('inputRightsEvidence')) $('inputRightsEvidence').value = '';
  if ($('inputSourceUrl')) $('inputSourceUrl').value = '';
  if ($('inputRightsVerified')) $('inputRightsVerified').checked = false;
  $('uploadMsg').style.color = '#333';
  $('uploadMsg').textContent = '';
  openManagedDialog($('upload'));
};

function openEditModal(b) {
  editingBookId = b.id;
  editingExpectedUpdated = b.updated || 0;
  allowDuplicateNext = false;
  $('formModalTitle').textContent = 'Edit & Kurasi Metadata Koleksi';
  $('inputPdfFile').required = false;
  $('form').reset();
  $('inputTitle').value = b.title || '';
  $('inputCreator').value = b.creator || '';
  $('inputPublisher').value = b.publisher || '';
  $('inputYear').value = b.publication_year || '';
  $('inputLanguage').value = b.language || 'id';
  $('inputIsbn').value = b.isbn || '';
  if ($('inputSourceUrl')) $('inputSourceUrl').value = b.source_url || '';
  updateCategoryOptions(b.category || 'Teknologi Informasi');
  $('inputSubject').value = b.subject || '';
  $('inputAbstract').value = b.abstract || '';
  $('inputLicense').value = b.license_type || 'Akses Terbuka (Open Access)';
  $('inputAccessPolicy').value = b.access_policy || 'Public (Bebas Baca & Unduh)';
  if ($('inputRightsHolder')) $('inputRightsHolder').value = b.rights_holder || '';
  if ($('inputRightsEvidence')) $('inputRightsEvidence').value = /^Internal Archival Record/i.test(b.rights_evidence || '') ? '' : (b.rights_evidence || '');
  if ($('inputRightsVerified')) $('inputRightsVerified').checked = Boolean(b.rights_verified);
  $('inputPubStatus').value = (b.status || b.publication_status || 'draft').toLowerCase();
  $('inputDownloadable').checked = (b.is_downloadable !== false);
  $('uploadMsg').style.color = '#333';
  $('uploadMsg').textContent = '';
  openManagedDialog($('upload'));
}
$('upload').querySelector('[data-close]').onclick = () => $('upload').close();

$('form').onsubmit = async e => {
  e.preventDefault();
  if ($('save').disabled) return;

  let finalCat = $('selectCategory').value;
  if (finalCat === '__NEW__') {
    finalCat = $('inputNewCategory').value.trim();
    if (!finalCat) {
      $('uploadMsg').style.color = '#a32b2b';
      $('uploadMsg').textContent = 'Mohon ketik nama kategori baru.';
      $('inputNewCategory').focus();
      return;
    }
  }
  if (!finalCat) {
    $('uploadMsg').style.color = '#a32b2b';
    $('uploadMsg').textContent = 'Pilih atau ketik kategori dokumen.';
    return;
  }

  const targetStatus = $('inputPubStatus').value;
  const rHolder = ($('inputRightsHolder')?.value || '').trim();
  const rEv = ($('inputRightsEvidence')?.value || '').trim();
  const rVer = Boolean($('inputRightsVerified')?.checked);
  if (targetStatus === 'published') {
    if (!rHolder || rHolder === '-' || rEv.length < 5 || !rVer) {
      $('uploadMsg').style.color = '#a32b2b';
      $('uploadMsg').textContent = 'Untuk menerbitkan (Published), isi Pemegang Hak, Bukti Izin Publikasi (min 5 karakter), dan centang verifikasi kurator.';
      return;
    }
  }

  const data = new FormData($('form'));
  data.set('category', finalCat);
  data.set('is_downloadable', $('inputDownloadable').checked ? '1' : '0');
  data.set('rights_verified', rVer ? '1' : '0');
  if (editingBookId && editingExpectedUpdated !== null) {
    data.set('expected_updated', String(editingExpectedUpdated));
  }
  if (allowDuplicateNext) {
    data.set('allow_duplicate', '1');
  }

  if (!editingBookId) {
    const file = data.get('pdf');
    if (!file || !file.size) {
      $('uploadMsg').style.color = '#a32b2b';
      $('uploadMsg').textContent = 'Pilih file dokumen PDF terlebih dahulu.';
      return;
    }
    const maxMb = systemConfig.effective_max_upload_mb || systemConfig.max_upload_size_mb || 10;
    if (file.size > maxMb * 1024 * 1024) {
      $('uploadMsg').style.color = '#a32b2b';
      $('uploadMsg').textContent = `Ukuran berkas (${(file.size / (1024 * 1024)).toFixed(1)} MB) melampaui batas maksimal server (${maxMb} MB).`;
      return;
    }
  }

  $('save').disabled = true;
  $('uploadMsg').style.color = '#333';

  try {
    if (editingBookId) {
      $('uploadMsg').textContent = 'Memperbarui metadata dokumen…';
      await api('edit&id=' + encodeURIComponent(editingBookId), data);
      $('upload').close();
      await refresh();
    } else {
      const file = data.get('pdf');
      $('uploadMsg').textContent = 'Memeriksa PDF, mengekstrak sampul, dan menghitung SHA-256…';
      const task = loadPdf({data: await file.arrayBuffer()});
      const pdf = await task.promise;
      const cover = await pageImage(pdf, 1, 480);
      const blob = await new Promise(resolve => cover.toBlob(resolve, 'image/jpeg', .85));
      if (!blob) throw Error('Gagal merender sampul halaman pertama.');
      data.set('cover', blob, 'cover.jpg');

      await api('add', data);
      allowDuplicateNext = false;
      $('upload').close();
      $('search').value = '';
      await refresh();
    }
  } catch (err) {
    if (err.status === 409 && err.data?.duplicate) {
      if (confirm(err.message + '\n\nApakah Anda yakin tetap ingin menyimpan sebagai koleksi terpisah?')) {
        allowDuplicateNext = true;
        $('save').disabled = false;
        $('form').requestSubmit();
        return;
      }
    }
    $('uploadMsg').style.color = '#a32b2b';
    $('uploadMsg').textContent = err.name === 'PasswordException' ? 'PDF terkunci kata sandi.' : err.message;
  } finally {
    $('save').disabled = false;
  }
};

// Pengarsipan Konten (Soft Delete)
async function archiveBook(b) {
  if (!confirm(`Arsipkan dokumen “${b.title}”? Dokumen akan disembunyikan dari katalog umum tanpa menghapus berkas.`)) return;
  try {
    const res = await api('archive&id=' + encodeURIComponent(b.id), new FormData());
    alert(res.message || 'Dokumen berhasil diarsipkan.');
    await refresh();
  } catch (err) {
    alert('Gagal mengarsipkan: ' + err.message);
  }
}

// Pemulihan Konten dari Arsip
async function restoreBook(b) {
  if (!confirm(`Pulihkan dokumen “${b.title}” kembali ke katalog umum?`)) return;
  try {
    const res = await api('restore&id=' + encodeURIComponent(b.id), new FormData());
    alert(res.message || 'Dokumen berhasil dipulihkan.');
    await refresh();
  } catch (err) {
    alert('Gagal memulihkan dokumen: ' + err.message);
  }
}

// Hapus Permanen (Hard Delete) — HANYA ADMIN SESUAI KEBIJAKAN
async function removeBookHard(b) {
  if (!confirm(`[PERINGATAN ADMIN] Hapus permanen dokumen “${b.title}” beserta seluruh file fisiknya dari server? Tindakan ini tidak dapat dibatalkan!`)) return;
  try {
    await api('delete&id=' + encodeURIComponent(b.id), new FormData());
    await refresh();
  } catch (e) {
    alert('Gagal menghapus: ' + e.message);
  }
}

// Cadangan Data — arahkan ke panel Backup & Kesehatan agar terlihat cakupan lengkap
$('btnBackup').onclick = () => {
  const role = currentUser ? currentUser.role : currentRole;
  if (role === 'admin') {
    openAdminPanel();
    switchAdminTab('tabBackupMgmt', 'panelBackupMgmt');
    loadSystemHealth();
  } else {
    openCuratorModal();
    switchCuratorTab('tabCuratorBackup', 'panelCuratorBackup');
  }
};

// -------------------------------------------------------------
// PANEL ADMINISTRATOR (HANYA ADMIN)
// -------------------------------------------------------------

$('adminModal').querySelector('[data-close]').onclick = () => $('adminModal').close();

async function openAdminPanel() {
  openManagedDialog($('adminModal'));
  updateAdminKPIs();
  loadComplaintsAdmin();
}

function updateAdminKPIs() {
  const total = books.length;
  const publishedCount = books.filter(b => (b.status || b.publication_status || 'published').toLowerCase() === 'published').length;
  $('kpiTotalBooks').textContent = total;
  $('kpiOpenAccess').textContent = publishedCount;
  $('kpiRestricted').textContent = total - publishedCount;
}

// Admin Tabs Navigation
function switchAdminTab(activeTab, activePanel) {
  ['tabUserReports', 'tabUserMgmt', 'tabConfigMgmt', 'tabArchiveMgmt', 'tabAuditLogs', 'tabBackupMgmt'].forEach(t => $(t).classList.remove('active'));
  ['panelUserReports', 'panelUserMgmt', 'panelConfigMgmt', 'panelArchiveMgmt', 'panelAuditLogs', 'panelBackupMgmt'].forEach(p => $(p).style.display = 'none');
  $(activeTab).classList.add('active');
  $(activePanel).style.display = 'block';
}

$('tabUserReports').onclick = () => { switchAdminTab('tabUserReports', 'panelUserReports'); loadComplaintsAdmin(); };
$('tabUserMgmt').onclick = () => { switchAdminTab('tabUserMgmt', 'panelUserMgmt'); loadUserManagement(); };
$('tabConfigMgmt').onclick = () => { switchAdminTab('tabConfigMgmt', 'panelConfigMgmt'); loadSystemConfig(); };
$('tabArchiveMgmt').onclick = () => { switchAdminTab('tabArchiveMgmt', 'panelArchiveMgmt'); loadArchivedBooksAdmin(); };
$('tabAuditLogs').onclick = () => { switchAdminTab('tabAuditLogs', 'panelAuditLogs'); loadAuditLogs(); };
$('tabBackupMgmt').onclick = () => { switchAdminTab('tabBackupMgmt', 'panelBackupMgmt'); loadSystemHealth(); };
$('btnAdminExport').onclick = () => window.open('api.php?a=backup', '_blank');
if ($('btnAdminExportFull')) {
  $('btnAdminExportFull').onclick = () => window.open('api.php?a=backup_full', '_blank');
}
if ($('btnExportAuditLogs')) {
  $('btnExportAuditLogs').onclick = () => window.open('api.php?a=audit_logs&export=1', '_blank');
}

async function runIntegrityCheck(boxId, btnId) {
  const box = $(boxId);
  const btn = $(btnId);
  if (!box) return;
  if (btn) btn.disabled = true;
  box.style.display = 'block';
  box.textContent = 'Memeriksa checksum SHA-256 setiap koleksi…';
  try {
    const res = await api('verify_integrity');
    const summary = el('p', '');
    summary.style.margin = '0 0 8px';
    summary.innerHTML = '';
    const strong = el('strong', '', `Hasil Audit Integritas (${res.checked_at}): `);
    summary.append(strong, document.createTextNode(`${res.healthy} berkas sehat, ${res.issues_count} bermasalah dari ${res.total} koleksi.`));
    box.replaceChildren(summary);

    for (const item of (res.items || [])) {
      const row = el('div', '');
      row.style.cssText = 'padding:5px 0;border-top:1px solid #e6dfd1;font-size:12.5px;';
      const pdfOk = item.pdf_integrity === 'ok';
      const statusLabel = pdfOk ? 'SHA-256 COCOK' : `MASALAH: ${item.pdf_integrity.toUpperCase()}`;
      const rLabel = item.rights_verified ? 'Hak Terverifikasi' : 'Hak Belum Terverifikasi';
      row.textContent = `[${statusLabel}] ${item.title} (${item.collection_id}) — Sampul: ${item.has_cover ? 'Ada' : 'Hilang'} · ${rLabel}`;
      if (!pdfOk) row.style.color = '#9b2226';
      box.appendChild(row);
    }
  } catch (err) {
    box.textContent = 'Gagal memeriksa integritas: ' + err.message;
  } finally {
    if (btn) btn.disabled = false;
  }
}

if ($('btnAdminCheckIntegrity')) {
  $('btnAdminCheckIntegrity').onclick = () => runIntegrityCheck('integrityResultBox', 'btnAdminCheckIntegrity');
}

async function loadSystemHealth() {
  const box = $('healthSummaryBox');
  if (!box) return;
  box.replaceChildren(el('p', '', 'Memeriksa status layanan…'));
  try {
    const res = await api('health');
    const lim = res.upload_limits || {};
    const items = [
      ['Versi PHP Server', res.php_version || '-'],
      ['Izin Tulis Koleksi', res.data_writable ? 'Tersedia (OK)' : 'Gagal / Read-Only'],
      ['Batas Unggah Efektif', `${lim.effective_max_upload_mb || 10} MB (PHP up: ${lim.php_upload_max_mb}M)`],
      ['Ekstensi ZIP / Fileinfo / GD', `${res.extensions?.zip ? 'ZIP' : '-'} · ${res.extensions?.finfo ? 'finfo' : '-'} · ${res.extensions?.gd ? 'GD' : '-'}`],
      ['Sisa Ruang Disk', res.disk_free_mb !== null ? `${res.disk_free_mb} MB` : 'Tidak tersedia'],
      ['Tiket Aduan Aktif / Bulan Audit', `${res.open_reports ?? 0} tiket · ${res.audit_months ?? 0} bln log`],
    ];
    box.replaceChildren(...items.map(([label, val]) => {
      const card = el('div', 'health-item');
      card.append(el('span', '', label), el('strong', '', String(val)));
      return card;
    }));
  } catch (err) {
    box.replaceChildren(el('p', '', 'Gagal memuat diagnostik: ' + err.message));
  }
}

async function submitZipRestore(isDryRun) {
  const file = $('restoreZipFile')?.files[0];
  if (!file) {
    $('restoreBackupMsg').style.color = '#a32b2b';
    $('restoreBackupMsg').textContent = 'Pilih berkas arsip cadangan (.zip) terlebih dahulu.';
    return;
  }
  if (!isDryRun) {
    if (!confirm('PERINGATAN: Pemulihan akan menggantikan koleksi yang cocok dalam arsip ZIP dengan salinan backup (disertai validasi SHA-256 & rollback otomatis bila gagal). Lanjutkan?')) {
      return;
    }
  }
  $('btnSubmitRestore').disabled = true;
  if ($('btnValidateRestoreZip')) $('btnValidateRestoreZip').disabled = true;
  $('restoreBackupMsg').style.color = '#333';
  $('restoreBackupMsg').textContent = isDryRun ? 'Menjalankan uji validasi arsip ZIP (dry-run)…' : 'Memverifikasi & memulihkan arsip ZIP…';
  try {
    const fd = new FormData();
    fd.set('backup_zip', file);
    if (isDryRun) fd.set('dry_run', '1');
    const res = await api('backup_restore_full', fd);
    $('restoreBackupMsg').style.color = '#15803d';
    $('restoreBackupMsg').textContent = res.message || 'Operasi berhasil!';
    if (!isDryRun) {
      $('restoreZipFile').value = '';
      await refresh();
    }
  } catch (err) {
    $('restoreBackupMsg').style.color = '#a32b2b';
    $('restoreBackupMsg').textContent = err.message;
  } finally {
    $('btnSubmitRestore').disabled = false;
    if ($('btnValidateRestoreZip')) $('btnValidateRestoreZip').disabled = false;
  }
}

if ($('btnValidateRestoreZip')) {
  $('btnValidateRestoreZip').onclick = () => submitZipRestore(true);
}
if ($('restoreBackupForm')) {
  $('restoreBackupForm').onsubmit = e => {
    e.preventDefault();
    submitZipRestore(false);
  };
}

// Tab 1: Manajemen Laporan & Pengaduan (Rekomendasi Klien Point 6 & 7)
let cachedComplaints = [];

async function loadComplaintsAdmin() {
  try {
    const res = await api('complaints_list');
    cachedComplaints = res.complaints || [];
    $('kpiReports').textContent = cachedComplaints.length;
    renderComplaintsTable();
  } catch (err) {
    const tbody = $('reportTableBody');
    tbody.replaceChildren();
    const tr = el('tr');
    const td = el('td', '', 'Gagal memuat laporan: ' + err.message);
    td.colSpan = 8;
    tr.appendChild(td);
    tbody.appendChild(tr);
  }
}

function renderComplaintsTable() {
  const tbody = $('reportTableBody');
  tbody.replaceChildren();
  const filter = $('filterComplaintStatus').value;

  const filtered = cachedComplaints.filter(c => !filter || c.status === filter);

  if (!filtered.length) {
    const tr = el('tr');
    const td = el('td', '', 'Belum ada laporan pengaduan yang terdaftar.');
    td.colSpan = 8;
    tr.appendChild(td);
    tbody.appendChild(tr);
    return;
  }

  for (const c of filtered) {
    const tr = el('tr');

    const idCell = el('td', '', c.id || '-');
    idCell.style.fontWeight = 'bold';

    const tsCell = el('td', '', c.timestamp ? c.timestamp.split(' ')[0] : '-');
    tsCell.style.whiteSpace = 'nowrap';

    const typeCell = el('td', '', c.reporter_type || 'Pembaca');
    typeCell.style.fontWeight = '600';

    const catCell = el('td');
    catCell.appendChild(el('span', 'meta-tag', c.category || '-'));

    const bookCell = el('td', '', c.book_title || '-');
    const msgCell = el('td', '', c.message || '-');

    // Status Badge
    const stCell = el('td');
    const stClass = (c.status || 'Menunggu').toLowerCase();
    const stBadge = el('span', `badge-complaint badge-complaint-${stClass}`, c.status || 'Menunggu');
    stCell.appendChild(stBadge);

    // Tindakan Admin (Ubah Status)
    const actCell = el('td');
    const selectStatus = el('select');
    selectStatus.style.cssText = 'font-size:12px;padding:3px 6px;border-radius:4px;';
    ['Menunggu', 'Diproses', 'Selesai'].forEach(s => {
      const opt = new Option(s, s);
      if (s === c.status) opt.selected = true;
      selectStatus.appendChild(opt);
    });

    selectStatus.onchange = async () => {
      const newSt = selectStatus.value;
      const fd = new FormData();
      fd.set('id', c.id);
      fd.set('status', newSt);
      try {
        await api('complaint_update_status', fd);
        c.status = newSt;
        renderComplaintsTable();
      } catch (err) {
        alert('Gagal memperbarui status: ' + err.message);
      }
    };

    actCell.appendChild(selectStatus);
    tr.append(idCell, tsCell, typeCell, catCell, bookCell, msgCell, stCell, actCell);
    tbody.appendChild(tr);
  }
}

$('filterComplaintStatus').onchange = renderComplaintsTable;

$('btnOpenAddComplaint').onclick = () => {
  $('complaintFormBox').style.display = 'block';
  $('adminComplaintForm').reset();
  $('compFormMsg').textContent = '';
};

$('btnCancelComplaint').onclick = () => {
  $('complaintFormBox').style.display = 'none';
};

$('adminComplaintForm').onsubmit = async e => {
  e.preventDefault();
  $('compFormMsg').style.color = '#333';
  $('compFormMsg').textContent = 'Menyimpan catatan laporan…';
  const fd = new FormData($('adminComplaintForm'));
  try {
    await api('complaint_add', fd);
    $('compFormMsg').style.color = '#15803d';
    $('compFormMsg').textContent = 'Laporan berhasil disimpan!';
    setTimeout(() => {
      $('complaintFormBox').style.display = 'none';
      loadComplaintsAdmin();
    }, 700);
  } catch (err) {
    $('compFormMsg').style.color = '#a32b2b';
    $('compFormMsg').textContent = err.message;
  }
};

// Tab 2: Manajemen Pengguna Staf
async function loadUserManagement() {
  const tbody = $('userTableBody');
  tbody.replaceChildren();
  try {
    const res = await api('users_list');
    const users = res.users || [];
    if (!users.length) {
      const tr = el('tr');
      const td = el('td', '', 'Tidak ada pengguna staf.');
      td.colSpan = 6;
      tr.appendChild(td);
      tbody.appendChild(tr);
      return;
    }
    for (const u of users) {
      const tr = el('tr');
      const uCell = el('td', '', u.username);
      const nameCell = el('td', '', u.name);
      const mailCell = el('td', '', u.email || '-');
      
      const roleCell = el('td');
      const roleSpan = el('span', `badge-role badge-role-${u.role}`, u.role.toUpperCase());
      roleCell.appendChild(roleSpan);

      const stCell = el('td');
      const isAct = (u.status_aktif === 'active');
      const stSpan = el('span', isAct ? 'badge-status-published' : 'badge-status-archived', isAct ? 'Aktif' : 'Nonaktif');
      stSpan.style.cssText = 'padding:2px 6px;border-radius:4px;font-size:11px;font-weight:600;display:inline-block;';
      stCell.appendChild(stSpan);

      const actCell = el('td');
      const editBtn = el('button', 'btn-subtle-sm btn-icon-flex'); editBtn.innerHTML = SVG_ICONS.edit;
      editBtn.title = 'Edit Staf';
      editBtn.onclick = () => openUserEditForm(u);

      const toggleBtn = el('button', 'btn-subtle-sm', isAct ? 'Nonaktifkan' : 'Aktifkan');
      toggleBtn.onclick = async () => {
        const fd = new FormData();
        fd.set('username', u.username);
        try {
          await api('user_toggle_status', fd);
          loadUserManagement();
        } catch (err) { alert(err.message); }
      };

      const delBtn = el('button', 'btn-subtle-sm btn-icon-flex'); delBtn.innerHTML = SVG_ICONS.trash;
      delBtn.title = 'Hapus Staf';
      delBtn.style.color = '#8b3232';
      delBtn.onclick = async () => {
        if (!confirm(`Hapus akun staf “${u.username}”?`)) return;
        const fd = new FormData();
        fd.set('username', u.username);
        try {
          await api('user_delete', fd);
          loadUserManagement();
        } catch (err) { alert(err.message); }
      };

      actCell.append(editBtn, document.createTextNode(' '), toggleBtn, document.createTextNode(' '), delBtn);
      tr.append(uCell, nameCell, mailCell, roleCell, stCell, actCell);
      tbody.appendChild(tr);
    }
  } catch (err) {
    const tr = el('tr');
    const td = el('td', '', 'Gagal memuat pengguna: ' + err.message);
    td.colSpan = 6;
    tr.appendChild(td);
    tbody.appendChild(tr);
  }
}

$('btnOpenAddUser').onclick = () => {
  $('userFormTitle').textContent = 'Tambah Akun Staf Baru';
  $('userFormIsEdit').value = '0';
  $('userFormUsername').disabled = false;
  $('adminUserForm').reset();
  $('userFormMsg').textContent = '';
  $('pwdHint').textContent = '(wajib, min 6 karakter)';
  $('userFormPassword').required = true;
  $('userFormBox').style.display = 'block';
};

$('btnCancelUser').onclick = () => {
  $('userFormBox').style.display = 'none';
};

function openUserEditForm(u) {
  $('userFormTitle').textContent = `Edit Staf: ${u.username}`;
  $('userFormIsEdit').value = '1';
  $('userFormUsername').value = u.username;
  $('userFormUsername').disabled = true;
  $('userFormName').value = u.name;
  $('userFormEmail').value = u.email || '';
  $('userFormRole').value = u.role;
  $('userFormStatus').value = u.status_aktif || 'active';
  $('userFormPassword').value = '';
  $('userFormPassword').required = false;
  $('pwdHint').textContent = '(kosongkan jika tidak diubah)';
  $('userFormMsg').textContent = '';
  $('userFormBox').style.display = 'block';
}

$('adminUserForm').onsubmit = async e => {
  e.preventDefault();
  $('userFormMsg').style.color = '#333';
  $('userFormMsg').textContent = 'Menyimpan data staf…';
  const fd = new FormData($('adminUserForm'));
  if ($('userFormIsEdit').value === '1') {
    fd.set('username', $('userFormUsername').value);
  }
  try {
    await api('user_save', fd);
    $('userFormMsg').style.color = '#15803d';
    $('userFormMsg').textContent = 'Akun staf berhasil disimpan!';
    setTimeout(() => {
      $('userFormBox').style.display = 'none';
      loadUserManagement();
    }, 800);
  } catch (err) {
    $('userFormMsg').style.color = '#a32b2b';
    $('userFormMsg').textContent = err.message;
  }
};

// Tab 3: Konfigurasi Sistem
async function loadSystemConfig() {
  try {
    const res = await api('config_get');
    const c = res.config || {};
    const lim = res.limits || {};
    $('cfgSystemName').value = c.system_name || 'LembarLoka Perpustakaan Digital';
    $('cfgWhatsapp').value = c.whatsapp_number || systemConfig.whatsapp_number || '6285794766692';
    $('cfgMaxUpload').value = c.max_upload_size_mb || 10;
    $('cfgAllowGuest').checked = (c.allow_guest_browse !== false);
    $('cfgDefaultDownload').checked = (c.default_downloadable !== false);
    if ($('cfgUploadLimitNote') && lim.effective_max_upload_mb) {
      $('cfgUploadLimitNote').textContent = `Batas efektif server saat ini: ${lim.effective_max_upload_mb} MB (PHP upload_max_filesize: ${lim.php_upload_max_mb} MB, post_max_size: ${lim.php_post_max_mb} MB). Hosting gratis umumnya membatasi berkas tunggal ≤ 10 MB.`;
    }
  } catch {}
}

$('configForm').onsubmit = async e => {
  e.preventDefault();
  $('configMsg').style.color = '#333';
  $('configMsg').textContent = 'Menyimpan konfigurasi…';
  const fd = new FormData($('configForm'));
  fd.set('allow_guest_browse', $('cfgAllowGuest').checked ? '1' : '0');
  fd.set('default_downloadable', $('cfgDefaultDownload').checked ? '1' : '0');
  try {
    const res = await api('config_save', fd);
    applySystemConfig(res.public_config || res.config);
    $('configMsg').style.color = '#15803d';
    $('configMsg').textContent = 'Konfigurasi sistem berhasil disimpan dan diterapkan!';
    await refresh();
  } catch (err) {
    $('configMsg').style.color = '#a32b2b';
    $('configMsg').textContent = err.message;
  }
};

// Tab 4: Arsip Dokumen Admin
function loadArchivedBooksAdmin() {
  const tbody = $('archiveTableBody');
  tbody.replaceChildren();
  const archived = books.filter(b => {
    const st = (b.status || b.publication_status || '').toLowerCase();
    return st === 'archived' || st === 'draft';
  });
  if (!archived.length) {
    const tr = el('tr');
    const td = el('td', '', 'Tidak ada dokumen dalam arsip atau draf.');
    td.colSpan = 5;
    tr.appendChild(td);
    tbody.appendChild(tr);
    return;
  }
  for (const b of archived) {
    const tr = el('tr');
    const st = (b.status || b.publication_status || 'draft').toLowerCase();
    const tCell = el('td', '', b.title);
    const cCell = el('td', '', b.creator || '-');
    const catCell = el('td', '', b.category || '-');
    const stCell = el('td', '', st.toUpperCase());

    const actCell = el('td');
    if (st === 'draft') {
      const reviewBtn = el('button', 'btn-subtle-sm btn-restore btn-icon-flex');
      reviewBtn.innerHTML = `${SVG_ICONS.edit}<span>Tinjau</span>`;
      reviewBtn.onclick = () => {
        $('adminModal').close();
        openEditModal(b);
      };
      actCell.append(reviewBtn, document.createTextNode(' '));
    } else {
      const restBtn = el('button', 'btn-subtle-sm btn-restore btn-icon-flex');
      restBtn.innerHTML = `${SVG_ICONS.restore}<span>Pulihkan</span>`;
      restBtn.onclick = async () => {
        await restoreBook(b);
        loadArchivedBooksAdmin();
      };
      actCell.append(restBtn, document.createTextNode(' '));
    }

    const delBtn = el('button', 'btn-subtle-sm btn-icon-flex');
    delBtn.innerHTML = `${SVG_ICONS.trash}<span>Hapus Permanen</span>`;
    delBtn.style.color = '#8b3232';
    delBtn.onclick = async () => {
      await removeBookHard(b);
      loadArchivedBooksAdmin();
    };

    actCell.append(delBtn);
    tr.append(tCell, cCell, catCell, stCell, actCell);
    tbody.appendChild(tr);
  }
}

// Tab 5: Audit Logs Viewer (Append-Only 12 Bulan)
async function loadAuditLogs() {
  try {
    const res = await api('audit_logs');
    const logs = res.logs || [];
    if ($('auditRetentionInfo')) {
      $('auditRetentionInfo').textContent = `Penyimpanan append-only (${res.total_entries || logs.length} entri · retensi ${res.retention_months || 12} bulan).`;
    }
    const tbody = $('auditTableBody');
    tbody.replaceChildren();
    if (!logs.length) {
      const tr = el('tr');
      const td = el('td', '', 'Belum ada catatan aktivitas audit.');
      td.colSpan = 5;
      tr.appendChild(td);
      tbody.appendChild(tr);
      return;
    }
    for (const l of logs) {
      const tr = el('tr');
      const cells = [
        { text: l.timestamp || '', style: 'white-space:nowrap' },
        { text: `${l.actor || 'Admin'}${l.role ? ' [' + l.role + ']' : ''}`, bold: true },
        { text: `${l.action || ''} (${l.result || 'success'})`, code: true },
        { text: l.detail || '' },
        { text: l.ip || '-', small: true }
      ];
      for (const c of cells) {
        const td = el('td');
        if (c.style) td.setAttribute('style', c.style);
        if (c.bold) {
          const strong = el('strong', '', c.text);
          td.appendChild(strong);
        } else if (c.code) {
          const code = el('code', '', c.text);
          td.appendChild(code);
        } else if (c.small) {
          const small = el('small', '', c.text);
          td.appendChild(small);
        } else {
          td.textContent = c.text;
        }
        tr.appendChild(td);
      }
      tbody.appendChild(tr);
    }
  } catch (e) {
    const tbody = $('auditTableBody');
    tbody.replaceChildren();
    const tr = el('tr');
    const td = el('td', '', 'Gagal memuat log: ' + e.message);
    td.colSpan = 5;
    tr.appendChild(td);
    tbody.appendChild(tr);
  }
}

// -------------------------------------------------------------
// DASBOR PUSTAKAWAN (Khusus Pustakawan)
// -------------------------------------------------------------

$('curatorModal').querySelector('[data-close]').onclick = () => $('curatorModal').close();

async function openCuratorModal() {
  openManagedDialog($('curatorModal'));
  loadCuratorStats();
}

function switchCuratorTab(activeTab, activePanel) {
  ['tabCuratorStats', 'tabCuratorArchive', 'tabCuratorReports', 'tabCuratorLaporAdmin', 'tabCuratorBackup'].forEach(t => $(t).classList.remove('active'));
  ['panelCuratorStats', 'panelCuratorArchive', 'panelCuratorReports', 'panelCuratorLaporAdmin', 'panelCuratorBackup'].forEach(p => $(p).style.display = 'none');
  $(activeTab).classList.add('active');
  $(activePanel).style.display = 'block';
}

$('tabCuratorStats').onclick = () => { switchCuratorTab('tabCuratorStats', 'panelCuratorStats'); loadCuratorStats(); };
$('tabCuratorArchive').onclick = () => { switchCuratorTab('tabCuratorArchive', 'panelCuratorArchive'); loadCuratorArchive(); };
$('tabCuratorReports').onclick = () => { switchCuratorTab('tabCuratorReports', 'panelCuratorReports'); loadCuratorReports(); };
$('tabCuratorLaporAdmin').onclick = () => { switchCuratorTab('tabCuratorLaporAdmin', 'panelCuratorLaporAdmin'); };
$('tabCuratorBackup').onclick = () => { switchCuratorTab('tabCuratorBackup', 'panelCuratorBackup'); };
$('btnCuratorExport').onclick = () => window.open('api.php?a=backup', '_blank');
if ($('btnCuratorExportFull')) {
  $('btnCuratorExportFull').onclick = () => window.open('api.php?a=backup_full', '_blank');
}
if ($('btnCuratorCheckIntegrity')) {
  $('btnCuratorCheckIntegrity').onclick = () => runIntegrityCheck('curatorIntegrityResultBox', 'btnCuratorCheckIntegrity');
}

async function loadCuratorStats() {
  try {
    const res = await api('stats');
    $('curatorTotalBooks').textContent = res.total || 0;
    $('curatorPublished').textContent = res.published || 0;
    $('curatorArchived').textContent = res.archived || 0;
    $('curatorDraft').textContent = res.draft || 0;

    const list = $('curatorCategoriesList');
    list.replaceChildren();
    for (const [c, cnt] of Object.entries(res.categories || {})) {
      list.appendChild(el('span', 'meta-tag', `${c} (${cnt})`));
    }
  } catch {}
}

function loadCuratorArchive() {
  const tbody = $('curatorArchiveTableBody');
  tbody.replaceChildren();
  const archived = books.filter(b => {
    const st = (b.status || b.publication_status || '').toLowerCase();
    return st === 'archived' || st === 'draft';
  });
  if (!archived.length) {
    const tr = el('tr');
    const td = el('td', '', 'Tidak ada dokumen dalam status arsip atau draf.');
    td.colSpan = 4;
    tr.appendChild(td);
    tbody.appendChild(tr);
    return;
  }
  for (const b of archived) {
    const tr = el('tr');
    const st = (b.status || b.publication_status || 'draft').toLowerCase();
    const tCell = el('td', '', b.title);
    const catCell = el('td', '', b.category || '-');
    const stCell = el('td', '', st.toUpperCase());

    const actCell = el('td');
    if (st === 'draft') {
      const revBtn = el('button', 'btn-subtle-sm btn-restore btn-icon-flex');
      revBtn.innerHTML = `${SVG_ICONS.edit}<span>Tinjau</span>`;
      revBtn.onclick = () => {
        $('curatorModal').close();
        openEditModal(b);
      };
      actCell.appendChild(revBtn);
    } else {
      const restBtn = el('button', 'btn-subtle-sm btn-restore btn-icon-flex');
      restBtn.innerHTML = `${SVG_ICONS.restore}<span>Pulihkan</span>`;
      restBtn.onclick = async () => {
        await restoreBook(b);
        loadCuratorArchive();
      };
      actCell.appendChild(restBtn);
    }
    tr.append(tCell, catCell, stCell, actCell);
    tbody.appendChild(tr);
  }
}

async function loadCuratorReports() {
  try {
    const res = await api('complaints_list');
    const reps = res.complaints || [];
    const tbody = $('curatorReportTableBody');
    tbody.replaceChildren();
    if (!reps.length) {
      const tr = el('tr');
      const td = el('td', '', 'Belum ada laporan pengaduan masuk.');
      td.colSpan = 6;
      tr.appendChild(td);
      tbody.appendChild(tr);
      return;
    }
    for (const r of reps) {
      const tr = el('tr');
      const idCell = el('td', '', r.id || '-');
      const tsCell = el('td', '', r.timestamp ? r.timestamp.split(' ')[0] : '-');
      const repCell = el('td', '', `${r.reporter_name} (${r.reporter_type})`);
      const catCell = el('td');
      catCell.appendChild(el('span', 'meta-tag', r.category || '-'));
      const msgCell = el('td', '', r.message || '');
      const stCell = el('td');
      const stClass = (r.status || 'Menunggu').toLowerCase();
      stCell.appendChild(el('span', `badge-complaint badge-complaint-${stClass}`, r.status || 'Menunggu'));
      tr.append(idCell, tsCell, repCell, catCell, msgCell, stCell);
      tbody.appendChild(tr);
    }
  } catch (e) {
    const tbody = $('curatorReportTableBody');
    tbody.replaceChildren();
    const tr = el('tr');
    const td = el('td', '', 'Gagal memuat laporan: ' + e.message);
    td.colSpan = 6;
    tr.appendChild(td);
    tbody.appendChild(tr);
  }
}

// Laporan Pustakawan kepada Admin via WhatsApp (Rekomendasi Klien Point 6)
$('pustakawanLaporForm').onsubmit = async e => {
  e.preventDefault();
  const cat = $('pustakawanCategory').value;
  const ref = $('pustakawanBookRef').value.trim() || '-';
  const msg = $('pustakawanMessage').value.trim();
  const pustakawanName = currentUser ? currentUser.name : 'Pustakawan';

  if (!msg) {
    $('pustakawanMsgStatus').style.color = '#a32b2b';
    $('pustakawanMsgStatus').textContent = 'Mohon masukkan uraian permasalahan.';
    return;
  }

  // Format Pesan WhatsApp Khusus Pustakawan -> Admin
  const waMessage = 
`*LAPORAN OPERASIONAL PUSTAKAWAN LEMBARLOKA*
Yth. Administrator Sistem LembarLoka,

*Kategori Kendala:* ${cat}
*Koleksi / Modul:* ${ref}
*Pustakawan:* ${pustakawanName} (${currentUser ? currentUser.username : 'staf'})
*Uraian Permasalahan:*
${msg}

_Dikirimkan dari Dasbor Pustakawan LembarLoka_`;

  // Simpan log ke sistem
  await recordComplaintToSystem('Pustakawan', pustakawanName, cat, ref, msg);

  // Buka WhatsApp
  openWhatsAppUrl(waMessage);

  $('pustakawanMsgStatus').style.color = '#15803d';
  $('pustakawanMsgStatus').textContent = 'Laporan telah dicatat ke sistem dan diarahkan ke WhatsApp Admin.';
  $('pustakawanMessage').value = '';
};

// -------------------------------------------------------------
// INFO & PRIVASI TABS
// -------------------------------------------------------------

$('infoModal').querySelector('[data-close]').onclick = () => $('infoModal').close();
function resetInfoTabs() {
  ['tabServiceRules', 'tabCopyrightPolicy', 'tabPrivacyPolicy', 'tabHelpReport'].forEach(t => $(t)?.classList.remove('active'));
  ['panelServiceRules', 'panelCopyrightPolicy', 'panelPrivacyPolicy', 'panelHelpReport'].forEach(p => { if ($(p)) $(p).style.display = 'none'; });
}

$('tabServiceRules').onclick = () => {
  resetInfoTabs();
  $('tabServiceRules').classList.add('active');
  $('panelServiceRules').style.display = 'block';
};
if ($('tabCopyrightPolicy')) {
  $('tabCopyrightPolicy').onclick = () => {
    resetInfoTabs();
    $('tabCopyrightPolicy').classList.add('active');
    $('panelCopyrightPolicy').style.display = 'block';
  };
}
$('tabPrivacyPolicy').onclick = () => {
  resetInfoTabs();
  $('tabPrivacyPolicy').classList.add('active');
  $('panelPrivacyPolicy').style.display = 'block';
};
$('tabHelpReport').onclick = () => {
  resetInfoTabs();
  $('tabHelpReport').classList.add('active');
  $('panelHelpReport').style.display = 'block';
};

// -------------------------------------------------------------
// GANTI SAMPUL BUKU (Cover Modal)
// -------------------------------------------------------------

let coverBook = null, coverPdfDoc = null, coverMode = 'pdf', coverCanvas = null, coverDebounce = null, coverUploadBlob = null;
async function renderCoverPage(num) {
  if (!coverPdfDoc) return;
  $('coverPageNum').textContent = num;
  $('coverPageLoading').style.display = 'block';
  $('coverPageLoading').textContent = 'Merender halaman ' + num + '…';
  try {
    const cvs = await pageImage(coverPdfDoc, num, 480);
    coverCanvas = cvs;
    $('coverCanvasContainer').replaceChildren(cvs);
    $('coverPageLoading').style.display = 'none';
  } catch (e) { $('coverPageLoading').textContent = 'Gagal merender halaman: ' + e.message; }
}

async function openCoverModal(b) {
  coverBook = b; coverMode = 'pdf'; coverCanvas = null; coverUploadBlob = null; coverPdfDoc = null;
  $('coverBookTitle').textContent = b.title;
  $('coverMsg').textContent = '';
  $('coverFileInput').value = '';
  $('coverImgPreview').style.display = 'none';
  $('coverImgPlaceholder').style.display = 'block';
  $('coverCanvasContainer').replaceChildren();
  $('coverPageLoading').style.display = 'block';
  $('coverPageLoading').textContent = 'Membaca dokumen PDF…';
  $('tabPdfPage').classList.add('active');
  $('tabUploadImg').classList.remove('active');
  $('sectionPdfPage').style.display = 'block';
  $('sectionUploadImg').style.display = 'none';
  $('saveCoverBtn').disabled = true;

  $('coverModal').showModal();

  try {
    const task = loadPdf({url: b.pdf});
    coverPdfDoc = await task.promise;
    const total = coverPdfDoc.numPages;
    $('coverPageTotal').textContent = total;
    $('coverPageSlider').max = total;
    $('coverPageSlider').value = 1;
    await renderCoverPage(1);
    $('saveCoverBtn').disabled = false;
  } catch (e) {
    $('coverPageLoading').textContent = 'Gagal memuat PDF: ' + e.message;
  }
}
$('coverModal').querySelector('[data-close]').onclick = () => $('coverModal').close();

$('tabPdfPage').onclick = () => {
  coverMode = 'pdf';
  $('tabPdfPage').classList.add('active');
  $('tabUploadImg').classList.remove('active');
  $('sectionPdfPage').style.display = 'block';
  $('sectionUploadImg').style.display = 'none';
  $('saveCoverBtn').disabled = !coverCanvas;
};

$('tabUploadImg').onclick = () => {
  coverMode = 'upload';
  $('tabUploadImg').classList.add('active');
  $('tabPdfPage').classList.remove('active');
  $('sectionPdfPage').style.display = 'none';
  $('sectionUploadImg').style.display = 'block';
  $('saveCoverBtn').disabled = !coverUploadBlob;
};

$('coverPageSlider').oninput = e => {
  clearTimeout(coverDebounce);
  const n = parseInt(e.target.value, 10);
  coverDebounce = setTimeout(() => renderCoverPage(n), 120);
};

$('coverFileInput').onchange = e => {
  const file = e.target.files[0];
  if (!file) return;
  coverUploadBlob = file;
  const url = URL.createObjectURL(file);
  $('coverImgPreview').src = url;
  $('coverImgPreview').style.display = 'block';
  $('coverImgPlaceholder').style.display = 'none';
  $('saveCoverBtn').disabled = false;
};

$('coverForm').onsubmit = async e => {
  e.preventDefault();
  if (!coverBook) return;
  $('saveCoverBtn').disabled = true;
  $('coverMsg').textContent = 'Menyimpan sampul baru…';

  try {
    let blob;
    if (coverMode === 'pdf') {
      if (!coverCanvas) throw Error('Pratinjau sampul belum siap.');
      blob = await new Promise(resolve => coverCanvas.toBlob(resolve, 'image/jpeg', .85));
    } else {
      blob = coverUploadBlob;
    }
    if (!blob) throw Error('Berkas gambar sampul tidak tersedia.');

    const data = new FormData();
    data.set('cover', blob, 'cover.jpg');
    await api('update_cover&id=' + encodeURIComponent(coverBook.id), data);
    $('coverModal').close();
    await refresh();
  } catch (err) { $('coverMsg').textContent = err.message; }
  finally { $('saveCoverBtn').disabled = false; }
};

// -------------------------------------------------------------
// PEMBACA DOKUMEN DIGITAL (FLIPBOOK & GULIR VERTIKAL)
// -------------------------------------------------------------

let currentViewMode = 'flipbook'; // 'flipbook' atau 'scroll'
let currentZoom = 1.0;
const ZOOM_LEVELS = [0.75, 1.0, 1.25, 1.5, 2.0];

function applyZoom(zoom) {
  currentZoom = zoom;
  if ($('readerZoomVal')) $('readerZoomVal').textContent = Math.round(zoom * 100) + '%';
  if (currentViewMode === 'flipbook') {
    sizeBook();
  } else {
    const sc = $('scrollContainer');
    if (sc) {
      const pages = sc.querySelectorAll('.scroll-page');
      pages.forEach(p => {
        p.style.transform = `scale(${currentZoom})`;
        p.style.transformOrigin = 'top center';
      });
    }
  }
}

if ($('readerZoomIn')) {
  $('readerZoomIn').onclick = () => {
    const next = ZOOM_LEVELS.find(z => z > currentZoom);
    if (next) applyZoom(next);
  };
}

if ($('readerZoomOut')) {
  $('readerZoomOut').onclick = () => {
    const prev = [...ZOOM_LEVELS].reverse().find(z => z < currentZoom);
    if (prev) applyZoom(prev);
  };
}

function updateBookmarkBadge() {
  if (!active) return;
  const key = 'lembarloka.bm.' + active.book.id;
  let bms = [];
  try { bms = JSON.parse(localStorage.getItem(key) || '[]'); } catch {}
  if ($('bookmarkCount')) $('bookmarkCount').textContent = bms.length;
}

function renderBookmarkList() {
  if (!active) return;
  const key = 'lembarloka.bm.' + active.book.id;
  let bms = [];
  try { bms = JSON.parse(localStorage.getItem(key) || '[]'); } catch {}
  bms.sort((a, b) => a - b);
  const wrap = $('bookmarkListItems');
  if (!wrap) return;
  wrap.replaceChildren();

  if (!bms.length) {
    wrap.appendChild(el('p', '', 'Belum ada halaman yang ditandai. Tekan tombol Bookmark untuk menandai halaman.'));
    return;
  }

  for (const p of bms) {
    const item = el('div', 'bookmark-item');
    const jumpBtn = el('button', 'btn-jump', `Halaman ${p}`);
    jumpBtn.onclick = () => {
      jumpToSpecificPage(p);
      $('bookmarkDrawer').style.display = 'none';
    };
    const delBtn = el('button', 'btn-del-bm', '✕');
    delBtn.title = 'Hapus Penanda Halaman ' + p;
    delBtn.onclick = () => {
      let cur = [];
      try { cur = JSON.parse(localStorage.getItem(key) || '[]'); } catch {}
      cur = cur.filter(x => x !== p);
      try { localStorage.setItem(key, JSON.stringify(cur)); } catch {}
      updateBookmarkBadge();
      renderBookmarkList();
    };
    item.append(jumpBtn, delBtn);
    wrap.appendChild(item);
  }
}

if ($('readerBookmarkList')) {
  $('readerBookmarkList').onclick = () => {
    const drawer = $('bookmarkDrawer');
    if (!drawer) return;
    const isVisible = drawer.style.display !== 'none';
    drawer.style.display = isVisible ? 'none' : 'block';
    if (!isVisible) renderBookmarkList();
  };
}

if ($('closeBookmarkDrawer')) {
  $('closeBookmarkDrawer').onclick = () => {
    $('bookmarkDrawer').style.display = 'none';
  };
}

async function jumpToSpecificPage(num) {
  if (!active || !active.doc) return;
  if (num < 1 || num > active.doc.numPages) return;
  const targetIndex = num - 1;
  active.index = targetIndex;

  if (currentViewMode === 'flipbook') {
    await active.around(targetIndex);
    if (active.engine?.jump) active.engine.jump(targetIndex);
  } else {
    const targetEl = $('scrollContainer')?.querySelector(`[data-page="${num}"]`);
    if (targetEl) targetEl.scrollIntoView({ behavior: 'smooth' });
  }
  rustle();
  if ($('jumpPageInput')) $('jumpPageInput').value = num;
  if ($('position')) $('position').textContent = `Halaman ${num} / ${active.doc.numPages}`;
}

let scrollRenderObserver = null;

async function renderScrollMode() {
  const container = $('scrollContainer');
  if (!container || !active?.doc) return;
  if (scrollRenderObserver) {
    scrollRenderObserver.disconnect();
    scrollRenderObserver = null;
  }
  container.replaceChildren();

  const total = active.doc.numPages;
  const currentBookState = active;

  // Placeholder ringan + lazy render berbasis IntersectionObserver (UX-02, performa seluler)
  for (let i = 1; i <= total; i++) {
    const pageWrap = el('div', 'scroll-page');
    pageWrap.dataset.page = String(i);
    pageWrap.dataset.rendered = '0';
    pageWrap.style.minHeight = '320px';
    pageWrap.style.minWidth = '240px';
    const placeholder = el('div', '', `Memuat Halaman ${i}…`);
    placeholder.style.cssText = 'padding:40px 24px;color:#666;font-size:13px;';
    const label = el('div', 'scroll-page-label', `Halaman ${i} / ${total}`);
    pageWrap.append(placeholder, label);
    container.appendChild(pageWrap);
  }

  const renderPageSlot = async (pageWrap) => {
    if (!active || active !== currentBookState || pageWrap.dataset.rendered === '1' || pageWrap.dataset.rendered === 'pending') return;
    pageWrap.dataset.rendered = 'pending';
    const num = parseInt(pageWrap.dataset.page, 10);
    try {
      const cvs = await pageImage(active.doc, num, Math.round(900 * currentZoom));
      if (!active || active !== currentBookState) return;
      pageWrap.style.minHeight = '';
      pageWrap.style.minWidth = '';
      const label = el('div', 'scroll-page-label', `Halaman ${num} / ${total}`);
      pageWrap.replaceChildren(cvs, label);
      pageWrap.dataset.rendered = '1';
    } catch {
      pageWrap.dataset.rendered = '0';
    }
  };

  scrollRenderObserver = new IntersectionObserver((entries) => {
    for (const entry of entries) {
      if (entry.isIntersecting) {
        renderPageSlot(entry.target);
      }
    }
  }, { root: container, rootMargin: '600px 0px' });

  container.querySelectorAll('.scroll-page').forEach(p => scrollRenderObserver.observe(p));

  const target = container.querySelector(`[data-page="${active.index + 1}"]`);
  if (target) {
    renderPageSlot(target);
    target.scrollIntoView();
  }

  container.onscroll = () => {
    if (!active || active !== currentBookState) return;
    const pages = container.querySelectorAll('.scroll-page');
    let visiblePage = active.index + 1;
    for (const p of pages) {
      const rect = p.getBoundingClientRect();
      if (rect.top >= -100 && rect.top <= window.innerHeight / 2) {
        visiblePage = parseInt(p.dataset.page, 10);
        break;
      }
    }
    if (visiblePage - 1 !== active.index) {
      active.index = visiblePage - 1;
      if ($('position')) $('position').textContent = `Halaman ${visiblePage} / ${active.doc.numPages}`;
      if ($('jumpPageInput')) $('jumpPageInput').value = visiblePage;
      try { localStorage.setItem('lembarloka.progress.' + active.book.id, String(active.index)); } catch {}
    }
  };
}

if ($('readerModeToggle')) {
  $('readerModeToggle').onclick = async () => {
    if (!active) return;
    if (currentViewMode === 'flipbook') {
      currentViewMode = 'scroll';
      $('readerModeToggle').textContent = 'Mode Gulir';
      $('readerModeToggle').title = 'Beralih kembali ke Mode Flipbook (Efek Membalik Halaman)';
      $('book').style.display = 'none';
      $('scrollContainer').style.display = 'flex';
      await renderScrollMode();
    } else {
      currentViewMode = 'flipbook';
      if (scrollRenderObserver) {
        scrollRenderObserver.disconnect();
        scrollRenderObserver = null;
      }
      $('readerModeToggle').textContent = 'Mode Flipbook';
      $('readerModeToggle').title = 'Beralih ke Mode Gulir Vertikal';
      $('scrollContainer').style.display = 'none';
      $('book').style.display = 'block';
      sizeBook();
      await active.around(active.index);
    }
  };
}


function sizeBook() {
  const stage = $('stage'), w = Math.min((stage.clientHeight - 28) * 8 / 11, stage.clientWidth - 28, 760) * currentZoom;
  $('book').style.width = Math.max(1, w) + 'px';
  $('book').style.height = Math.max(1, w * 11 / 8) + 'px';
}
const observer = new ResizeObserver(() => { if (active) sizeBook(); });
observer.observe($('stage'));

function closeReader() {
  if (!active) return;
  if (scrollRenderObserver) {
    scrollRenderObserver.disconnect();
    scrollRenderObserver = null;
  }
  if (document.fullscreenElement || document.webkitFullscreenElement) {
    (document.exitFullscreen || document.webkitExitFullscreen)?.call(document).catch(() => {});
  }
  const s = active; active = null;
  s.engine?.dispose(); s.task?.destroy().catch(() => {});
  $('book').replaceChildren();
  if ($('scrollContainer')) $('scrollContainer').replaceChildren();
  $('reader').close();
}
$('exit').onclick = closeReader;
$('reader').addEventListener('cancel', e => { e.preventDefault(); closeReader(); });

function move(d) {
  if (!active) return;
  if (currentViewMode === 'scroll') {
    jumpToSpecificPage(Math.max(1, Math.min(active.doc?.numPages || 1, active.index + 1 + d)));
    return;
  }
  if (active?.engine && !$(d > 0 ? 'next' : 'prev').disabled) active.engine.go(d);
}
$('prev').onclick = () => move(-1);
$('next').onclick = () => move(1);
document.addEventListener('keydown', e => {
  if (!active) return;
  if (['INPUT', 'TEXTAREA', 'SELECT'].includes(e.target?.tagName)) return;
  if (['ArrowRight', 'ArrowLeft'].includes(e.key)) {
    e.preventDefault();
    move(e.key === 'ArrowRight' ? 1 : -1);
  }
});

async function toggleFullscreen() {
  try {
    if (!document.fullscreenElement && !document.webkitFullscreenElement) {
      const docEl = document.documentElement;
      if (docEl.requestFullscreen) {
        await docEl.requestFullscreen();
      } else if (docEl.webkitRequestFullscreen) {
        await docEl.webkitRequestFullscreen();
      } else if ($('reader').requestFullscreen) {
        await $('reader').requestFullscreen();
      }
    } else {
      if (document.exitFullscreen) {
        await document.exitFullscreen();
      } else if (document.webkitExitFullscreen) {
        await document.webkitExitFullscreen();
      }
    }
  } catch (err) {
    console.warn('Gagal beralih layar penuh:', err);
  }
}
$('readerFullscreen').onclick = toggleFullscreen;

function updateFullscreenState() {
  const isFull = !!(document.fullscreenElement || document.webkitFullscreenElement);
  $('readerFullscreen').innerHTML = isFull ? `${SVG_ICONS.shrink}<span>Keluar Layar Penuh</span>` : `${SVG_ICONS.expand}<span>Layar Penuh</span>`;
  sizeBook();
}
document.addEventListener('fullscreenchange', updateFullscreenState);
document.addEventListener('webkitfullscreenchange', updateFullscreenState);

$('readerBookmark').onclick = () => {
  if (!active) return;
  const key = 'lembarloka.bm.' + active.book.id;
  const curPage = active.index + 1;
  let bms = [];
  try { bms = JSON.parse(localStorage.getItem(key) || '[]'); } catch {}
  if (bms.includes(curPage)) {
    bms = bms.filter(p => p !== curPage);
    alert(`Penanda halaman ${curPage} dihapus.`);
  } else {
    bms.push(curPage);
    alert(`Halaman ${curPage} berhasil ditandai (Bookmark).`);
  }
  try { localStorage.setItem(key, JSON.stringify(bms)); } catch {}
  updateBookmarkBadge();
};

async function jumpToPage() {
  if (!active || !active.doc) return;
  const val = parseInt($('jumpPageInput').value, 10);
  if (isNaN(val) || val < 1 || val > active.doc.numPages) {
    alert(`Nomor halaman harus antara 1 sampai ${active.doc.numPages}.`);
    return;
  }
  const targetIndex = val - 1;
  if (targetIndex === active.index) return;

  $('position').textContent = `Memuat halaman ${val}…`;
  $('jumpPageBtn').disabled = true;

  try {
    await jumpToSpecificPage(val);
  } catch (err) {
    console.error('Gagal melompat halaman:', err);
  } finally {
    $('jumpPageBtn').disabled = false;
  }
}
$('jumpPageBtn').onclick = jumpToPage;
$('jumpPageInput').onkeydown = e => { if (e.key === 'Enter') jumpToPage(); };

async function openBook(book) {
  if (active) return;
  prime();

  let resumeIndex = 0;
  try {
    const last = localStorage.getItem('lembarloka.progress.' + book.id);
    if (last !== null) {
      const parsed = parseInt(last, 10);
      if (!isNaN(parsed) && parsed > 0) {
        if (confirm(`Anda sebelumnya membaca “${book.title}” sampai Halaman ${parsed + 1}. Lanjutkan dari halaman tersebut?`)) {
          resumeIndex = parsed;
        }
      }
    }
  } catch {}

  const s = {index: resumeIndex, images: new Map(), pending: new Map(), book};
  active = s;

  $('book').replaceChildren();
  if ($('scrollContainer')) $('scrollContainer').replaceChildren();
  currentViewMode = 'flipbook';
  currentZoom = 1.0;
  if ($('readerModeToggle')) $('readerModeToggle').textContent = 'Mode Flipbook';
  if ($('readerZoomVal')) $('readerZoomVal').textContent = '100%';
  $('book').style.display = 'block';
  if ($('scrollContainer')) $('scrollContainer').style.display = 'none';
  if ($('bookmarkDrawer')) $('bookmarkDrawer').style.display = 'none';
  updateBookmarkBadge();
  openManagedDialog($('reader'));
  $('reading').textContent = book.title;
  const stB = (book.status || book.publication_status || 'published').toLowerCase();
  $('readingBadge').textContent = stB === 'draft' ? 'Draf (Internal)' : (stB === 'archived' ? 'Arsip' : 'Terbit (Publik)');
  $('position').textContent = 'Memuat dokumen…';
  $('prev').disabled = $('next').disabled = true;
  sizeBook();

  function controls() {
    if (active !== s) return;
    $('prev').disabled = s.index <= 0;
    $('next').disabled = s.index >= s.doc.numPages - 1;
    $('position').textContent = `Halaman ${s.index + 1} / ${s.doc.numPages}`;
    $('jumpPageInput').max = s.doc.numPages;
    $('jumpPageInput').value = s.index + 1;

    try { localStorage.setItem('lembarloka.progress.' + book.id, String(s.index)); } catch {}
  }

  async function get(i) {
    if (s.images.has(i) || i < 0 || i >= s.doc.numPages) return;
    if (!s.pending.has(i)) {
      const pending = pageImage(s.doc, i + 1).then(img => { if (active === s) s.images.set(i, img); }).finally(() => s.pending.delete(i));
      s.pending.set(i, pending);
    }
    await s.pending.get(i);
  }

  async function around(i) {
    s.index = i;
    controls();
    try {
      await Promise.all([get(i - 1), get(i), get(i + 1)]);
      if (active !== s || i !== s.index) return;
      for (const key of s.images.keys()) if (Math.abs(key - i) > 2) s.images.delete(key);
      if (s.engine?.jump) s.engine.jump(i);
      else s.engine?.refresh();
      controls();
    } catch {
      if (active === s) $('position').textContent = 'Halaman gagal dimuat. Buka kembali buku.';
    }
  }
  s.around = around;

  try {
    s.task = loadPdf({url: book.pdf});
    s.doc = await s.task.promise;
    if (active !== s) return;

    await get(resumeIndex);
    if (active !== s) return;

    s.engine = (engine || localEngine)({
      host: $('book'),
      count: s.doc.numPages,
      images: s.images,
      change: around,
      rustle,
      initialIndex: resumeIndex
    });
    if (!matchMedia('(prefers-reduced-motion: reduce)').matches) {
      $('book').animate([{transform: 'perspective(900px) rotateY(-74deg)', transformOrigin: 'left'}, {transform: 'perspective(900px) rotateY(0deg)', transformOrigin: 'left'}], {duration: 460, easing: 'ease-out'});
    }
    rustle();
    $('book').focus();
    await around(resumeIndex);
  } catch (e) {
    if (active === s) $('position').textContent = e.name === 'PasswordException' ? 'PDF terkunci kata sandi.' : 'Buku gagal dimuat.';
  }
}

// -------------------------------------------------------------
// PUSAT FITUR AKSESIBILITAS DISABILITAS & TEXT-TO-SPEECH (TTS)
// (WCAG 2.1 AA Compliant: Font Sizing, High Contrast, Dyslexic Font,
// Reading Ruler, Large Cursor, Speech Synthesis Screen Reader)
// -------------------------------------------------------------

const A11Y_STORAGE_KEY = 'lembarloka.a11y.settings';
let a11ySettings = {
  fontSize: 'normal', // small, normal, large, xlarge
  theme: 'default',   // default, high-contrast, yellow-black, sepia
  dyslexicFont: false,
  lineSpacing: false,
  readingRuler: false,
  largeCursor: false,
  highlightLinks: false,
  reducedMotion: false
};

try {
  const savedA11y = localStorage.getItem(A11Y_STORAGE_KEY);
  if (savedA11y) {
    a11ySettings = {...a11ySettings, ...JSON.parse(savedA11y)};
  }
} catch (e) {
  console.warn('Gagal membaca preferensi aksesibilitas:', e);
}

function saveA11ySettings() {
  try {
    localStorage.setItem(A11Y_STORAGE_KEY, JSON.stringify(a11ySettings));
  } catch {}
}

function applyA11ySettings() {
  const b = document.body;
  if (!b) return;

  // 1. Skala Font
  b.classList.remove('a11y-font-small', 'a11y-font-large', 'a11y-font-xlarge');
  if (a11ySettings.fontSize === 'small') b.classList.add('a11y-font-small');
  else if (a11ySettings.fontSize === 'large') b.classList.add('a11y-font-large');
  else if (a11ySettings.fontSize === 'xlarge') b.classList.add('a11y-font-xlarge');

  const lbl = $('a11yFontSizeLabel');
  if (lbl) {
    const textMap = {small: 'Kecil (85%)', normal: 'Normal (100%)', large: 'Besar (120%)', xlarge: 'Sangat Besar (140%)'};
    lbl.textContent = textMap[a11ySettings.fontSize] || 'Normal (100%)';
  }

  // 2. Tema Kontras
  b.classList.remove('a11y-theme-high-contrast', 'a11y-theme-yellow-black', 'a11y-theme-sepia');
  if (a11ySettings.theme === 'high-contrast') b.classList.add('a11y-theme-high-contrast');
  else if (a11ySettings.theme === 'yellow-black') b.classList.add('a11y-theme-yellow-black');
  else if (a11ySettings.theme === 'sepia') b.classList.add('a11y-theme-sepia');

  document.querySelectorAll('.btn-a11y-theme').forEach(btn => {
    btn.classList.toggle('active', btn.dataset.theme === a11ySettings.theme);
  });

  // 3. Opsi Boolean
  b.classList.toggle('a11y-dyslexic-font', !!a11ySettings.dyslexicFont);
  if ($('chkDyslexicFont')) $('chkDyslexicFont').checked = !!a11ySettings.dyslexicFont;

  b.classList.toggle('a11y-line-spacing', !!a11ySettings.lineSpacing);
  if ($('chkLineSpacing')) $('chkLineSpacing').checked = !!a11ySettings.lineSpacing;

  b.classList.toggle('a11y-large-cursor', !!a11ySettings.largeCursor);
  if ($('chkLargeCursor')) $('chkLargeCursor').checked = !!a11ySettings.largeCursor;

  b.classList.toggle('a11y-highlight-links', !!a11ySettings.highlightLinks);
  if ($('chkHighlightLinks')) $('chkHighlightLinks').checked = !!a11ySettings.highlightLinks;

  b.classList.toggle('a11y-reduced-motion', !!a11ySettings.reducedMotion);
  if ($('chkReducedMotion')) $('chkReducedMotion').checked = !!a11ySettings.reducedMotion;

  // Reading ruler
  const ruler = $('readingRuler');
  if (ruler) {
    ruler.style.display = a11ySettings.readingRuler ? 'block' : 'none';
  }
  if ($('chkReadingRuler')) $('chkReadingRuler').checked = !!a11ySettings.readingRuler;

  saveA11ySettings();
}

// Event Tracking untuk Reading Ruler Mengikuti Posisi Kursor
window.addEventListener('mousemove', e => {
  if (!a11ySettings.readingRuler) return;
  const ruler = $('readingRuler');
  if (ruler) {
    ruler.style.top = `${e.clientY}px`;
  }
});

// Kontrol Skala Font
if ($('btnFontInc')) {
  $('btnFontInc').onclick = () => {
    if (a11ySettings.fontSize === 'small') a11ySettings.fontSize = 'normal';
    else if (a11ySettings.fontSize === 'normal') a11ySettings.fontSize = 'large';
    else if (a11ySettings.fontSize === 'large') a11ySettings.fontSize = 'xlarge';
    applyA11ySettings();
  };
}
if ($('btnFontDec')) {
  $('btnFontDec').onclick = () => {
    if (a11ySettings.fontSize === 'xlarge') a11ySettings.fontSize = 'large';
    else if (a11ySettings.fontSize === 'large') a11ySettings.fontSize = 'normal';
    else if (a11ySettings.fontSize === 'normal') a11ySettings.fontSize = 'small';
    applyA11ySettings();
  };
}
if ($('btnFontReset')) {
  $('btnFontReset').onclick = () => {
    a11ySettings.fontSize = 'normal';
    applyA11ySettings();
  };
}

// Kontrol Pilihan Tema
document.querySelectorAll('.btn-a11y-theme').forEach(btn => {
  btn.onclick = () => {
    a11ySettings.theme = btn.dataset.theme || 'default';
    applyA11ySettings();
  };
});

// Kontrol Checkbox Fitur Aksesibilitas
if ($('chkDyslexicFont')) {
  $('chkDyslexicFont').onchange = e => {
    a11ySettings.dyslexicFont = e.target.checked;
    applyA11ySettings();
  };
}
if ($('chkLineSpacing')) {
  $('chkLineSpacing').onchange = e => {
    a11ySettings.lineSpacing = e.target.checked;
    applyA11ySettings();
  };
}
if ($('chkReadingRuler')) {
  $('chkReadingRuler').onchange = e => {
    a11ySettings.readingRuler = e.target.checked;
    applyA11ySettings();
  };
}
if ($('chkLargeCursor')) {
  $('chkLargeCursor').onchange = e => {
    a11ySettings.largeCursor = e.target.checked;
    applyA11ySettings();
  };
}
if ($('chkHighlightLinks')) {
  $('chkHighlightLinks').onchange = e => {
    a11ySettings.highlightLinks = e.target.checked;
    applyA11ySettings();
  };
}
if ($('chkReducedMotion')) {
  $('chkReducedMotion').onchange = e => {
    a11ySettings.reducedMotion = e.target.checked;
    applyA11ySettings();
  };
}

// Reset Semua Fitur Aksesibilitas
if ($('btnA11yResetAll')) {
  $('btnA11yResetAll').onclick = () => {
    a11ySettings = {
      fontSize: 'normal',
      theme: 'default',
      dyslexicFont: false,
      lineSpacing: false,
      readingRuler: false,
      largeCursor: false,
      highlightLinks: false,
      reducedMotion: false
    };
    stopSpeech();
    applyA11ySettings();
  };
}

// Tombol Pembuka Modal Aksesibilitas (Nav & Floating Button)
if ($('navA11yBtn')) {
  $('navA11yBtn').onclick = () => openManagedDialog($('a11yModal'));
}
if ($('a11yFloatingBtn')) {
  $('a11yFloatingBtn').onclick = () => openManagedDialog($('a11yModal'));
}

// -------------------------------------------------------------
// TEXT-TO-SPEECH (TTS) PEMBACA LAYAR SUARA
// -------------------------------------------------------------

function speakText(text) {
  if (!('speechSynthesis' in window)) {
    alert('Peramban Anda belum mendukung fitur sintesis suara (SpeechSynthesis).');
    return;
  }
  window.speechSynthesis.cancel();
  if (!text || !text.trim()) return;

  const utter = new SpeechSynthesisUtterance(text.trim());
  utter.lang = 'id-ID';
  utter.rate = 0.95;

  const badge = $('ttsStatusBadge');
  if (badge) {
    badge.textContent = 'Membacakan…';
    badge.style.background = '#ffeb3b';
    badge.style.color = '#000';
  }

  utter.onend = () => {
    if (badge) {
      badge.textContent = 'Selesai';
      badge.style.background = '#dfe9e2';
      badge.style.color = '#1e4331';
    }
  };
  utter.onerror = () => {
    if (badge) {
      badge.textContent = 'Gagal';
      badge.style.background = '#ffcdd2';
      badge.style.color = '#b71c1c';
    }
  };

  window.speechSynthesis.speak(utter);
}

function stopSpeech() {
  if ('speechSynthesis' in window) {
    window.speechSynthesis.cancel();
    const badge = $('ttsStatusBadge');
    if (badge) {
      badge.textContent = 'Siap';
      badge.style.background = '#dfe9e2';
      badge.style.color = '#1e4331';
    }
  }
}

if ($('btnTtsStop')) $('btnTtsStop').onclick = stopSpeech;

if ($('btnTtsReadPage')) {
  $('btnTtsReadPage').onclick = () => {
    const title = 'Selamat datang di Perpustakaan Digital LembarLoka.';
    const info = document.getElementById('announcement')?.innerText || '';
    const stats = `Terdapat ${books.length} koleksi digital yang dapat Anda baca secara bebas tanpa login.`;
    speakText(`${title}. ${info}. ${stats}`);
  };
}

if ($('readerSpeakBtn')) {
  $('readerSpeakBtn').onclick = () => {
    if (!active || !active.book) return;
    const bk = active.book;
    const curP = (active.index || 0) + 1;
    const totalP = active.doc?.numPages || 1;
    const desc = bk.abstract ? `Ringkasan: ${bk.abstract}` : `Karya oleh ${bk.creator || 'Penulis'}.`;
    const ttsText = `Anda sedang membaca buku berjudul ${bk.title}. Halaman ${curP} dari ${totalP} halaman. ${desc}`;
    speakText(ttsText);
  };
}

// Terapkan pengaturan saat inisialisasi awal
applyA11ySettings();

// -------------------------------------------------------------
// INISIALISASI AWAL APLIKASI
// -------------------------------------------------------------
checkAuthStatus();
refresh();
