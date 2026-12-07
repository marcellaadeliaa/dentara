<?php
/**
 * DENTARA - Portal Apoteker: Antrean Resep Elektronik
 * File: apoteker/antrean_resep.php
 */

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout_staff.php';

require_role(['apoteker', 'admin']);

// Handle Status Updates
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        set_flash('error', 'Token Keamanan Kadaluarsa', 'Silakan coba beberapa saat lagi.');
        header('Location: ' . base_url('apoteker/antrean_resep.php'));
        exit;
    }

    $action = $_POST['action'] ?? '';
    $id_resep = (int)($_POST['id_resep'] ?? 0);
    $catatan = trim($_POST['catatan_apoteker'] ?? '');

    if ($id_resep > 0) {
        try {
            if ($action === 'siapkan') {
                $stmt = $pdo->prepare("UPDATE resep SET status = 'disiapkan', updated_at = CURRENT_TIMESTAMP WHERE id_resep = ?");
                $stmt->execute([$id_resep]);
                catat_log($pdo, 'Mulai Siapkan Resep', "Resep #$id_resep mulai disiapkan");
                set_flash('info', 'Resep Disiapkan', 'Status resep telah diubah menjadi Disiapkan.');
            } elseif ($action === 'selesai') {
                $pdo->beginTransaction();

                // 1. Ambil detail obat dalam resep ini (lock row stok)
                $stmt_items = $pdo->prepare("
                    SELECT rd.id_obat, rd.jumlah, o.nama_obat, o.stok, o.satuan
                    FROM resep_detail rd
                    JOIN obat o ON rd.id_obat = o.id_obat
                    WHERE rd.id_resep = ?
                    FOR UPDATE
                ");
                $stmt_items->execute([$id_resep]);
                $items = $stmt_items->fetchAll();

                // 2. Validasi & kurangi stok obat
                foreach ($items as $item) {
                    if ((int)$item['stok'] < (int)$item['jumlah']) {
                        throw new Exception("Stok {$item['nama_obat']} tidak mencukupi (tersedia {$item['stok']} {$item['satuan']}, dibutuhkan {$item['jumlah']} {$item['satuan']}).");
                    }
                    $stmt_stok = $pdo->prepare("UPDATE obat SET stok = stok - ? WHERE id_obat = ?");
                    $stmt_stok->execute([(int)$item['jumlah'], (int)$item['id_obat']]);
                }

                // 3. Update status resep
                $stmt_up = $pdo->prepare("UPDATE resep SET status = 'selesai', updated_at = CURRENT_TIMESTAMP WHERE id_resep = ?");
                $stmt_up->execute([$id_resep]);

                $pdo->commit();
                catat_log($pdo, 'Selesai Siapkan Resep', "Resep #$id_resep selesai dan stok obat dipotong");
                set_flash('success', 'Resep Selesai', 'Resep berhasil diselesaikan dan stok obat otomatis dipotong.');
            } elseif ($action === 'kembalikan') {
                if (empty($catatan)) {
                    set_flash('warning', 'Alasan Diperlukan', 'Harap masukkan alasan pengembalian resep ke dokter.');
                } else {
                    $stmt = $pdo->prepare("UPDATE resep SET status = 'dikembalikan', catatan_apoteker = ?, updated_at = CURRENT_TIMESTAMP WHERE id_resep = ?");
                    $stmt->execute([$catatan, $id_resep]);
                    catat_log($pdo, 'Kembalikan Resep', "Resep #$id_resep dikembalikan ke dokter: $catatan");
                    set_flash('warning', 'Resep Dikembalikan', 'Resep telah dikembalikan ke dokter untuk konfirmasi ulang.');
                }
            }
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            set_flash('error', 'Gagal Memproses', $e->getMessage());
        }
    }
    $return_query = '';
    if (!empty($_POST['return_query'])) {
        parse_str((string)$_POST['return_query'], $parsed_q);
        $allowed_keys = ['status', 'periode', 'tanggal', 'dokter', 'khusus', 'q'];
        $clean_q = [];
        foreach ($allowed_keys as $k) {
            if (isset($parsed_q[$k]) && is_string($parsed_q[$k]) && $parsed_q[$k] !== '') {
                $clean_q[$k] = $parsed_q[$k];
            }
        }
        if (!empty($clean_q)) {
            $return_query = '?' . http_build_query($clean_q);
        }
    }
    header('Location: ' . base_url('apoteker/antrean_resep.php' . $return_query));
    exit;
}

render_staff_layout('Antrean Resep Farmasi', function() {
    global $pdo;

    $today = date('Y-m-d');

    // Parameter Filter Apoteker
    $allowed_status = ['', 'aktif', 'antrean', 'disiapkan', 'selesai', 'dikembalikan'];
    $filter_status  = trim((string)($_GET['status'] ?? ''));
    if (!in_array($filter_status, $allowed_status, true)) {
        $filter_status = '';
    }

    $allowed_periode = ['hari_ini', '7_hari', 'semua', 'tanggal'];
    $filter_tanggal_raw = trim((string)($_GET['tanggal'] ?? ''));
    $filter_tanggal = preg_match('/^\d{4}-\d{2}-\d{2}$/', $filter_tanggal_raw) ? $filter_tanggal_raw : '';
    $filter_periode = trim((string)($_GET['periode'] ?? ''));
    if (!in_array($filter_periode, $allowed_periode, true)) {
        $filter_periode = $filter_tanggal !== '' ? 'tanggal' : 'hari_ini';
    }
    if ($filter_periode === 'tanggal' && $filter_tanggal === '') {
        $filter_tanggal = $today;
    }

    $filter_dokter = max(0, (int)($_GET['dokter'] ?? 0));
    $allowed_khusus = ['', 'prioritas', 'alergi'];
    $filter_khusus = trim((string)($_GET['khusus'] ?? ''));
    if (!in_array($filter_khusus, $allowed_khusus, true)) {
        $filter_khusus = '';
    }
    $filter_q = trim((string)($_GET['q'] ?? ''));

    $has_active_filter = ($filter_status !== '' || $filter_periode !== 'hari_ini' || $filter_dokter > 0 || $filter_khusus !== '' || $filter_q !== '');

    // Helper bangun query string untuk tab/pill & redirect POST
    $base_filter_params = [
        'periode' => $filter_periode,
        'tanggal' => $filter_periode === 'tanggal' ? $filter_tanggal : '',
        'dokter'  => $filter_dokter > 0 ? (string)$filter_dokter : '',
        'khusus'  => $filter_khusus,
        'q'       => $filter_q,
        'status'  => $filter_status,
    ];
    $build_filter_url = static function(array $overrides = []) use ($base_filter_params): string {
        $merged = array_merge($base_filter_params, $overrides);
        $clean = [];
        foreach ($merged as $k => $v) {
            if ($v === '' || $v === null) continue;
            if ($k === 'periode' && $v === 'hari_ini') continue;
            if ($k === 'tanggal' && ($merged['periode'] ?? 'hari_ini') !== 'tanggal') continue;
            $clean[$k] = $v;
        }
        $qs = http_build_query($clean);
        return base_url('apoteker/antrean_resep.php' . ($qs !== '' ? '?' . $qs : ''));
    };
    $current_query_str = http_build_query(array_filter($base_filter_params, static fn($v) => $v !== ''));

    // Ambil daftar dokter aktif untuk dropdown filter
    $dokters_list = $pdo->query("
        SELECT d.id_dokter, u.nama_lengkap
        FROM dokter d
        JOIN pengguna u ON d.id_pengguna = u.id_pengguna
        WHERE u.status = 'aktif'
        ORDER BY d.id_dokter ASC
    ")->fetchAll();

    // Statistik Operasional Global Hari Ini (untuk 3 kartu atas & sinkronisasi polling)
    $stmt_stats = $pdo->prepare("
        SELECT
            SUM(CASE WHEN status = 'antrean' THEN 1 ELSE 0 END) AS total_antrean,
            SUM(CASE WHEN status = 'disiapkan' THEN 1 ELSE 0 END) AS total_disiapkan,
            SUM(CASE WHEN status = 'selesai' AND DATE(created_at) = ? THEN 1 ELSE 0 END) AS total_selesai_hari_ini
        FROM resep
    ");
    $stmt_stats->execute([$today]);
    $stats_global = $stmt_stats->fetch() ?: [];
    $count_antre   = (int)($stats_global['total_antrean'] ?? 0);
    $count_proses  = (int)($stats_global['total_disiapkan'] ?? 0);
    $count_selesai = (int)($stats_global['total_selesai_hari_ini'] ?? 0);

    // Bangun klausa WHERE non-status (dipakai untuk counter tab status + list resep)
    $where_base = [];
    $params_base = [];

    if ($filter_periode === 'hari_ini') {
        $where_base[] = "(r.status IN ('antrean', 'disiapkan') OR DATE(r.created_at) = ?)";
        $params_base[] = $today;
    } elseif ($filter_periode === '7_hari') {
        $where_base[] = "DATE(r.created_at) >= DATE_SUB(?, INTERVAL 6 DAY)";
        $params_base[] = $today;
    } elseif ($filter_periode === 'tanggal' && $filter_tanggal !== '') {
        $where_base[] = "DATE(r.created_at) = ?";
        $params_base[] = $filter_tanggal;
    }

    if ($filter_dokter > 0) {
        $where_base[] = "d.id_dokter = ?";
        $params_base[] = $filter_dokter;
    }

    if ($filter_khusus === 'prioritas') {
        $where_base[] = "COALESCE(a.prioritas, 0) > 0";
    } elseif ($filter_khusus === 'alergi') {
        $where_base[] = "(p.alergi_obat IS NOT NULL AND TRIM(p.alergi_obat) <> '')";
    }

    if ($filter_q !== '') {
        $like = '%' . $filter_q . '%';
        $q_num = ltrim($filter_q, '#');
        $where_base[] = "(
            COALESCE(p.nama_pasien, res.nama_tamu) LIKE ?
            OR p.no_rm LIKE ?
            OR a.kode_antrian LIKE ?
            OR u.nama_lengkap LIKE ?
            OR CAST(r.id_resep AS CHAR) = ?
            OR EXISTS (
                SELECT 1 FROM resep_detail rd_s
                JOIN obat o_s ON rd_s.id_obat = o_s.id_obat
                WHERE rd_s.id_resep = r.id_resep AND o_s.nama_obat LIKE ?
            )
        )";
        array_push($params_base, $like, $like, $like, $like, $q_num, $like);
    }

    $where_base_sql = !empty($where_base) ? ('WHERE ' . implode(' AND ', $where_base)) : '';

    // Hitung jumlah per status sesuai filter non-status aktif (untuk badge tab status)
    $sql_tab_counts = "
        SELECT r.status, COUNT(*) AS jml
        FROM resep r
        JOIN rekam_medis rm ON r.id_rekam = rm.id_rekam
        LEFT JOIN pasien p ON rm.id_pasien = p.id_pasien
        LEFT JOIN antrian a ON rm.id_antrian = a.id_antrian
        LEFT JOIN reservasi res ON a.id_reservasi = res.id_reservasi
        JOIN dokter d ON rm.id_dokter = d.id_dokter
        JOIN pengguna u ON d.id_pengguna = u.id_pengguna
        {$where_base_sql}
        GROUP BY r.status
    ";
    $stmt_tc = $pdo->prepare($sql_tab_counts);
    $stmt_tc->execute($params_base);
    $tab_counts = ['antrean' => 0, 'disiapkan' => 0, 'selesai' => 0, 'dikembalikan' => 0];
    foreach ($stmt_tc->fetchAll() as $tc) {
        if (isset($tab_counts[$tc['status']])) {
            $tab_counts[$tc['status']] = (int)$tc['jml'];
        }
    }
    $tab_total_all   = array_sum($tab_counts);
    $tab_total_aktif = $tab_counts['antrean'] + $tab_counts['disiapkan'];

    // Tambahkan filter status untuk query utama
    $where_main  = $where_base;
    $params_main = $params_base;
    if ($filter_status === 'aktif') {
        $where_main[] = "r.status IN ('antrean', 'disiapkan')";
    } elseif ($filter_status !== '') {
        $where_main[] = "r.status = ?";
        $params_main[] = $filter_status;
    }
    $where_main_sql = !empty($where_main) ? ('WHERE ' . implode(' AND ', $where_main)) : '';

    $stmt = $pdo->prepare("
        SELECT 
            r.id_resep, r.id_rekam, r.status, r.catatan_apoteker, r.created_at,
            rm.tanggal_periksa,
            COALESCE(p.nama_pasien, res.nama_tamu) as nama_pasien,
            p.no_rm, p.alergi_obat,
            u.nama_lengkap as nama_dokter, d.spesialisasi,
            a.nomor_antrian, a.kode_antrian, a.nama_ruangan, a.prioritas
        FROM resep r
        JOIN rekam_medis rm ON r.id_rekam = rm.id_rekam
        LEFT JOIN pasien p ON rm.id_pasien = p.id_pasien
        LEFT JOIN antrian a ON rm.id_antrian = a.id_antrian
        LEFT JOIN reservasi res ON a.id_reservasi = res.id_reservasi
        JOIN dokter d ON rm.id_dokter = d.id_dokter
        JOIN pengguna u ON d.id_pengguna = u.id_pengguna
        {$where_main_sql}
        ORDER BY 
            CASE r.status 
                WHEN 'antrean' THEN 1 
                WHEN 'disiapkan' THEN 2 
                WHEN 'dikembalikan' THEN 3
                ELSE 4 
            END ASC,
            DATE(r.created_at) DESC,
            a.prioritas DESC,
            r.id_resep DESC
    ");
    $stmt->execute($params_main);
    $reseps = $stmt->fetchAll();

    // Label periode aktif untuk feedback UI
    $periode_label = match($filter_periode) {
        '7_hari'  => '7 Hari Terakhir',
        'semua'   => 'Semua Tanggal',
        'tanggal' => tanggal_indo($filter_tanggal, true),
        default   => 'Hari Ini & Antrean Aktif'
    };
    ?>

    <style>
        .rx-filter-card {
            background: var(--surface);
            border: 1px solid var(--border-color);
            border-radius: var(--radius-lg);
            padding: 16px 18px;
            margin-bottom: 20px;
        }
        .rx-status-pills {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 14px;
            padding-bottom: 12px;
            border-bottom: 1px solid var(--border-color);
        }
        .rx-status-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 13px;
            border-radius: 999px;
            font-size: 12.5px;
            font-weight: 700;
            text-decoration: none;
            color: var(--text-muted);
            background: var(--surface-subtle);
            border: 1px solid var(--border-color);
            transition: all 0.16s ease;
        }
        .rx-status-pill:hover {
            border-color: var(--primary);
            color: var(--primary);
        }
        .rx-status-pill.is-active {
            background: var(--primary);
            border-color: var(--primary);
            color: #FFFFFF;
        }
        .rx-status-pill .pill-count {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 20px;
            height: 20px;
            padding: 0 6px;
            border-radius: 999px;
            font-size: 11px;
            background: rgba(15, 23, 42, 0.08);
            color: inherit;
        }
        .rx-status-pill.is-active .pill-count {
            background: rgba(255, 255, 255, 0.25);
            color: #FFFFFF;
        }
        .rx-filter-grid {
            display: grid;
            grid-template-columns: minmax(190px, 1.5fr) minmax(145px, 1fr) minmax(145px, 1fr) minmax(145px, 1fr) minmax(135px, 0.9fr) auto;
            gap: 10px;
            align-items: end;
        }
        .rx-date-chip {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            font-size: 11.5px;
            font-weight: 700;
            color: var(--text-main);
            background: var(--surface-subtle);
            border: 1px solid var(--border-color);
            padding: 3px 9px;
            border-radius: 999px;
            white-space: nowrap;
        }
        @media (max-width: 1100px) {
            .rx-filter-grid {
                grid-template-columns: repeat(3, minmax(0, 1fr));
            }
        }
        @media (max-width: 680px) {
            .rx-filter-grid {
                grid-template-columns: 1fr;
            }
        }
    </style>

    <!-- Status Cards Ringkasan Operasional (Klik untuk Filter Cepat) -->
    <div class="row g-4 mb-4">
        <div class="col-12 col-md-4">
            <a href="<?= $build_filter_url(['status' => 'antrean', 'periode' => 'hari_ini']) ?>" style="text-decoration:none; color:inherit; display:block;">
                <div class="card p-3 d-flex align-items-center flex-row gap-3 card-hover" style="border-left: 5px solid var(--accent-orange); background:var(--surface);">
                    <div style="width:50px; height:50px; border-radius:12px; background:rgba(255,107,107,0.12); display:flex; align-items:center; justify-content:center; color:var(--accent-orange); font-size:26px;">
                        <i class="bx bxs-time"></i>
                    </div>
                    <div>
                        <div style="font-size:var(--text-xs); color:var(--text-muted); font-weight:700; text-transform:uppercase;">Resep Antre</div>
                        <div style="font-size:var(--text-3xl); font-weight:800; font-family:var(--font-heading);" id="count-antre"><?= $count_antre ?></div>
                    </div>
                </div>
            </a>
        </div>
        <div class="col-12 col-md-4">
            <a href="<?= $build_filter_url(['status' => 'disiapkan', 'periode' => 'hari_ini']) ?>" style="text-decoration:none; color:inherit; display:block;">
                <div class="card p-3 d-flex align-items-center flex-row gap-3 card-hover" style="border-left: 5px solid var(--primary-teal); background:var(--surface);">
                    <div style="width:50px; height:50px; border-radius:12px; background:rgba(43,181,160,0.12); display:flex; align-items:center; justify-content:center; color:var(--primary-teal); font-size:26px;">
                        <i class="bx bxs-flask"></i>
                    </div>
                    <div>
                        <div style="font-size:var(--text-xs); color:var(--text-muted); font-weight:700; text-transform:uppercase;">Sedang Disiapkan</div>
                        <div style="font-size:var(--text-3xl); font-weight:800; font-family:var(--font-heading);" id="count-proses"><?= $count_proses ?></div>
                    </div>
                </div>
            </a>
        </div>
        <div class="col-12 col-md-4">
            <a href="<?= $build_filter_url(['status' => 'selesai', 'periode' => 'hari_ini']) ?>" style="text-decoration:none; color:inherit; display:block;">
                <div class="card p-3 d-flex align-items-center flex-row gap-3 card-hover" style="border-left: 5px solid var(--success); background:var(--surface);">
                    <div style="width:50px; height:50px; border-radius:12px; background:rgba(16,185,129,0.12); display:flex; align-items:center; justify-content:center; color:var(--success); font-size:26px;">
                        <i class="bx bxs-check-circle"></i>
                    </div>
                    <div>
                        <div style="font-size:var(--text-xs); color:var(--text-muted); font-weight:700; text-transform:uppercase;">Selesai Hari Ini</div>
                        <div style="font-size:var(--text-3xl); font-weight:800; font-family:var(--font-heading);" id="count-selesai"><?= $count_selesai ?></div>
                    </div>
                </div>
            </a>
        </div>
    </div>

    <!-- Alert Bar Polling & Shortcut Stok -->
    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <span class="badge badge-mint"><i class="bx bx-radio-circle-marked bx-burst"></i> Polling Otomatis Aktif</span>
            <small class="text-muted">Memeriksa resep baru setiap 8 detik &bull; Periode: <strong><?= e($periode_label) ?></strong> (<?= count($reseps) ?> resep tampil)</small>
        </div>
        <div class="d-flex gap-2">
            <a href="<?= base_url('apoteker/stok_obat.php') ?>" class="btn btn-secondary btn-sm">
                <i class="bx bxs-box"></i> Cek Stok Obat
            </a>
            <a href="<?= base_url('apoteker/alert_stok.php') ?>" class="btn btn-warning btn-sm">
                <i class="bx bxs-error-circle"></i> Peringatan Stok
            </a>
        </div>
    </div>

    <!-- Panel Filter Antrean Resep Farmasi -->
    <div class="rx-filter-card">
        <!-- Tab Filter Status Cepat -->
        <div class="rx-status-pills">
            <a href="<?= $build_filter_url(['status' => '']) ?>" class="rx-status-pill <?= $filter_status === '' ? 'is-active' : '' ?>">
                Semua <span class="pill-count"><?= $tab_total_all ?></span>
            </a>
            <a href="<?= $build_filter_url(['status' => 'aktif']) ?>" class="rx-status-pill <?= $filter_status === 'aktif' ? 'is-active' : '' ?>">
                <i class="bx bx-pulse"></i> Aktif (Antre &amp; Diracik) <span class="pill-count"><?= $tab_total_aktif ?></span>
            </a>
            <a href="<?= $build_filter_url(['status' => 'antrean']) ?>" class="rx-status-pill <?= $filter_status === 'antrean' ? 'is-active' : '' ?>">
                Menunggu Diracik <span class="pill-count"><?= $tab_counts['antrean'] ?></span>
            </a>
            <a href="<?= $build_filter_url(['status' => 'disiapkan']) ?>" class="rx-status-pill <?= $filter_status === 'disiapkan' ? 'is-active' : '' ?>">
                Sedang Diracik <span class="pill-count"><?= $tab_counts['disiapkan'] ?></span>
            </a>
            <a href="<?= $build_filter_url(['status' => 'selesai']) ?>" class="rx-status-pill <?= $filter_status === 'selesai' ? 'is-active' : '' ?>">
                Selesai <span class="pill-count"><?= $tab_counts['selesai'] ?></span>
            </a>
            <a href="<?= $build_filter_url(['status' => 'dikembalikan']) ?>" class="rx-status-pill <?= $filter_status === 'dikembalikan' ? 'is-active' : '' ?>">
                Dikembalikan <span class="pill-count"><?= $tab_counts['dikembalikan'] ?></span>
            </a>
        </div>

        <!-- Baris Filter Pencarian, Periode/Tanggal, Dokter, & Kondisi Khusus -->
        <form method="GET" action="<?= base_url('apoteker/antrean_resep.php') ?>" id="form-filter-resep" class="rx-filter-grid">
            <?php if ($filter_status !== ''): ?>
                <input type="hidden" name="status" value="<?= e($filter_status) ?>">
            <?php endif; ?>

            <div>
                <label class="form-label" style="font-size:11.5px; margin-bottom:4px;">Cari Pasien / RM / Obat</label>
                <input type="text" name="q" value="<?= e($filter_q) ?>" class="form-control form-control-sm" placeholder="Nama pasien, RM, antrean, atau obat...">
            </div>

            <div>
                <label class="form-label" style="font-size:11.5px; margin-bottom:4px;">Periode Resep</label>
                <select name="periode" id="rx-filter-periode" class="form-select form-select-sm" onchange="onRxPeriodeChange(this)">
                    <option value="hari_ini" <?= $filter_periode === 'hari_ini' ? 'selected' : '' ?>>Hari Ini &amp; Aktif</option>
                    <option value="7_hari" <?= $filter_periode === '7_hari' ? 'selected' : '' ?>>7 Hari Terakhir</option>
                    <option value="semua" <?= $filter_periode === 'semua' ? 'selected' : '' ?>>Semua Tanggal</option>
                    <option value="tanggal" <?= $filter_periode === 'tanggal' ? 'selected' : '' ?>>Tanggal Tertentu</option>
                </select>
            </div>

            <div>
                <label class="form-label" style="font-size:11.5px; margin-bottom:4px;">Pilih Tanggal</label>
                <input type="date" name="tanggal" id="rx-filter-tanggal" value="<?= e($filter_tanggal ?: $today) ?>" class="form-control form-control-sm" onchange="onRxTanggalPick()">
            </div>

            <div>
                <label class="form-label" style="font-size:11.5px; margin-bottom:4px;">Dokter Penulis</label>
                <select name="dokter" class="form-select form-select-sm">
                    <option value="">Semua Dokter</option>
                    <?php foreach ($dokters_list as $dl): ?>
                        <option value="<?= (int)$dl['id_dokter'] ?>" <?= $filter_dokter === (int)$dl['id_dokter'] ? 'selected' : '' ?>>
                            <?= e(format_nama_dokter($dl['nama_lengkap'])) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label class="form-label" style="font-size:11.5px; margin-bottom:4px;">Perhatian Khusus</label>
                <select name="khusus" class="form-select form-select-sm">
                    <option value="" <?= $filter_khusus === '' ? 'selected' : '' ?>>Semua Pasien</option>
                    <option value="alergi" <?= $filter_khusus === 'alergi' ? 'selected' : '' ?>>Ada Alergi Obat</option>
                    <option value="prioritas" <?= $filter_khusus === 'prioritas' ? 'selected' : '' ?>>Prioritas Tinggi</option>
                </select>
            </div>

            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-primary btn-sm" style="height:36px; white-space:nowrap;">
                    <i class="bx bx-filter-alt"></i> Filter
                </button>
                <?php if ($has_active_filter): ?>
                    <a href="<?= base_url('apoteker/antrean_resep.php') ?>" class="btn btn-secondary btn-sm" style="height:36px; display:inline-flex; align-items:center; white-space:nowrap;">
                        Reset
                    </a>
                <?php endif; ?>
            </div>
        </form>
    </div>

    <!-- Daftar Resep -->
    <?php if (empty($reseps)): ?>
        <div class="card p-5 text-center" style="background:var(--surface);">
            <div style="font-size:4rem; color:var(--text-muted); margin-bottom:1rem;">
                <i class="bx bx-check-shield"></i>
            </div>
            <h3 style="font-family:var(--font-heading);">Tidak Ada Resep Sesuai Filter</h3>
            <p class="text-muted">
                <?= $has_active_filter
                    ? 'Tidak ditemukan resep yang cocok dengan kriteria pencarian/filter yang dipilih.'
                    : 'Semua resep dokter hari ini telah selesai diproses atau belum ada pasien selesai periksa.' ?>
            </p>
            <?php if ($has_active_filter): ?>
                <div class="mt-2">
                    <a href="<?= base_url('apoteker/antrean_resep.php') ?>" class="btn btn-secondary btn-sm">
                        <i class="bx bx-reset"></i> Tampilkan Antrean Hari Ini
                    </a>
                </div>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="row g-4" id="resep-card-container">
            <?php foreach ($reseps as $resep): 
                // Ambil obat detail
                $stmt_d = $pdo->prepare("
                    SELECT rd.*, o.nama_obat, o.satuan, o.stok
                    FROM resep_detail rd
                    JOIN obat o ON rd.id_obat = o.id_obat
                    WHERE rd.id_resep = ?
                ");
                $stmt_d->execute([$resep['id_resep']]);
                $items = $stmt_d->fetchAll();

                // Status Styling
                $status_class = match($resep['status']) {
                    'antrean' => 'badge-warning',
                    'disiapkan' => 'badge-mint',
                    'selesai' => 'badge-success',
                    'dikembalikan' => 'badge-danger',
                    default => 'badge-secondary'
                };
                $status_label = match($resep['status']) {
                    'antrean' => 'Menunggu Diracik',
                    'disiapkan' => 'Sedang Diracik',
                    'selesai' => 'Siap Diambil / Selesai',
                    'dikembalikan' => 'Dikembalikan ke Dokter',
                    default => ucfirst($resep['status'])
                };
            ?>
                <div class="col-12 col-lg-6">
                    <div class="card h-100 p-4" style="border:1px solid var(--border-color); position:relative;">
                        <!-- Header Kartu -->
                        <?php
                            $tgl_resep_iso = !empty($resep['created_at']) ? date('Y-m-d', strtotime($resep['created_at'])) : ($resep['tanggal_periksa'] ?? '');
                            $tgl_resep_indo = tanggal_indo($tgl_resep_iso, true);
                            $tgl_periksa_berbeda = !empty($resep['tanggal_periksa']) && $resep['tanggal_periksa'] !== $tgl_resep_iso;
                        ?>
                        <div class="d-flex justify-content-between align-items-start gap-2 mb-3 border-bottom pb-3 flex-wrap">
                            <div>
                                <div class="d-flex align-items-center gap-1 flex-wrap mb-1">
                                    <span class="badge <?= $status_class ?>"><?= $status_label ?></span>
                                    <span class="badge badge-secondary" style="font-size:11px;">Resep #<?= (int)$resep['id_resep'] ?></span>
                                </div>
                                <h3 style="font-family:var(--font-heading); margin:0; font-size:var(--text-xl);">
                                    <?= e($resep['nama_pasien']) ?>
                                </h3>
                                <div class="text-muted" style="font-size:var(--text-xs); margin-top:2px;">
                                    No. RM: <strong><?= e($resep['no_rm'] ?: 'Walk-in / Tamu') ?></strong> | 
                                    Antrean: <strong class="text-primary"><?= !empty($resep['nomor_antrian']) ? e(format_kode_antrian($resep['kode_antrian'] ?? null, (int)$resep['nomor_antrian'])) : '-' ?></strong>
                                    <?= !empty($resep['nama_ruangan']) ? ' (' . e($resep['nama_ruangan']) . ')' : '' ?>
                                    <?php if ($resep['prioritas'] > 0): ?>
                                        <span class="badge badge-danger" style="font-size:10px;">Prioritas Tinggi</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="text-end d-flex flex-column align-items-end gap-1">
                                <span class="rx-date-chip" title="Tanggal &amp; Jam Pembuatan Resep">
                                    <i class="bx bx-calendar text-primary"></i> <?= e($tgl_resep_indo) ?> &bull; <?= waktu_indo($resep['created_at']) ?>
                                </span>
                                <?php if ($tgl_periksa_berbeda): ?>
                                    <span style="font-size:11px; color:var(--text-muted);">Periksa: <?= e(tanggal_indo($resep['tanggal_periksa'])) ?></span>
                                <?php endif; ?>
                                <div style="font-size:var(--text-xs); font-weight:700; color:var(--primary-teal);"><?= e(format_nama_dokter($resep['nama_dokter'])) ?></div>
                            </div>
                        </div>

                        <!-- Peringatan Alergi Pasien -->
                        <?php if (!empty($resep['alergi_obat'])): ?>
                            <div class="alert alert-danger p-2 mb-3 d-flex align-items-center gap-2" style="font-size:var(--text-sm);">
                                <i class="bx bxs-shield-x" style="font-size:20px;"></i>
                                <div>
                                    <strong>PERINGATAN ALERGI OBAT:</strong> <?= e($resep['alergi_obat']) ?>
                                </div>
                            </div>
                        <?php endif; ?>

                        <!-- Daftar Obat Racikan / Resep -->
                        <div class="mb-3">
                            <div style="font-size:var(--text-xs); font-weight:700; color:var(--text-muted); text-transform:uppercase; margin-bottom:8px;">
                                Rincian Obat (<?= count($items) ?> Item)
                            </div>
                            <div class="table-responsive">
                                <table class="table table-sm table-borderless mb-0" style="font-size:var(--text-sm);">
                                    <thead>
                                        <tr style="border-bottom:1px solid var(--border-color); color:var(--text-muted);">
                                            <th>Nama Obat</th>
                                            <th class="text-center">Jumlah</th>
                                            <th>Signa / Aturan Pakai</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($items as $item): ?>
                                            <tr style="border-bottom:1px dashed var(--border-color);">
                                                <td>
                                                    <strong><?= e($item['nama_obat']) ?></strong>
                                                    <div style="font-size:11px; color:var(--text-muted);">Stok: <?= (int)$item['stok'] ?> <?= e($item['satuan']) ?></div>
                                                    <?php if (!empty($item['catatan'])): ?>
                                                        <div style="font-size:11px; color:#B45309; background:#FEF3C7; padding:2px 6px; border-radius:4px; margin-top:4px; display:inline-block;">
                                                            <i class="bx bx-note"></i> <?= e($item['catatan']) ?>
                                                        </div>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-center font-bold">
                                                    <?= e($item['jumlah']) ?> <?= e($item['satuan']) ?>
                                                </td>
                                                <td>
                                                    <div class="d-flex flex-wrap gap-1 align-items-center">
                                                        <?php if (!empty($item['dosis'])): ?>
                                                            <span class="badge badge-info" style="font-size:11px;"><?= e($item['dosis']) ?></span>
                                                        <?php endif; ?>
                                                        <span class="badge badge-secondary" style="font-size:11px;"><?= e($item['aturan_pakai'] ?: '-') ?></span>
                                                        <?php if (!empty($item['lama_hari'])): ?>
                                                            <span class="badge badge-mint" style="font-size:11px;">Selama <?= (int)$item['lama_hari'] ?> hari</span>
                                                        <?php endif; ?>
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <!-- Catatan Apoteker Jika Ada -->
                        <?php if (!empty($resep['catatan_apoteker'])): ?>
                            <div class="p-2 mb-3 bg-light rounded" style="font-size:var(--text-xs); border-left:3px solid var(--primary-teal);">
                                <strong>Catatan:</strong> <?= e($resep['catatan_apoteker']) ?>
                            </div>
                        <?php endif; ?>

                        <!-- Tombol Aksi Apoteker -->
                        <div class="mt-auto pt-3 border-top d-flex justify-content-between align-items-center flex-wrap gap-2">
                            <a href="<?= base_url('apoteker/detail_resep.php?id_resep=' . $resep['id_resep']) ?>" class="btn btn-ghost btn-sm">
                                <i class="bx bx-show"></i> Detail Lengkap
                            </a>

                            <div class="d-flex gap-2">
                                <?php if ($resep['status'] === 'antrean'): ?>
                                    <form method="POST" class="d-inline">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="id_resep" value="<?= $resep['id_resep'] ?>">
                                        <input type="hidden" name="action" value="siapkan">
                                        <input type="hidden" name="return_query" value="<?= e($current_query_str) ?>">
                                        <button type="submit" class="btn btn-secondary btn-sm">
                                            <i class="bx bxs-flask"></i> Mulai Siapkan
                                        </button>
                                    </form>
                                <?php elseif ($resep['status'] === 'disiapkan'): ?>
                                    <form method="POST" class="d-inline" onsubmit="return confirmSubmit(event, 'Konfirmasi Selesai', 'Pastikan obat telah dicek dan dikemas rapi. Stok obat akan dipotong otomatis.');">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="id_resep" value="<?= $resep['id_resep'] ?>">
                                        <input type="hidden" name="action" value="selesai">
                                        <input type="hidden" name="return_query" value="<?= e($current_query_str) ?>">
                                        <button type="submit" class="btn btn-primary btn-sm">
                                            <i class="bx bx-check-double"></i> Selesai (Siap Diambil)
                                        </button>
                                    </form>
                                <?php endif; ?>

                                <?php if ($resep['status'] !== 'selesai'): ?>
                                    <button type="button" class="btn btn-outline-danger btn-sm" onclick="modalKembalikan(<?= $resep['id_resep'] ?>)">
                                        <i class="bx bx-undo"></i> Kembalikan
                                    </button>
                                <?php else: ?>
                                    <span class="text-success font-bold" style="font-size:var(--text-sm);"><i class="bx bx-check-circle"></i> Selesai</span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <!-- Modal Kembalikan ke Dokter -->
    <div id="modal-kembalikan" class="modal-backdrop" style="display:none; position:fixed; inset:0; background:rgba(0,0,0,0.5); z-index:9999; align-items:center; justify-content:center;">
        <div class="card p-4" style="max-width:500px; width:90%; background:var(--surface);">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h4 style="margin:0; font-family:var(--font-heading);"><i class="bx bx-undo text-danger"></i> Kembalikan ke Dokter</h4>
                <button type="button" class="btn btn-ghost btn-sm" onclick="closeModalKembalikan()">&times;</button>
            </div>
            <p class="text-muted" style="font-size:var(--text-sm);">Berikan alasan wajib mengapa resep ini dikembalikan (misal: stok habis, dosis meragukan, interaksi obat).</p>
            
            <form method="POST" id="form-kembalikan">
                <?= csrf_field() ?>
                <input type="hidden" name="id_resep" id="kembalikan-id-resep" value="">
                <input type="hidden" name="action" value="kembalikan">
                <input type="hidden" name="return_query" value="<?= e($current_query_str) ?>">
                <div class="mb-3">
                    <label class="form-label font-bold">Alasan Pengembalian <span class="text-danger">*</span></label>
                    <textarea name="catatan_apoteker" class="form-control" rows="3" required placeholder="Contoh: Stok Amoxicillin 500mg habis di apotek, mohon konfirmasi alternatif Cefadroxil atau obat lain."></textarea>
                </div>
                <div class="d-flex justify-content-end gap-2">
                    <button type="button" class="btn btn-secondary" onclick="closeModalKembalikan()">Batal</button>
                    <button type="submit" class="btn btn-danger">Kembalikan Resep</button>
                </div>
            </form>
        </div>
    </div>

    <script>
    function onRxPeriodeChange(sel) {
        const tglInput = document.getElementById('rx-filter-tanggal');
        if (tglInput && sel.value === 'tanggal' && !tglInput.value) {
            tglInput.value = '<?= e($today) ?>';
        }
    }

    function onRxTanggalPick() {
        const periodeSel = document.getElementById('rx-filter-periode');
        if (periodeSel) {
            periodeSel.value = 'tanggal';
        }
    }

    function confirmSubmit(e, title, text) {
        e.preventDefault();
        const form = e.target;
        Swal.fire({
            title: title,
            text: text,
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'Ya, Lanjutkan',
            cancelButtonText: 'Batal',
            confirmButtonColor: '#2BB5A0'
        }).then((result) => {
            if (result.isConfirmed) {
                form.submit();
            }
        });
        return false;
    }

    function modalKembalikan(id) {
        document.getElementById('kembalikan-id-resep').value = id;
        const modal = document.getElementById('modal-kembalikan');
        modal.style.display = 'flex';
    }

    function closeModalKembalikan() {
        document.getElementById('modal-kembalikan').style.display = 'none';
    }

    // Auto-polling antrean resep baru setiap 8 detik
    var lastActiveCount = <?= $count_antre + $count_proses ?>;
    if (window.antreanResepTimer) {
        clearInterval(window.antreanResepTimer);
        window.antreanResepTimer = null;
    }
    var antreanResepTimer = setInterval(() => {
        if (!document.getElementById('modal-kembalikan')) {
            if (antreanResepTimer) {
                clearInterval(antreanResepTimer);
                antreanResepTimer = null;
            }
            return;
        }
        fetch('<?= base_url('api/resep_antrian.php') ?>')
            .then(res => res.json())
            .then(res => {
                if (res.status === 'success' && document.getElementById('modal-kembalikan')) {
                    const currentActive = res.counts.total_antrean + res.counts.total_disiapkan;
                    if (currentActive > lastActiveCount) {
                        // Resep baru masuk! Putar bunyi notifikasi atau beri toast
                        DENTARA.toast('info', 'Resep Baru Masuk dari Dokter!');
                        setTimeout(() => {
                            if (window.DENTARA && typeof DENTARA.loadPage === 'function') {
                                DENTARA.loadPage(window.location.href, false);
                            } else {
                                window.location.reload();
                            }
                        }, 1200);
                    }
                }
            })
            .catch(err => console.error('Polling error', err));
    }, 8000);
    window.antreanResepTimer = antreanResepTimer;

    if (window.DENTARA && typeof DENTARA.onLeave === 'function') {
        DENTARA.onLeave(function() {
            if (antreanResepTimer) {
                clearInterval(antreanResepTimer);
                antreanResepTimer = null;
                window.antreanResepTimer = null;
            }
        });
    }
    </script>
    <?php
}, 'antrean_resep');

