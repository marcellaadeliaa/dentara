<?php
/**
 * DENTARA - Helper Functions & Utilities
 * File: includes/helpers.php
 */

if (session_status() === PHP_SESSION_NONE) {
    // Pengaturan session aman
    ini_set('session.cookie_httponly', 1);
    ini_set('session.use_only_cookies', 1);
    session_start();
}

/**
 * Dapatkan base URL sistem secara dinamis
 */
function base_url(string $path = ''): string {
    static $base = null;
    if ($base === null) {
        $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443) ? 'https://' : 'http://';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $script = $_SERVER['SCRIPT_NAME'] ?? '';
        
        // Cari posisi folder dentara
        if (php_sapi_name() === 'cli') {
            $dir = '/dentara';
        } else {
            $dir = str_replace('\\', '/', dirname($script));
            // Bersihkan seluruh subfolder (termasuk subfolder bersarang seperti /includes/process)
            $subfolders = ['/admin', '/pasien', '/resepsionis', '/dokter', '/apoteker', '/kasir', '/tv', '/api', '/includes', '/process'];
            $changed = true;
            while ($changed) {
                $changed = false;
                foreach ($subfolders as $sub) {
                    if (str_ends_with($dir, $sub)) {
                        $dir = substr($dir, 0, -strlen($sub));
                        $changed = true;
                        break;
                    }
                }
            }
            if ($dir === '.' || $dir === '/') {
                $dir = '';
            }
        }
        $base = rtrim($protocol . $host . $dir, '/');
    }
    return $base . ($path ? '/' . ltrim($path, '/') : '');
}

/**
 * XSS Protection shortcut
 */
function e(?string $str): string {
    return htmlspecialchars($str ?? '', ENT_QUOTES, 'UTF-8');
}

/**
 * CSRF Token Generator
 */
function csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * CSRF Hidden Input Field HTML
 */
function csrf_field(): string {
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

/**
 * Validasi CSRF Token dari POST request
 */
function verify_csrf(): bool {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return false;
    }
    $token = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    return !empty($token) && !empty($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * Format Angka ke Rupiah
 */
function rupiah($angka, bool $with_prefix = true): string {
    $num = (float)($angka ?? 0);
    $formatted = number_format($num, 0, ',', '.');
    return $with_prefix ? 'Rp ' . $formatted : $formatted;
}

/**
 * Format Tanggal Indonesia (contoh: 17 November 2026)
 */
function tanggal_indo(?string $date, bool $with_day = false): string {
    if (empty($date) || $date === '0000-00-00') {
        return '-';
    }
    $bulan = [
        1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
        'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'
    ];
    $hari = [
        'Sunday' => 'Minggu', 'Monday' => 'Senin', 'Tuesday' => 'Selasa',
        'Wednesday' => 'Rabu', 'Thursday' => 'Kamis', 'Friday' => 'Jumat',
        'Saturday' => 'Sabtu'
    ];

    $timestamp = strtotime($date);
    $d = date('j', $timestamp);
    $m = $bulan[(int)date('n', $timestamp)];
    $y = date('Y', $timestamp);

    $result = "{$d} {$m} {$y}";
    if ($with_day) {
        $dayName = $hari[date('l', $timestamp)] ?? '';
        $result = "{$dayName}, {$result}";
    }
    return $result;
}

/**
 * Format Waktu (contoh: 09:30 WIB)
 */
function waktu_indo(?string $time, bool $with_wib = true): string {
    if (empty($time)) return '-';
    $timestamp = strtotime($time);
    return date('H:i', $timestamp) . ($with_wib ? ' WIB' : '');
}

/**
 * Format Tanggal & Waktu Lengkap Indonesia
 */
function format_datetime_indo(?string $datetime): string {
    if (empty($datetime)) return '-';
    $timestamp = strtotime($datetime);
    return tanggal_indo(date('Y-m-d', $timestamp), true) . ' pukul ' . date('H:i', $timestamp) . ' WIB';
}

/**
 * Hitung Usia dari Tanggal Lahir
 */
function hitung_usia(?string $tgl_lahir): string {
    if (empty($tgl_lahir)) return '-';
    try {
        $lahir = new DateTime($tgl_lahir);
        $sekarang = new DateTime();
        $diff = $sekarang->diff($lahir);
        if ($diff->y > 0) {
            return $diff->y . ' tahun' . ($diff->m > 0 ? ' ' . $diff->m . ' bln' : '');
        }
        return $diff->m . ' bulan';
    } catch (Exception $e) {
        return '-';
    }
}

/**
 * Generate No Rekam Medis Otomatis: RM-YYYY-XXXX
 */
function generate_no_rm(PDO $pdo): string {
    $year = date('Y');
    $stmt = $pdo->prepare("SELECT no_rm FROM pasien WHERE no_rm LIKE ? ORDER BY id_pasien DESC LIMIT 1");
    $stmt->execute(["RM-{$year}-%"]);
    $last = $stmt->fetchColumn();

    if ($last) {
        $num = (int)substr($last, 8);
        $next = $num + 1;
    } else {
        $next = 1;
    }
    return sprintf("RM-%s-%04d", $year, $next);
}

/**
 * Generate Kode Booking Unik: 6 Karakter (misal: DNT482, K9A2M8)
 */
function generate_kode_booking(PDO $pdo): string {
    $chars = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ'; // Hindari karakter membingungkan (0, O, 1, I)
    do {
        $code = '';
        for ($i = 0; $i < 6; $i++) {
            $code .= $chars[random_int(0, strlen($chars) - 1)];
        }
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM reservasi WHERE kode_booking = ?");
        $stmt->execute([$code]);
    } while ($stmt->fetchColumn() > 0);
    return $code;
}

/**
 * Generate Nomor Kuitansi Otomatis: KW/YYYYMM/XXXX
 */
function generate_no_kuitansi(PDO $pdo): string {
    $ym = date('Ym');
    $stmt = $pdo->prepare("SELECT no_kuitansi FROM pembayaran WHERE no_kuitansi LIKE ? ORDER BY id_pembayaran DESC LIMIT 1");
    $stmt->execute(["KW/{$ym}/%"]);
    $last = $stmt->fetchColumn();

    if ($last) {
        $parts = explode('/', $last);
        $num = (int)end($parts);
        $next = $num + 1;
    } else {
        $next = 1;
    }
    return sprintf("KW/%s/%04d", $ym, $next);
}

/**
 * Catat Log Aktivitas Pengguna
 */
function catat_log(PDO $pdo, string $aksi, ?string $detail = null, ?int $id_pengguna = null): void {
    try {
        if ($id_pengguna === null && isset($_SESSION['id_pengguna'])) {
            $id_pengguna = (int)$_SESSION['id_pengguna'];
        }
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $stmt = $pdo->prepare("INSERT INTO log_aktivitas (id_pengguna, aksi, detail, ip) VALUES (?, ?, ?, ?)");
        $stmt->execute([$id_pengguna, $aksi, $detail, $ip]);
    } catch (Exception $e) {
        // Abaikan error log agar tidak mengganggu transaksi utama
    }
}

/**
 * Kirim Pesan Notifikasi ke Pasien
 */
function kirim_notifikasi_pasien(PDO $pdo, int $id_pasien, string $judul, string $isi): bool {
    try {
        $stmt = $pdo->prepare("INSERT INTO pesan_notifikasi (id_pasien, judul, isi, status) VALUES (?, ?, ?, 'belum_dibaca')");
        return $stmt->execute([$id_pasien, $judul, $isi]);
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Flash Message System (untuk alert SweetAlert2)
 */
function set_flash(string $type, string $title, string $message = ''): void {
    $_SESSION['flash_message'] = [
        'type'    => $type, // 'success', 'error', 'warning', 'info'
        'title'   => $title,
        'message' => $message
    ];
}

function get_flash(): ?array {
    if (isset($_SESSION['flash_message'])) {
        $msg = $_SESSION['flash_message'];
        unset($_SESSION['flash_message']);
        return $msg;
    }
    return null;
}

/**
 * Render Logo SVG Resmi DENTARA
 */
function render_logo(string $size = 'md', bool $with_text = true, string $variant = 'default'): string {
    $sizes = [
        'sm' => ['w' => 32, 'h' => 32, 'font' => 18, 'sub' => 10],
        'md' => ['w' => 44, 'h' => 44, 'font' => 24, 'sub' => 12],
        'lg' => ['w' => 60, 'h' => 60, 'font' => 32, 'sub' => 14],
        'xl' => ['w' => 84, 'h' => 84, 'font' => 42, 'sub' => 18],
    ];
    $s = $sizes[$size] ?? $sizes['md'];
    
    $textColor = ($variant === 'white') ? '#FFFFFF' : 'var(--text-main, #1E293B)';
    $subColor = ($variant === 'white') ? 'rgba(255,255,255,0.85)' : 'var(--primary, #2BB5A0)';
    
    $svgIcon = <<<SVG
    <svg width="{$s['w']}" height="{$s['h']}" viewBox="0 0 64 64" fill="none" xmlns="http://www.w3.org/2000/svg" class="dentara-logo-icon">
        <defs>
            <linearGradient id="dentaraGrad" x1="4" y1="4" x2="60" y2="60" gradientUnits="userSpaceOnUse">
                <stop stop-color="#2BB5A0" />
                <stop offset="0.5" stop-color="#34D399" />
                <stop offset="1" stop-color="#5B9DF5" />
            </linearGradient>
            <linearGradient id="dentaraGlow" x1="0" y1="0" x2="64" y2="64" gradientUnits="userSpaceOnUse">
                <stop stop-color="#2BB5A0" stop-opacity="0.3"/>
                <stop offset="1" stop-color="#5B9DF5" stop-opacity="0"/>
            </linearGradient>
            <filter id="softShadow" x="-20%" y="-20%" width="140%" height="140%">
                <feDropShadow dx="0" dy="4" stdDeviation="4" flood-color="#2BB5A0" flood-opacity="0.25"/>
            </filter>
        </defs>
        <!-- Background soft glow circle -->
        <circle cx="32" cy="32" r="30" fill="url(#dentaraGlow)"/>
        <!-- Tooth Main Shape with Smile & Sparkle -->
        <path d="M22 6C12 6 8 16 8 28C8 38 12 44 18 56C21 62 26 62 28 54C30 46 34 46 36 54C38 62 43 62 46 56C52 44 56 38 56 28C56 16 52 6 42 6C36 6 34 11 32 11C30 11 28 6 22 6Z" 
              fill="url(#dentaraGrad)" filter="url(#softShadow)"/>
        <!-- Inner Smile highlight -->
        <path d="M22 28C22 34 26 38 32 38C38 34 42 34 42 28" 
              stroke="#FFFFFF" stroke-width="3.5" stroke-linecap="round"/>
        <!-- Eyes (friendly wink or happy smile) -->
        <circle cx="23" cy="22" r="2.5" fill="#FFFFFF"/>
        <circle cx="41" cy="22" r="2.5" fill="#FFFFFF"/>
        <!-- Cheek blush -->
        <circle cx="17" cy="27" r="2" fill="#FFAAA6" fill-opacity="0.8"/>
        <circle cx="47" cy="27" r="2" fill="#FFAAA6" fill-opacity="0.8"/>
        <!-- Sparkle 1 (Top Right) -->
        <path d="M52 10L53.5 14L57.5 15.5L53.5 17L52 21L50.5 17L46.5 15.5L50.5 14L52 10Z" fill="#FFD166"/>
        <!-- Sparkle 2 (Small) -->
        <path d="M12 18L13 20L15 21L13 22L12 24L11 22L9 21L11 20L12 18Z" fill="#FFD166"/>
    </svg>
SVG;

    if (!$with_text) {
        return '<div class="dentara-brand-logo inline-flex items-center">' . $svgIcon . '</div>';
    }

    return <<<HTML
    <div class="dentara-brand-logo inline-flex items-center" style="display:inline-flex;align-items:center;gap:12px;text-decoration:none;">
        {$svgIcon}
        <div class="brand-text" style="display:flex;flex-direction:column;line-height:1.1;">
            <span style="font-family:'Fredoka',sans-serif;font-size:{$s['font']}px;font-weight:700;letter-spacing:1px;color:{$textColor};">DENTARA</span>
            <span style="font-family:'Nunito',sans-serif;font-size:{$s['sub']}px;font-weight:700;color:{$subColor};letter-spacing:0.5px;">DENTAL CLINIC</span>
        </div>
    </div>
HTML;
}

/**
 * Render Maskot "Denta" (Gigi Ceria) SVG Inline
 * Moods: 'happy', 'success', 'thinking', 'alert', 'loading'
 */
function render_mascot(string $mood = 'happy', int $size = 140): string {
    $mascotEyeL = '<circle cx="38" cy="45" r="4.5" fill="#1E293B"/><circle cx="36" cy="43" r="1.5" fill="#FFFFFF"/>';
    $mascotEyeR = '<circle cx="62" cy="45" r="4.5" fill="#1E293B"/><circle cx="60" cy="43" r="1.5" fill="#FFFFFF"/>';
    $mouth = '<path d="M42 58C42 66 50 70 50 70C50 70 58 66 58 58" stroke="#1E293B" stroke-width="4" stroke-linecap="round" fill="#FF6B6B"/>';
    $accessory = '';

    if ($mood === 'success') {
        $mascotEyeL = '<path d="M34 46C36 42 42 42 44 46" stroke="#1E293B" stroke-width="4" stroke-linecap="round"/>';
        $mascotEyeR = '<path d="M56 46C58 42 64 42 66 46" stroke="#1E293B" stroke-width="4" stroke-linecap="round"/>';
        $mouth = '<path d="M40 56C40 68 60 68 60 56Z" fill="#EF4444" stroke="#1E293B" stroke-width="3"/>';
        // Jempol jempolan & bintang
        $accessory = '<path d="M78 28L80 34L86 35L81 39L83 45L78 42L73 45L75 39L70 35L76 34L78 28Z" fill="#FFD166"/>';
    } elseif ($mood === 'alert') {
        $mascotEyeL = '<circle cx="38" cy="45" r="5" fill="#EF4444"/>';
        $mascotEyeR = '<circle cx="62" cy="45" r="5" fill="#EF4444"/>';
        $mouth = '<path d="M42 64C46 58 54 58 58 64" stroke="#1E293B" stroke-width="4" stroke-linecap="round"/>';
        $accessory = '<circle cx="50" cy="18" r="8" fill="#F59E0B"/><text x="47" y="24" fill="#FFFFFF" font-family="Fredoka" font-size="14" font-weight="bold">!</text>';
    } elseif ($mood === 'thinking') {
        $mascotEyeL = '<circle cx="38" cy="43" r="4.5" fill="#1E293B"/>';
        $mascotEyeR = '<circle cx="62" cy="43" r="4.5" fill="#1E293B"/>';
        $mouth = '<ellipse cx="50" cy="62" rx="4" ry="6" fill="#1E293B"/>';
        $accessory = '<circle cx="76" cy="30" r="3" fill="#8B7CF6"/><circle cx="82" cy="24" r="5" fill="#8B7CF6"/><circle cx="90" cy="16" r="7" fill="#8B7CF6"/>';
    }

    return <<<SVG
    <svg width="{$size}" height="{$size}" viewBox="0 0 100 100" fill="none" xmlns="http://www.w3.org/2000/svg" class="denta-mascot mood-{$mood}">
        <defs>
            <linearGradient id="dentaToothGrad" x1="20" y1="10" x2="80" y2="90" gradientUnits="userSpaceOnUse">
                <stop stop-color="#FFFFFF" />
                <stop offset="0.7" stop-color="#F0FDFA" />
                <stop offset="1" stop-color="#CCFBF1" />
            </linearGradient>
            <filter id="dentaShadow" x="-10%" y="-10%" width="120%" height="130%">
                <feDropShadow dx="0" dy="6" stdDeviation="5" flood-color="#0F766E" flood-opacity="0.18"/>
            </filter>
        </defs>
        <!-- Bayangan bawah -->
        <ellipse cx="50" cy="94" rx="30" ry="5" fill="#E2E8F0"/>
        <!-- Badan Gigi Denta -->
        <path d="M35 18C20 18 16 32 16 48C16 64 22 72 30 88C34 94 40 94 43 84C46 74 54 74 57 84C60 94 66 94 70 88C78 72 84 64 84 48C84 32 80 18 65 18C57 18 53 24 50 24C47 24 43 18 35 18Z" 
              fill="url(#dentaToothGrad)" stroke="#2BB5A0" stroke-width="3.5" filter="url(#dentaShadow)"/>
        <!-- Pipi Merah Lembut -->
        <circle cx="26" cy="52" r="5" fill="#FDA4AF" fill-opacity="0.7"/>
        <circle cx="74" cy="52" r="5" fill="#FDA4AF" fill-opacity="0.7"/>
        <!-- Mata & Mulut -->
        {$mascotEyeL}
        {$mascotEyeR}
        {$mouth}
        <!-- Kilauan Gigi Denta (Gleam) -->
        <ellipse cx="28" cy="28" rx="5" ry="3" transform="rotate(-30 28 28)" fill="#FFFFFF"/>
        <!-- Aksesoris Kondisional -->
        {$accessory}
    </svg>
SVG;
}

/**
 * Ambil rincian pasien & perhitungan fee sharing untuk seorang dokter pada periode YYYY-MM
 */
function get_fee_sharing_detail_pasien(PDO $pdo, int $id_dokter, string $periode): array {
    $stmt_dok = $pdo->prepare("
        SELECT d.id_dokter, d.spesialisasi, d.no_str, d.persen_fee, u.nama_lengkap
        FROM dokter d
        JOIN pengguna u ON d.id_pengguna = u.id_pengguna
        WHERE d.id_dokter = ?
        LIMIT 1
    ");
    $stmt_dok->execute([$id_dokter]);
    $dokter = $stmt_dok->fetch();

    $persen_fee = (float)($dokter['persen_fee'] ?? 0);

    $stmt = $pdo->prepare("
        SELECT
            rm.id_rekam,
            rm.tanggal_periksa,
            rm.created_at,
            rm.asesmen,
            p.id_pasien,
            p.no_rm,
            COALESCE(p.nama_pasien, r.nama_tamu, 'Pasien') AS nama_pasien,
            a.id_antrian,
            a.nomor_antrian,
            a.kode_antrian,
            a.nama_ruangan,
            r.kode_booking,
            t.id_tagihan,
            t.status AS status_tagihan,
            t.biaya_konsultasi,
            t.biaya_tindakan,
            t.total_biaya,
            (SELECT pem.no_kuitansi
             FROM pembayaran pem
             WHERE pem.id_tagihan = t.id_tagihan
             ORDER BY pem.id_pembayaran DESC
             LIMIT 1) AS no_kuitansi
        FROM rekam_medis rm
        LEFT JOIN pasien p ON rm.id_pasien = p.id_pasien
        LEFT JOIN antrian a ON rm.id_antrian = a.id_antrian
        LEFT JOIN reservasi r ON a.id_reservasi = r.id_reservasi
        LEFT JOIN tagihan t ON a.id_antrian = t.id_antrian
        WHERE rm.id_dokter = ? AND DATE_FORMAT(rm.tanggal_periksa, '%Y-%m') = ?
        ORDER BY rm.tanggal_periksa DESC, rm.id_rekam DESC
    ");
    $stmt->execute([$id_dokter, $periode]);
    $visits = $stmt->fetchAll();

    $tindakan_by_rekam = [];
    if (!empty($visits)) {
        $rekam_ids = array_map(fn($v) => (int)$v['id_rekam'], $visits);
        $placeholders = implode(',', array_fill(0, count($rekam_ids), '?'));
        $stmt_act = $pdo->prepare("
            SELECT rt.id_rekam, rt.nomor_gigi, rt.jumlah, rt.tarif_saat_itu, l.nama_layanan
            FROM rekam_tindakan rt
            JOIN layanan l ON rt.id_layanan = l.id_layanan
            WHERE rt.id_rekam IN ({$placeholders})
            ORDER BY rt.id ASC
        ");
        $stmt_act->execute($rekam_ids);
        foreach ($stmt_act->fetchAll() as $act) {
            $rid = (int)$act['id_rekam'];
            $qty = max(1, (int)$act['jumlah']);
            $tarif = (float)$act['tarif_saat_itu'];
            $tindakan_by_rekam[$rid][] = [
                'nama_layanan'   => $act['nama_layanan'],
                'nomor_gigi'     => $act['nomor_gigi'],
                'jumlah'         => $qty,
                'tarif_saat_itu' => $tarif,
                'subtotal'       => $qty * $tarif,
            ];
        }
    }

    $summary = [
        'total_ditangani'     => 0,
        'pasien_lunas'        => 0,
        'pasien_belum_lunas'  => 0,
        'omset_lunas'         => 0.0,
        'omset_pending'       => 0.0,
        'nominal_fee_lunas'   => 0.0,
        'nominal_fee_pending' => 0.0,
    ];

    $items = [];
    foreach ($visits as $v) {
        $rid = (int)$v['id_rekam'];
        $tindakan_list = $tindakan_by_rekam[$rid] ?? [];
        $omset = 0.0;
        foreach ($tindakan_list as $tl) {
            $omset += $tl['subtotal'];
        }
        $fee = ($omset * $persen_fee) / 100;
        $is_lunas = ($v['status_tagihan'] === 'lunas');
        $masuk_fee = ($is_lunas && $omset > 0);

        $summary['total_ditangani']++;
        if ($is_lunas) {
            $summary['pasien_lunas']++;
            $summary['omset_lunas'] += $omset;
            $summary['nominal_fee_lunas'] += $fee;
        } else {
            $summary['pasien_belum_lunas']++;
            $summary['omset_pending'] += $omset;
            $summary['nominal_fee_pending'] += $fee;
        }

        $v['tindakan_list'] = $tindakan_list;
        $v['omset_tindakan'] = $omset;
        $v['nominal_fee'] = $fee;
        $v['is_lunas'] = $is_lunas;
        $v['masuk_fee'] = $masuk_fee;
        $items[] = $v;
    }

    return [
        'dokter'  => $dokter ?: null,
        'items'   => $items,
        'summary' => $summary,
    ];
}

/**
 * Ambil rekap fee sharing seluruh dokter pada periode YYYY-MM
 */
function get_fee_sharing_rekap(PDO $pdo, string $periode): array {
    $dokters = $pdo->query("
        SELECT d.id_dokter, u.nama_lengkap, d.spesialisasi, d.persen_fee, d.no_str
        FROM dokter d
        JOIN pengguna u ON d.id_pengguna = u.id_pengguna
        ORDER BY u.nama_lengkap ASC
    ")->fetchAll();

    $stmt_lock = $pdo->prepare("
        SELECT *
        FROM fee_sharing
        WHERE id_dokter = ? AND periode_bulan = ?
        ORDER BY id_fee DESC
        LIMIT 1
    ");

    $result = [];
    foreach ($dokters as $d) {
        $detail = get_fee_sharing_detail_pasien($pdo, (int)$d['id_dokter'], $periode);
        $sum = $detail['summary'];

        $stmt_lock->execute([(int)$d['id_dokter'], $periode]);
        $lock = $stmt_lock->fetch();

        $result[] = [
            'id_dokter'             => (int)$d['id_dokter'],
            'nama_lengkap'          => $d['nama_lengkap'],
            'spesialisasi'          => $d['spesialisasi'],
            'persen_fee'            => (float)$d['persen_fee'],
            'no_str'                => $d['no_str'],
            'jumlah_pasien'         => $sum['pasien_lunas'],
            'total_ditangani'       => $sum['total_ditangani'],
            'pasien_belum_lunas'    => $sum['pasien_belum_lunas'],
            'omset_tindakan'        => $sum['omset_lunas'],
            'omset_pending'         => $sum['omset_pending'],
            'nominal_fee'           => $sum['nominal_fee_lunas'],
            'nominal_fee_pending'   => $sum['nominal_fee_pending'],
            'id_fee'                => $lock['id_fee'] ?? null,
            'nominal_tersimpan'     => $lock['nominal_fee'] ?? null,
            'jumlah_pasien_kunci'   => $lock['jumlah_pasien'] ?? null,
            'locked_at'             => $lock['created_at'] ?? null,
            'detail_pasien'         => $detail['items'],
        ];
    }

    return $result;
}

/**
 * Cek ketersediaan jadwal praktik, cuti, hari libur, dan kuota dokter pada tanggal tertentu
 */
function cek_ketersediaan_jadwal_dokter(PDO $pdo, int $dokter_id, string $tanggal): array {
    if ($dokter_id <= 0 || empty($tanggal)) {
        return ['status' => false, 'message' => 'Parameter dokter dan tanggal wajib diisi.'];
    }
    if ($tanggal < date('Y-m-d')) {
        return ['status' => false, 'message' => 'Tanggal kunjungan tidak boleh di masa lampau.'];
    }

    // 1. Cek Libur Mendadak
    $stmt_libur = $pdo->prepare("SELECT alasan FROM libur_mendadak WHERE tanggal_libur = ? AND status = 'aktif'");
    $stmt_libur->execute([$tanggal]);
    $libur = $stmt_libur->fetchColumn();
    if ($libur) {
        return ['status' => false, 'message' => "Klinik libur pada tanggal " . tanggal_indo($tanggal) . " ({$libur})."];
    }

    // 2. Cek Hari Operasional Klinik
    $hari_map = [
        'Sun' => 'Minggu', 'Mon' => 'Senin', 'Tue' => 'Selasa',
        'Wed' => 'Rabu', 'Thu' => 'Kamis', 'Fri' => 'Jumat', 'Sat' => 'Sabtu'
    ];
    $hari_booking = $hari_map[date('D', strtotime($tanggal))];

    $stmt_klinik = $pdo->prepare("SELECT status FROM jadwal_klinik WHERE hari = ?");
    $stmt_klinik->execute([$hari_booking]);
    $status_klinik = $stmt_klinik->fetchColumn();
    if ($status_klinik === 'Tutup') {
        return ['status' => false, 'message' => "Klinik tutup pada hari {$hari_booking}."];
    }

    // 3. Cek Cuti Dokter
    $stmt_cuti = $pdo->prepare("SELECT alasan FROM cuti_dokter WHERE id_dokter = ? AND ? BETWEEN tanggal_mulai AND tanggal_selesai AND status = 'aktif'");
    $stmt_cuti->execute([$dokter_id, $tanggal]);
    $alasan_cuti = $stmt_cuti->fetchColumn();
    if ($alasan_cuti) {
        return ['status' => false, 'message' => "Dokter sedang cuti pada tanggal tersebut: {$alasan_cuti}."];
    }

    // 4. Cek Jadwal Praktik Dokter
    $stmt_j = $pdo->prepare("SELECT * FROM jadwal_praktik_dokter WHERE id_dokter = ? AND hari = ? AND status = 'aktif' LIMIT 1");
    $stmt_j->execute([$dokter_id, $hari_booking]);
    $jadwal = $stmt_j->fetch();

    if (!$jadwal) {
        return ['status' => false, 'message' => "Dokter tidak memiliki jadwal praktik pada hari {$hari_booking}."];
    }

    // 5. Hitung Kuota Terisi
    $stmt_res = $pdo->prepare("SELECT COUNT(*) FROM reservasi WHERE id_dokter = ? AND tanggal = ? AND status != 'dibatalkan'");
    $stmt_res->execute([$dokter_id, $tanggal]);
    $terisi = (int)$stmt_res->fetchColumn();

    $kuota_total = (int)$jadwal['kuota_per_hari'];
    $sisa = max(0, $kuota_total - $terisi);

    if ($sisa <= 0) {
        return ['status' => false, 'message' => "Kuota antrean dokter tanggal " . tanggal_indo($tanggal) . " sudah penuh ({$terisi}/{$kuota_total})."];
    }

    return [
        'status'      => true,
        'message'     => 'Jadwal tersedia.',
        'hari'        => $hari_booking,
        'jam_mulai'   => substr($jadwal['jam_mulai'], 0, 5),
        'jam_selesai' => substr($jadwal['jam_selesai'], 0, 5),
        'kuota_total' => $kuota_total,
        'terisi'      => $terisi,
        'sisa'        => $sisa,
    ];
}

/**
 * Buat reservasi pasien (dapat dipakai dari form booking pasien maupun auto-booking dokter)
 * @throws Exception jika jadwal tidak tersedia atau data kurang lengkap
 */
function buat_reservasi_pasien(PDO $pdo, array $data): array {
    $id_dokter  = (int)($data['id_dokter'] ?? 0);
    $id_pasien  = !empty($data['id_pasien']) ? (int)$data['id_pasien'] : null;
    $id_layanan = !empty($data['id_layanan']) ? (int)$data['id_layanan'] : null;
    $tanggal    = trim((string)($data['tanggal'] ?? ''));
    $jam        = trim((string)($data['jam'] ?? '09:00:00'));
    $keluhan    = trim((string)($data['keluhan'] ?? ''));
    $nama_tamu  = trim((string)($data['nama_tamu'] ?? ''));
    $no_hp_tamu = trim((string)($data['no_hp_tamu'] ?? ''));
    $sumber     = ($data['sumber'] ?? 'online') === 'walkin' ? 'walkin' : 'online';
    $id_plan    = !empty($data['id_plan']) ? (int)$data['id_plan'] : 0;

    $avail = cek_ketersediaan_jadwal_dokter($pdo, $id_dokter, $tanggal);
    if (!$avail['status']) {
        throw new Exception($avail['message']);
    }

    $kode_booking = generate_kode_booking($pdo);

    $stmt_ins = $pdo->prepare("
        INSERT INTO reservasi (kode_booking, id_pasien, nama_tamu, no_hp_tamu, id_dokter, id_layanan, tanggal, jam, keluhan, status, sumber)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'dikonfirmasi', ?)
    ");
    $stmt_ins->execute([
        $kode_booking,
        $id_pasien,
        $id_pasien ? null : $nama_tamu,
        $id_pasien ? null : $no_hp_tamu,
        $id_dokter,
        $id_layanan,
        $tanggal,
        $jam,
        $keluhan !== '' ? $keluhan : null,
        $sumber,
    ]);
    $id_reservasi = (int)$pdo->lastInsertId();

    if ($id_plan > 0 && $id_pasien) {
        $stmt_tp = $pdo->prepare("
            UPDATE treatment_plan
            SET id_reservasi = ?, status = 'dijalani'
            WHERE id_plan = ? AND id_pasien = ?
        ");
        $stmt_tp->execute([$id_reservasi, $id_plan, $id_pasien]);
    }

    if ($id_pasien && empty($data['skip_default_notif'])) {
        kirim_notifikasi_pasien(
            $pdo,
            $id_pasien,
            'Reservasi Berhasil!',
            "Reservasi Anda berhasil dibuat dengan Kode Booking: {$kode_booking} untuk tanggal " . tanggal_indo($tanggal, true) . " pukul " . substr($jam, 0, 5) . " WIB."
        );
    }

    return [
        'id_reservasi' => $id_reservasi,
        'kode_booking' => $kode_booking,
    ];
}

/**
 * Ambil daftar rencana konsultasi / kontrol lanjutan aktif milik pasien
 */
function get_rencana_kontrol_pasien(PDO $pdo, int $id_pasien): array {
    if ($id_pasien <= 0) {
        return [];
    }
    $stmt = $pdo->prepare("
        SELECT tp.*,
               u.nama_lengkap AS nama_dokter,
               d.spesialisasi,
               res.kode_booking,
               res.tanggal AS tanggal_booking,
               res.jam AS jam_booking,
               res.status AS status_booking
        FROM treatment_plan tp
        JOIN dokter d ON tp.id_dokter = d.id_dokter
        JOIN pengguna u ON d.id_pengguna = u.id_pengguna
        LEFT JOIN reservasi res ON tp.id_reservasi = res.id_reservasi AND res.status != 'dibatalkan'
        WHERE tp.id_pasien = ?
          AND tp.status IN ('direncanakan', 'dijalani')
          AND (res.id_reservasi IS NULL OR res.status != 'selesai')
        ORDER BY (tp.tanggal_kontrol_berikut IS NULL) ASC, tp.tanggal_kontrol_berikut ASC, tp.id_plan DESC
    ");
    $stmt->execute([$id_pasien]);
    return $stmt->fetchAll();
}

/**
 * Tentukan kode dokter, kode ruangan, nama ruangan, dan prefix kode antrean (mis. R1B)
 * berdasarkan jadwal praktik aktif dokter pada hari dari $tanggal, fallback ke ruang default dokter.
 */
function resolve_info_ruang_dokter(PDO $pdo, int $id_dokter, ?string $tanggal = null, ?string $jam = null): array {
    $stmtDoc = $pdo->prepare("
        SELECT d.id_dokter, d.kode_dokter, d.kode_ruangan_default, d.ruangan_default, u.nama_lengkap
        FROM dokter d
        JOIN pengguna u ON d.id_pengguna = u.id_pengguna
        WHERE d.id_dokter = ?
        LIMIT 1
    ");
    $stmtDoc->execute([$id_dokter]);
    $doc = $stmtDoc->fetch();

    $kode_dokter = strtoupper(trim((string)($doc['kode_dokter'] ?? '')));
    if ($kode_dokter === '' && !empty($doc['nama_lengkap'])) {
        $cleanName = preg_replace('/,.*$/', '', (string)$doc['nama_lengkap']);
        $cleanName = trim((string)preg_replace('/^(?:drg?\.?|prof\.?)\s+/i', '', $cleanName));
        $kode_dokter = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $cleanName), 0, 1)) ?: 'D';
    }
    if ($kode_dokter === '') {
        $kode_dokter = 'D' . max(1, $id_dokter);
    }

    $kode_ruangan = strtoupper(trim((string)($doc['kode_ruangan_default'] ?? ''))) ?: 'R1';
    $nama_ruangan = trim((string)($doc['ruangan_default'] ?? '')) ?: 'Ruang 1';

    $tgl = $tanggal ?: date('Y-m-d');
    $ts = strtotime($tgl);
    if ($ts !== false && $id_dokter > 0) {
        $hari_map = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
        $hari = $hari_map[(int)date('w', $ts)] ?? 'Senin';
        $stmtJadwal = $pdo->prepare("
            SELECT kode_ruangan, nama_ruangan, jam_mulai, jam_selesai
            FROM jadwal_praktik_dokter
            WHERE id_dokter = ? AND hari = ? AND status = 'aktif'
            ORDER BY jam_mulai ASC, id_jadwal ASC
        ");
        $stmtJadwal->execute([$id_dokter, $hari]);
        $jadwals = $stmtJadwal->fetchAll();

        if (!empty($jadwals)) {
            $chosen = $jadwals[0];
            $jamCheck = $jam ? substr(trim($jam), 0, 5) : '';
            if ($jamCheck !== '') {
                foreach ($jadwals as $row) {
                    $mulai = substr((string)$row['jam_mulai'], 0, 5);
                    $selesai = substr((string)$row['jam_selesai'], 0, 5);
                    if ($jamCheck >= $mulai && $jamCheck <= $selesai) {
                        $chosen = $row;
                        break;
                    }
                }
            }
            if (trim((string)($chosen['kode_ruangan'] ?? '')) !== '') {
                $kode_ruangan = strtoupper(trim((string)$chosen['kode_ruangan']));
            }
            if (trim((string)($chosen['nama_ruangan'] ?? '')) !== '') {
                $nama_ruangan = trim((string)$chosen['nama_ruangan']);
            }
        }
    }

    return [
        'kode_dokter'  => $kode_dokter,
        'kode_ruangan' => $kode_ruangan,
        'nama_ruangan' => $nama_ruangan,
        'prefix'       => $kode_ruangan . $kode_dokter,
    ];
}

/**
 * Format tampilan kode antrean: prioritaskan snapshot kode_antrian (mis. R1B-001).
 */
function format_kode_antrian(?string $kode_antrian_snapshot, int $nomor_antrian, string $fallback_prefix = 'A'): string {
    $snap = trim((string)$kode_antrian_snapshot);
    if ($snap !== '') {
        return $snap;
    }
    $prefix = strtoupper(trim($fallback_prefix)) ?: 'A';
    return $prefix . '-' . sprintf('%03d', max(0, $nomor_antrian));
}

/**
 * Sarankan kode inisial dokter yang unik dari nama lengkap (mengabaikan gelar drg./dr./Sp.*).
 */
function suggest_kode_dokter(PDO $pdo, string $nama_lengkap, int $exclude_id_dokter = 0): string {
    $clean = preg_replace('/,.*$/', '', $nama_lengkap);
    $clean = preg_replace('/\b(?:drg?|prof)\b\.?/i', '', (string)$clean);
    preg_match_all('/[A-Za-z]+/', (string)$clean, $matches);
    $words = $matches[0] ?? [];

    $candidates = [];
    if (!empty($words)) {
        $first = strtoupper($words[0]);
        $candidates[] = substr($first, 0, 1);
        if (isset($words[1])) {
            $candidates[] = substr($first, 0, 1) . strtoupper(substr($words[1], 0, 1));
        }
        if (strlen($first) >= 2) {
            $candidates[] = substr($first, 0, 2);
        }
        if (strlen($first) >= 3) {
            $candidates[] = substr($first, 0, 3);
        }
    }
    if (empty($candidates)) {
        $candidates[] = 'D';
    }

    $base = $candidates[0];
    for ($i = 1; $i <= 99; $i++) {
        $candidates[] = $base . $i;
    }

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM dokter WHERE kode_dokter = ? AND id_dokter != ?");
    foreach (array_values(array_unique($candidates)) as $cand) {
        $cand = substr(strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $cand)), 0, 10);
        if ($cand === '') continue;
        $stmt->execute([$cand, $exclude_id_dokter]);
        if ((int)$stmt->fetchColumn() === 0) {
            return $cand;
        }
    }

    return 'D' . time();
}

/**
 * Format label bidang praktik / spesialisasi dokter gigi sesuai standar Indonesia (PDGI/KKI).
 * Dokter gigi umum/non-spesialis ditampilkan sebagai "Dokter Gigi" (bukan "Spesialis Umum").
 */
function format_spesialisasi_dokter(?string $spesialisasi, bool $withPrefix = true): string {
    $sp = trim((string)$spesialisasi);
    if (
        $sp === '' ||
        strcasecmp($sp, 'Umum') === 0 ||
        strcasecmp($sp, 'Dokter Gigi') === 0 ||
        strcasecmp($sp, 'Dokter Gigi Umum') === 0 ||
        strcasecmp($sp, 'Spesialis Umum') === 0
    ) {
        return 'Dokter Gigi';
    }
    if (!$withPrefix) {
        return $sp;
    }
    if (stripos($sp, 'Spesialis ') === 0) {
        return $sp;
    }
    return 'Spesialis ' . $sp;
}

/**
 * Format nama dokter gigi agar tidak terjadi duplikasi gelar seperti "Dr. drg. ...".
 */
function format_nama_dokter(?string $nama): string {
    $clean = trim((string)$nama);
    if ($clean === '') {
        return 'Dokter Gigi';
    }
    if (preg_match('/^(?:drg?\.?|prof\.?)\s+/i', $clean)) {
        return $clean;
    }
    return 'drg. ' . $clean;
}

/**
 * Resolve asset gambar lokal berdasarkan basename tanpa ekstensi (.jpg / .webp / .png / .svg)
 */
function resolve_local_media_asset(string $relativeWithoutExt, string $fallbackRelative): string {
    $baseDir = __DIR__ . '/../';
    foreach (['jpg', 'jpeg', 'webp', 'png', 'svg'] as $ext) {
        $candidate = $relativeWithoutExt . '.' . $ext;
        if (is_file($baseDir . $candidate)) {
            return base_url($candidate);
        }
    }
    return base_url($fallbackRelative);
}

/**
 * Resolve URL gambar untuk kartu Layanan Medis Gigi (fallback cerdas per nama/kategori)
 */
function get_layanan_image(array $layanan): string {
    $nama = strtolower((string)($layanan['nama_layanan'] ?? ''));
    $kat  = strtolower((string)($layanan['kategori'] ?? ''));

    $slug = 'layanan-checkup';
    if (strpos($nama, 'scaling') !== false || strpos($nama, 'karang') !== false) {
        $slug = 'layanan-scaling';
    } elseif (strpos($nama, 'fluoride') !== false) {
        $slug = 'layanan-fluoride';
    } elseif (strpos($nama, 'check-up') !== false || strpos($nama, 'konsultasi') !== false) {
        $slug = 'layanan-checkup';
    } elseif (strpos($nama, 'tambal') !== false || strpos($nama, 'komposit') !== false) {
        $slug = 'layanan-tambal';
    } elseif (strpos($nama, 'saluran akar') !== false || strpos($nama, 'psa') !== false) {
        $slug = 'layanan-psa';
    } elseif (strpos($nama, 'crown') !== false || strpos($nama, 'mahkota') !== false || strpos($nama, 'zirconia') !== false) {
        $slug = 'layanan-crown';
    } elseif ($kat === 'ortodonti' || strpos($nama, 'behel') !== false || strpos($nama, 'kawat') !== false) {
        $slug = 'layanan-ortodonti';
    } elseif ($kat === 'bedah' || strpos($nama, 'odontektomi') !== false || strpos($nama, 'pencabutan gigi dewasa') !== false) {
        $slug = 'layanan-bedah';
    } elseif ($kat === 'anak' || strpos($nama, 'anak') !== false || strpos($nama, 'susu') !== false || strpos($nama, 'sealant') !== false) {
        $slug = 'layanan-anak';
    } elseif ($kat === 'konservasi') {
        $slug = 'layanan-tambal';
    } elseif ($kat === 'preventif') {
        $slug = 'layanan-scaling';
    }

    return resolve_local_media_asset('assets/img/layanan/' . $slug, 'assets/img/layanan/layanan-scaling.jpg');
}

/**
 * Resolve URL gambar untuk kartu Artikel / Berita Edukasi (prioritaskan kolom DB `gambar`, fallback per slug/judul)
 */
function get_artikel_image(array $artikel): string {
    $gambar = trim((string)($artikel['gambar'] ?? ''));
    if ($gambar !== '') {
        if (preg_match('/^https?:\/\//i', $gambar)) {
            return $gambar;
        }
        $clean = ltrim($gambar, '/');
        if (is_file(__DIR__ . '/../' . $clean)) {
            return base_url($clean);
        }
    }

    $hay = strtolower((string)($artikel['slug'] ?? '') . ' ' . (string)($artikel['judul'] ?? ''));
    $slug = 'artikel-sikat-gigi';
    if (strpos($hay, 'anak') !== false) {
        $slug = 'artikel-anak-gigi';
    } elseif (strpos($hay, 'saluran') !== false || strpos($hay, 'cabut') !== false || strpos($hay, 'psa') !== false) {
        $slug = 'artikel-saluran-akar';
    } elseif (strpos($hay, 'karang') !== false || strpos($hay, 'scaling') !== false) {
        $slug = 'artikel-scaling-karang';
    }

    return resolve_local_media_asset('assets/img/artikel/' . $slug, 'assets/img/artikel/artikel-sikat-gigi.jpg');
}

/**
 * Pastikan tabel event_klinik & event_blast_log tersedia dan terisi contoh event awal (1x saja).
 */
function ensure_event_tables(PDO $pdo): void {
    static $initialized = false;
    if ($initialized) {
        return;
    }
    $initialized = true;

    $existedBefore = (bool)$pdo->query("SHOW TABLES LIKE 'event_klinik'")->fetchColumn();

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS event_klinik (
            id_event INT(11) NOT NULL AUTO_INCREMENT,
            judul VARCHAR(200) NOT NULL,
            kategori VARCHAR(60) NOT NULL DEFAULT 'Edukasi & Promo',
            deskripsi TEXT NOT NULL,
            tanggal_event DATE NOT NULL,
            jam_mulai TIME NOT NULL DEFAULT '09:00:00',
            jam_selesai TIME DEFAULT NULL,
            lokasi VARCHAR(200) NOT NULL DEFAULT 'Klinik Gigi DENTARA',
            kuota INT(11) DEFAULT NULL,
            gambar VARCHAR(255) DEFAULT NULL,
            cta_label VARCHAR(80) NOT NULL DEFAULT 'Daftar Sekarang',
            cta_url VARCHAR(255) DEFAULT NULL,
            status ENUM('aktif','draft','selesai') NOT NULL DEFAULT 'aktif',
            last_blast_at DATETIME DEFAULT NULL,
            last_blast_notif INT(11) NOT NULL DEFAULT 0,
            last_blast_email INT(11) NOT NULL DEFAULT 0,
            created_by INT(11) DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id_event),
            KEY idx_event_status_tanggal (status, tanggal_event)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS event_blast_log (
            id_blast INT(11) NOT NULL AUTO_INCREMENT,
            id_event INT(11) NOT NULL,
            dikirim_oleh INT(11) DEFAULT NULL,
            kanal ENUM('keduanya','notifikasi','email') NOT NULL DEFAULT 'keduanya',
            jumlah_notifikasi INT(11) NOT NULL DEFAULT 0,
            jumlah_email_target INT(11) NOT NULL DEFAULT 0,
            jumlah_email_terkirim INT(11) NOT NULL DEFAULT 0,
            daftar_email TEXT DEFAULT NULL,
            subjek VARCHAR(255) NOT NULL,
            ringkasan_pesan TEXT NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id_blast),
            KEY idx_blast_event (id_event)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    if (!$existedBefore && (int)$pdo->query("SELECT COUNT(*) FROM event_klinik")->fetchColumn() === 0) {
        $stmtSeed = $pdo->prepare("
            INSERT INTO event_klinik
                (judul, kategori, deskripsi, tanggal_event, jam_mulai, jam_selesai, lokasi, kuota, gambar, cta_label, cta_url, status)
            VALUES
                (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'aktif')
        ");

        $stmtSeed->execute([
            'Kids Dental Fun Day & Cek Gigi Gratis Anak',
            'Kids Dental Day',
            'Ajak si kecil mengenal perawatan gigi tanpa rasa takut bersama tim dokter spesialis gigi anak DENTARA. Termasuk pemeriksaan gigi ringan gratis, edukasi menyikat gigi seru, dan suvenir menarik.',
            date('Y-m-d', strtotime('+5 days')),
            '09:00:00',
            '13:00:00',
            'Ruang Edukasi & Poli Anak DENTARA',
            40,
            'assets/img/artikel/artikel-anak-gigi.jpg',
            'Daftar Event',
            null
        ]);

        $stmtSeed->execute([
            'Open House Scaling & Konsultasi Behel Akhir Tahun',
            'Promo Spesial',
            'Konsultasi langsung rencana pemasangan behel dan pemeriksaan karang gigi bersama dokter gigi DENTARA dengan potongan khusus peserta event serta cek kondisi gigi menyeluruh.',
            date('Y-m-d', strtotime('+14 days')),
            '08:30:00',
            '15:00:00',
            'Klinik Gigi DENTARA Dago',
            50,
            'assets/img/layanan/layanan-scaling.jpg',
            'Daftar Event',
            null
        ]);

        $pdo->prepare("
            INSERT INTO event_klinik
                (judul, kategori, deskripsi, tanggal_event, jam_mulai, jam_selesai, lokasi, kuota, gambar, cta_label, cta_url, status)
            VALUES
                (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'selesai')
        ")->execute([
            'Seminar Kesehatan Gusi & Senyum Sehat Keluarga',
            'Seminar & Edukasi',
            'Sesi edukasi interaktif bersama dokter gigi DENTARA mengenai pencegahan radang gusi, perawatan kesehatan mulut keluarga, serta konsultasi tanya-jawab langsung.',
            date('Y-m-d', strtotime('-10 days')),
            '09:00:00',
            '12:00:00',
            'Ruang Edukasi DENTARA Dago',
            45,
            'assets/img/artikel/artikel-saluran-akar.jpg',
            'Daftar Event',
            null
        ]);
    }

    // Otomatis tandai event aktif yang tanggalnya sudah lewat menjadi 'selesai'
    $pdo->exec("UPDATE event_klinik SET status = 'selesai' WHERE status = 'aktif' AND tanggal_event < CURDATE()");
}

/**
 * Resolve URL gambar untuk Event Klinik (prioritas kolom `gambar`, fallback kategori/judul).
 */
function get_event_image(array $event): string {
    $gambar = trim((string)($event['gambar'] ?? ''));
    if ($gambar !== '') {
        if (preg_match('/^https?:\/\//i', $gambar)) {
            return $gambar;
        }
        $clean = ltrim($gambar, '/');
        if (is_file(__DIR__ . '/../' . $clean)) {
            return base_url($clean);
        }
    }

    $hay = strtolower((string)($event['kategori'] ?? '') . ' ' . (string)($event['judul'] ?? ''));
    if (strpos($hay, 'anak') !== false || strpos($hay, 'kids') !== false) {
        return resolve_local_media_asset('assets/img/artikel/artikel-anak-gigi', 'assets/img/artikel/artikel-anak-gigi.jpg');
    }
    if (strpos($hay, 'behel') !== false || strpos($hay, 'ortodonti') !== false) {
        return resolve_local_media_asset('assets/img/layanan/layanan-ortodonti', 'assets/img/layanan/layanan-ortodonti.jpg');
    }
    if (strpos($hay, 'scaling') !== false || strpos($hay, 'karang') !== false) {
        return resolve_local_media_asset('assets/img/layanan/layanan-scaling', 'assets/img/layanan/layanan-scaling.jpg');
    }
    if (strpos($hay, 'seminar') !== false || strpos($hay, 'edukasi') !== false || strpos($hay, 'talkshow') !== false) {
        return resolve_local_media_asset('assets/img/artikel/artikel-saluran-akar', 'assets/img/artikel/artikel-saluran-akar.jpg');
    }
    return resolve_local_media_asset('assets/img/layanan/layanan-checkup', 'assets/img/layanan/layanan-checkup.jpg');
}

/**
 * Bangun tautan WhatsApp resmi klinik dengan pesan pendaftaran event otomatis.
 */
function get_event_whatsapp_url(array $event, array $klinik = []): string {
    $rawWa = preg_replace('/[^0-9]/', '', (string)($klinik['whatsapp'] ?? '6281234567890'));
    if ($rawWa === '') {
        $rawWa = '6281234567890';
    } elseif (strpos($rawWa, '0') === 0) {
        $rawWa = '62' . substr($rawWa, 1);
    }

    $clinicName = trim((string)($klinik['nama_klinik'] ?? 'DENTARA'));
    $tgl = !empty($event['tanggal_event']) ? tanggal_indo($event['tanggal_event'], true) : '';
    $jam = !empty($event['jam_mulai']) ? substr((string)$event['jam_mulai'], 0, 5) . ' WIB' : '';
    $judul = trim((string)($event['judul'] ?? 'Event Klinik'));

    $msg = "Halo Admin {$clinicName}, saya ingin mendaftar event \"{$judul}\""
        . ($tgl !== '' ? " pada {$tgl}" : '')
        . ($jam !== '' ? " pukul {$jam}" : '')
        . ". Mohon info pendaftarannya ya.";

    return 'https://wa.me/' . $rawWa . '?text=' . rawurlencode($msg);
}

/**
 * Kirim email blast HTML ke daftar email pelanggan dan kembalikan ringkasan hasil pengiriman.
 */
function kirim_email_blast_event(array $event, array $klinik, array $emailList, string $subjek, string $pesanBody): array {
    $seen = [];
    $validEmails = [];
    foreach ($emailList as $raw) {
        $addr = trim((string)$raw);
        $key = strtolower($addr);
        if ($addr === '' || isset($seen[$key]) || !filter_var($addr, FILTER_VALIDATE_EMAIL)) {
            continue;
        }
        $seen[$key] = true;
        $validEmails[] = $addr;
    }

    $clinicName = trim((string)($klinik['nama_klinik'] ?? 'DENTARA Dental Care'));
    $rawFromEmail = trim((string)($klinik['email'] ?? 'no-reply@dentara.id'));
    $fromEmail = filter_var($rawFromEmail, FILTER_VALIDATE_EMAIL) ? $rawFromEmail : 'no-reply@dentara.id';

    $ctaHref = get_event_whatsapp_url($event, $klinik);
    $ctaText = 'Daftar Event via WhatsApp';

    $tglLabel = !empty($event['tanggal_event']) ? tanggal_indo($event['tanggal_event'], true) : '-';
    $jamMulai = !empty($event['jam_mulai']) ? substr((string)$event['jam_mulai'], 0, 5) : '09:00';
    $jamSelesai = !empty($event['jam_selesai']) ? substr((string)$event['jam_selesai'], 0, 5) : '';
    $waktuLabel = $jamMulai . ($jamSelesai !== '' ? ' - ' . $jamSelesai : '') . ' WIB';
    $lokasiLabel = trim((string)($event['lokasi'] ?? 'Klinik Gigi DENTARA'));
    $kuotaVal = (int)($event['kuota'] ?? 0);
    $kuotaHtml = $kuotaVal > 0 ? '<br><strong>Kuota Peserta:</strong> ' . $kuotaVal . ' Orang' : '';

    $pesanHtml = nl2br(e($pesanBody));
    $htmlBody = '<!DOCTYPE html><html lang="id"><head><meta charset="UTF-8"><title>' . e($subjek) . '</title></head>'
        . '<body style="margin:0;padding:24px;background:#F1F5F9;font-family:Arial,Helvetica,sans-serif;color:#1E293B;">'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;margin:0 auto;background:#FFFFFF;border-radius:16px;overflow:hidden;border:1px solid #E2E8F0;">'
        . '<tr><td style="padding:24px 28px;background:linear-gradient(135deg,#2BB5A0 0%,#0F766E 100%);color:#FFFFFF;">'
        . '<div style="font-size:12px;font-weight:700;letter-spacing:1px;text-transform:uppercase;opacity:0.9;">Undangan Event Spesial</div>'
        . '<h1 style="margin:6px 0 0;font-size:22px;line-height:1.3;">' . e($event['judul'] ?? $subjek) . '</h1>'
        . '</td></tr>'
        . '<tr><td style="padding:24px 28px;font-size:14px;line-height:1.65;">'
        . '<div style="background:#F0FDFA;border:1px solid #99F6E4;border-radius:12px;padding:14px 16px;margin-bottom:18px;font-size:13.5px;color:#0F172A;">'
        . '<strong>Tanggal:</strong> ' . e($tglLabel)
        . '<br><strong>Waktu:</strong> ' . e($waktuLabel)
        . '<br><strong>Lokasi:</strong> ' . e($lokasiLabel)
        . $kuotaHtml
        . '</div>'
        . '<p style="margin:0 0 20px;">' . $pesanHtml . '</p>'
        . '<div style="text-align:center;margin:24px 0 8px;">'
        . '<a href="' . e($ctaHref) . '" style="display:inline-block;padding:12px 24px;border-radius:999px;background:#2BB5A0;color:#FFFFFF;font-weight:700;text-decoration:none;font-size:14px;">' . e($ctaText) . '</a>'
        . '</div>'
        . '</td></tr>'
        . '<tr><td style="padding:16px 28px;background:#F8FAFC;border-top:1px solid #E2E8F0;font-size:12px;color:#64748B;">'
        . e($clinicName) . ' &bull; ' . e($klinik['alamat'] ?? '')
        . '</td></tr>'
        . '</table></body></html>';

    $encodedSubject = '=?UTF-8?B?' . base64_encode($subjek) . '?=';
    $headers = implode("\r\n", [
        'MIME-Version: 1.0',
        'Content-Type: text/html; charset=UTF-8',
        'From: ' . str_replace(["\r", "\n"], '', $clinicName) . ' <' . $fromEmail . '>',
        'Reply-To: ' . $fromEmail,
        'X-Mailer: DENTARA-EventBlast/1.0',
    ]);

    $sent = 0;
    $logged = 0;
    $details = [];
    foreach ($validEmails as $addr) {
        $ok = @mail($addr, $encodedSubject, $htmlBody, $headers);
        if ($ok) {
            $sent++;
        } else {
            $logged++;
        }
        $details[] = [
            'email'  => $addr,
            'status' => $ok ? 'terkirim' : 'antrean_lokal',
        ];
    }

    return [
        'target'          => count($validEmails),
        'sent'            => $sent,
        'fallback_logged' => $logged,
        'emails'          => $details,
    ];
}

/**
 * Pastikan tabel rating_kunjungan & keluhan_dokter tersedia dan terisi contoh awal (1x saja).
 */
function ensure_rating_keluhan_tables(PDO $pdo): void {
    static $initialized = false;
    if ($initialized) {
        return;
    }
    $initialized = true;

    $existedRating  = (bool)$pdo->query("SHOW TABLES LIKE 'rating_kunjungan'")->fetchColumn();
    $existedKeluhan = (bool)$pdo->query("SHOW TABLES LIKE 'keluhan_dokter'")->fetchColumn();

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS rating_kunjungan (
            id_rating INT(11) NOT NULL AUTO_INCREMENT,
            id_reservasi INT(11) NOT NULL,
            id_pasien INT(11) NOT NULL,
            id_dokter INT(11) NOT NULL,
            rating TINYINT(1) NOT NULL,
            ulasan TEXT DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id_rating),
            UNIQUE KEY uq_rating_reservasi (id_reservasi),
            KEY idx_rating_dokter (id_dokter),
            KEY idx_rating_pasien (id_pasien)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS keluhan_dokter (
            id_keluhan INT(11) NOT NULL AUTO_INCREMENT,
            id_reservasi INT(11) NOT NULL,
            id_pasien INT(11) NOT NULL,
            id_dokter INT(11) NOT NULL,
            id_rating INT(11) DEFAULT NULL,
            kategori VARCHAR(80) NOT NULL DEFAULT 'Pelayanan Dokter',
            isi_keluhan TEXT NOT NULL,
            status ENUM('baru','diproses','selesai') NOT NULL DEFAULT 'baru',
            tanggapan_admin TEXT DEFAULT NULL,
            ditanggapi_oleh INT(11) DEFAULT NULL,
            ditanggapi_at DATETIME DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id_keluhan),
            KEY idx_keluhan_status (status),
            KEY idx_keluhan_dokter (id_dokter),
            KEY idx_keluhan_reservasi (id_reservasi)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    if (!$existedRating && (int)$pdo->query("SELECT COUNT(*) FROM rating_kunjungan")->fetchColumn() === 0) {
        $doneVisits = $pdo->query("
            SELECT id_reservasi, id_pasien, id_dokter
            FROM reservasi
            WHERE status = 'selesai' AND id_pasien IS NOT NULL
            ORDER BY tanggal DESC, id_reservasi DESC
            LIMIT 2
        ")->fetchAll();
        $sampleReviews = [
            'Pelayanan dokter sangat ramah, penjelasan detail, dan proses perawatan nyaman tanpa rasa sakit.',
            'Klinik bersih, dokter sabar menjawab semua pertanyaan, dan hasilnya sangat rapi.',
        ];
        $stmtSeedR = $pdo->prepare("
            INSERT IGNORE INTO rating_kunjungan (id_reservasi, id_pasien, id_dokter, rating, ulasan)
            VALUES (?, ?, ?, 5, ?)
        ");
        foreach ($doneVisits as $idx => $v) {
            $stmtSeedR->execute([
                (int)$v['id_reservasi'],
                (int)$v['id_pasien'],
                (int)$v['id_dokter'],
                $sampleReviews[$idx] ?? $sampleReviews[0],
            ]);
        }
    }

    if (!$existedKeluhan && (int)$pdo->query("SELECT COUNT(*) FROM keluhan_dokter")->fetchColumn() === 0) {
        $oldVisit = $pdo->query("
            SELECT id_reservasi, id_pasien, id_dokter
            FROM reservasi
            WHERE status = 'selesai' AND id_pasien IS NOT NULL
            ORDER BY tanggal ASC, id_reservasi ASC
            LIMIT 1
        ")->fetch();
        if ($oldVisit) {
            $stmtSeedK = $pdo->prepare("
                INSERT INTO keluhan_dokter (id_reservasi, id_pasien, id_dokter, id_rating, kategori, isi_keluhan, status)
                VALUES (?, ?, ?, NULL, 'Ketepatan Waktu', 'Waktu tunggu masuk ruangan kemarin sedikit lebih lama dari jadwal yang tertera, mohon penjadwalan bisa lebih tepat waktu.', 'baru')
            ");
            $stmtSeedK->execute([
                (int)$oldVisit['id_reservasi'],
                (int)$oldVisit['id_pasien'],
                (int)$oldVisit['id_dokter'],
            ]);
        }
    }
}

