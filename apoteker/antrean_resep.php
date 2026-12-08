<?php
/**
 * DENTARA - Portal Apoteker: Antrean Resep Elektronik (Tampilan Tabel Ringkas + Auto Lunas Kasir)
 * File: apoteker/antrean_resep.php
 */

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout_staff.php';

require_role(['apoteker', 'admin']);

// Handle Status Updates (Siapkan / Selesai / Kembalikan)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $return_query = '';
    if (!empty($_POST['return_query'])) {
        parse_str((string)$_POST['return_query'], $parsed_q);
        $allowed_keys = ['status', 'periode', 'tanggal', 'dokter', 'khusus', 'q', 'page'];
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
    $redirect_back = base_url('apoteker/antrean_resep.php' . $return_query);

    if (!verify_csrf()) {
        set_flash('error', 'Token Kadaluarsa', 'Silakan coba lagi.');
        header('Location: ' . $redirect_back);
        exit;
    }

    $action   = $_POST['action'] ?? '';
    $id_resep = (int)($_POST['id_resep'] ?? 0);
    $catatan  = trim((string)($_POST['catatan_apoteker'] ?? ''));

    if ($id_resep > 0) {
        try {
            if ($action === 'siapkan') {
                $stmt = $pdo->prepare("UPDATE resep SET status = 'disiapkan', updated_at = CURRENT_TIMESTAMP WHERE id_resep = ?");
                $stmt->execute([$id_resep]);
                catat_log($pdo, 'Mulai Siapkan Resep', "Resep #$id_resep mulai disiapkan");
                set_flash('info', 'Resep Disiapkan', "Resep #{$id_resep} diubah menjadi Sedang Diracik.");

            } elseif ($action === 'selesai') {
                $pdo->beginTransaction();

                $stmt_items = $pdo->prepare("
                    SELECT rd.id_obat, rd.jumlah, o.nama_obat, o.stok, o.satuan
                    FROM resep_detail rd
                    JOIN obat o ON rd.id_obat = o.id_obat
                    WHERE rd.id_resep = ?
                    FOR UPDATE
                ");
                $stmt_items->execute([$id_resep]);
                $items = $stmt_items->fetchAll();

                foreach ($items as $item) {
                    if ((int)$item['stok'] < (int)$item['jumlah']) {
                        throw new Exception("Stok {$item['nama_obat']} tidak mencukupi (tersedia {$item['stok']} {$item['satuan']}, dibutuhkan {$item['jumlah']} {$item['satuan']}).");
                    }
                    $stmt_stok = $pdo->prepare("UPDATE obat SET stok = stok - ? WHERE id_obat = ?");
                    $stmt_stok->execute([(int)$item['jumlah'], (int)$item['id_obat']]);
                }

                $stmt_up = $pdo->prepare("UPDATE resep SET status = 'selesai', updated_at = CURRENT_TIMESTAMP WHERE id_resep = ?");
                $stmt_up->execute([$id_resep]);

                // Cek apakah tagihan pasien sudah dibayar di kasir
                $stmt_pay = $pdo->prepare("
                    SELECT t.status
                    FROM resep r
                    JOIN rekam_medis rm ON r.id_rekam = rm.id_rekam
                    LEFT JOIN tagihan t ON rm.id_antrian = t.id_antrian
                    WHERE r.id_resep = ?
                    LIMIT 1
                ");
                $stmt_pay->execute([$id_resep]);
                $sudah_lunas = ($stmt_pay->fetchColumn() === 'lunas');

                $pdo->commit();
                catat_log($pdo, 'Selesai Siapkan Resep', "Resep #$id_resep selesai dan stok obat dipotong");
                set_flash(
                    'success',
                    $sudah_lunas ? 'Resep Selesai & Lunas!' : 'Resep Selesai!',
                    $sudah_lunas
                        ? "Resep #{$id_resep} selesai diracik, stok terpotong, dan tagihan kasir sudah Lunas."
                        : "Resep #{$id_resep} selesai diracik dan stok terpotong. Status akan otomatis menjadi Lunas setelah dibayar di kasir."
                );

            } elseif ($action === 'kembalikan') {
                if ($catatan === '') {
                    set_flash('warning', 'Alasan Diperlukan', 'Harap isi alasan pengembalian resep ke dokter.');
                } else {
                    $stmt = $pdo->prepare("UPDATE resep SET status = 'dikembalikan', catatan_apoteker = ?, updated_at = CURRENT_TIMESTAMP WHERE id_resep = ?");
                    $stmt->execute([$catatan, $id_resep]);
                    catat_log($pdo, 'Kembalikan Resep', "Resep #$id_resep dikembalikan ke dokter: $catatan");
                    set_flash('warning', 'Resep Dikembalikan', "Resep #{$id_resep} dikembalikan ke dokter.");
                }
            }
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            set_flash('error', 'Gagal Memproses', $e->getMessage());
        }
    }

    header('Location: ' . $redirect_back);
    exit;
}

render_staff_layout('Antrean Resep Farmasi', function() {
    global $pdo;

    $today = date('Y-m-d');

    // Parameter Filter
    $allowed_status = ['', 'antrean', 'disiapkan', 'selesai_belum_bayar', 'lunas', 'dikembalikan'];
    $filter_status  = trim((string)($_GET['status'] ?? ''));
    if (!in_array($filter_status, $allowed_status, true)) {
        $filter_status = '';
    }

    $allowed_periode = ['hari_ini', 'aktif_semua', '7_hari', 'tanggal', 'semua'];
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
    $filter_khusus = trim((string)($_GET['khusus'] ?? ''));
    if (!in_array($filter_khusus, ['', 'alergi', 'prioritas'], true)) {
        $filter_khusus = '';
    }
    $filter_q = trim((string)($_GET['q'] ?? ''));
    $page     = max(1, (int)($_GET['page'] ?? 1));
    $per_page = 10;

    $has_filter = ($filter_status !== '' || $filter_periode !== 'hari_ini' || $filter_dokter > 0 || $filter_khusus !== '' || $filter_q !== '');

    $base_params = [
        'status'  => $filter_status,
        'periode' => $filter_periode,
        'tanggal' => $filter_periode === 'tanggal' ? $filter_tanggal : '',
        'dokter'  => $filter_dokter > 0 ? (string)$filter_dokter : '',
        'khusus'  => $filter_khusus,
        'q'       => $filter_q,
    ];
    $build_url = static function(array $overrides = []) use ($base_params): string {
        $merged = array_merge($base_params, $overrides);
        $clean = [];
        foreach ($merged as $k => $v) {
            if ($v === '' || $v === null) continue;
            if ($k === 'periode' && $v === 'hari_ini') continue;
            if ($k === 'tanggal' && ($merged['periode'] ?? 'hari_ini') !== 'tanggal') continue;
            if ($k === 'page' && (int)$v <= 1) continue;
            $clean[$k] = $v;
        }
        $qs = http_build_query($clean);
        return base_url('apoteker/antrean_resep.php' . ($qs !== '' ? '?' . $qs : ''));
    };
    $current_query_str = http_build_query(array_filter(array_merge($base_params, ['page' => $page > 1 ? (string)$page : '']), static fn($v) => $v !== ''));

    // Daftar dokter aktif
    $dokters_list = $pdo->query("
        SELECT d.id_dokter, u.nama_lengkap
        FROM dokter d
        JOIN pengguna u ON d.id_pengguna = u.id_pengguna
        WHERE u.status = 'aktif'
        ORDER BY d.id_dokter ASC
    ")->fetchAll();

    // Statistik Global untuk Polling + Notif Antrean Kemarin
    $stmt_poll_stats = $pdo->prepare("
        SELECT
            SUM(CASE WHEN r.status = 'antrean' THEN 1 ELSE 0 END) AS g_antre,
            SUM(CASE WHEN r.status = 'disiapkan' THEN 1 ELSE 0 END) AS g_diracik,
            SUM(CASE WHEN r.status IN ('antrean', 'disiapkan') AND DATE(r.created_at) < ? THEN 1 ELSE 0 END) AS g_aktif_kemarin,
            SUM(CASE WHEN r.status = 'selesai' AND t.status = 'lunas' AND DATE(r.created_at) = ? THEN 1 ELSE 0 END) AS g_lunas_today,
            SUM(CASE WHEN t.status = 'lunas' THEN 1 ELSE 0 END) AS g_lunas_all
        FROM resep r
        JOIN rekam_medis rm ON r.id_rekam = rm.id_rekam
        LEFT JOIN tagihan t ON rm.id_antrian = t.id_antrian
    ");
    $stmt_poll_stats->execute([$today, $today]);
    $g_stats = $stmt_poll_stats->fetch() ?: [];
    $g_active_count  = (int)($g_stats['g_antre'] ?? 0) + (int)($g_stats['g_diracik'] ?? 0);
    $g_aktif_kemarin = (int)($g_stats['g_aktif_kemarin'] ?? 0);
    $g_lunas_today   = (int)($g_stats['g_lunas_today'] ?? 0);
    $g_lunas_all     = (int)($g_stats['g_lunas_all'] ?? 0);

    // Bangun WHERE non-status (default: HARI INI SAJA agar tidak menumpuk dari hari sebelumnya)
    $where_base = [];
    $params_base = [];

    if ($filter_periode === 'hari_ini') {
        $where_base[] = "DATE(r.created_at) = ?";
        $params_base[] = $today;
    } elseif ($filter_periode === 'aktif_semua') {
        $where_base[] = "r.status IN ('antrean', 'disiapkan')";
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

    // Counter per tab (mengikuti filter periode/dokter/cari aktif)
    $stmt_tc = $pdo->prepare("
        SELECT
            COUNT(*) AS c_all,
            SUM(CASE WHEN r.status = 'antrean' THEN 1 ELSE 0 END) AS c_antrean,
            SUM(CASE WHEN r.status = 'disiapkan' THEN 1 ELSE 0 END) AS c_disiapkan,
            SUM(CASE WHEN r.status = 'selesai' AND COALESCE(t.status, '') != 'lunas' THEN 1 ELSE 0 END) AS c_selesai_blm,
            SUM(CASE WHEN r.status = 'selesai' AND t.status = 'lunas' THEN 1 ELSE 0 END) AS c_lunas,
            SUM(CASE WHEN r.status = 'dikembalikan' THEN 1 ELSE 0 END) AS c_dikembalikan
        FROM resep r
        JOIN rekam_medis rm ON r.id_rekam = rm.id_rekam
        LEFT JOIN pasien p ON rm.id_pasien = p.id_pasien
        LEFT JOIN antrian a ON rm.id_antrian = a.id_antrian
        LEFT JOIN reservasi res ON a.id_reservasi = res.id_reservasi
        LEFT JOIN tagihan t ON rm.id_antrian = t.id_antrian
        JOIN dokter d ON rm.id_dokter = d.id_dokter
        JOIN pengguna u ON d.id_pengguna = u.id_pengguna
        {$where_base_sql}
    ");
    $stmt_tc->execute($params_base);
    $tc = $stmt_tc->fetch() ?: [];
    $c_all          = (int)($tc['c_all'] ?? 0);
    $c_antrean      = (int)($tc['c_antrean'] ?? 0);
    $c_disiapkan    = (int)($tc['c_disiapkan'] ?? 0);
    $c_selesai_blm  = (int)($tc['c_selesai_blm'] ?? 0);
    $c_lunas        = (int)($tc['c_lunas'] ?? 0);
    $c_dikembalikan = (int)($tc['c_dikembalikan'] ?? 0);

    // Filter status utama
    $where_main  = $where_base;
    $params_main = $params_base;
    if ($filter_status === 'antrean') {
        $where_main[] = "r.status = 'antrean'";
    } elseif ($filter_status === 'disiapkan') {
        $where_main[] = "r.status = 'disiapkan'";
    } elseif ($filter_status === 'selesai_belum_bayar') {
        $where_main[] = "r.status = 'selesai' AND COALESCE(t.status, '') != 'lunas'";
    } elseif ($filter_status === 'lunas') {
        $where_main[] = "r.status = 'selesai' AND t.status = 'lunas'";
    } elseif ($filter_status === 'dikembalikan') {
        $where_main[] = "r.status = 'dikembalikan'";
    }
    $where_main_sql = !empty($where_main) ? ('WHERE ' . implode(' AND ', $where_main)) : '';

    // Total baris untuk pagination
    $stmt_total = $pdo->prepare("
        SELECT COUNT(*)
        FROM resep r
        JOIN rekam_medis rm ON r.id_rekam = rm.id_rekam
        LEFT JOIN pasien p ON rm.id_pasien = p.id_pasien
        LEFT JOIN antrian a ON rm.id_antrian = a.id_antrian
        LEFT JOIN reservasi res ON a.id_reservasi = res.id_reservasi
        LEFT JOIN tagihan t ON rm.id_antrian = t.id_antrian
        JOIN dokter d ON rm.id_dokter = d.id_dokter
        JOIN pengguna u ON d.id_pengguna = u.id_pengguna
        {$where_main_sql}
    ");
    $stmt_total->execute($params_main);
    $total_rows  = (int)$stmt_total->fetchColumn();
    $total_pages = max(1, (int)ceil($total_rows / $per_page));
    if ($page > $total_pages) {
        $page = $total_pages;
    }
    $offset = ($page - 1) * $per_page;

    $stmt = $pdo->prepare("
        SELECT 
            r.id_resep, r.id_rekam, r.status, r.catatan_apoteker, r.created_at,
            rm.tanggal_periksa,
            COALESCE(p.nama_pasien, res.nama_tamu) as nama_pasien,
            p.no_rm, p.alergi_obat,
            u.nama_lengkap as nama_dokter, d.spesialisasi,
            a.nomor_antrian, a.kode_antrian, a.nama_ruangan, a.prioritas,
            t.id_tagihan, t.status AS status_tagihan,
            (SELECT pem.no_kuitansi FROM pembayaran pem WHERE pem.id_tagihan = t.id_tagihan ORDER BY pem.id_pembayaran DESC LIMIT 1) AS no_kuitansi
        FROM resep r
        JOIN rekam_medis rm ON r.id_rekam = rm.id_rekam
        LEFT JOIN pasien p ON rm.id_pasien = p.id_pasien
        LEFT JOIN antrian a ON rm.id_antrian = a.id_antrian
        LEFT JOIN reservasi res ON a.id_reservasi = res.id_reservasi
        LEFT JOIN tagihan t ON rm.id_antrian = t.id_antrian
        JOIN dokter d ON rm.id_dokter = d.id_dokter
        JOIN pengguna u ON d.id_pengguna = u.id_pengguna
        {$where_main_sql}
        ORDER BY 
            CASE
                WHEN r.status = 'antrean' THEN 1
                WHEN r.status = 'disiapkan' THEN 2
                WHEN r.status = 'selesai' AND COALESCE(t.status, '') != 'lunas' THEN 3
                WHEN r.status = 'dikembalikan' THEN 4
                ELSE 5
            END ASC,
            r.created_at DESC,
            a.prioritas DESC,
            r.id_resep DESC
        LIMIT {$per_page} OFFSET {$offset}
    ");
    $stmt->execute($params_main);
    $reseps = $stmt->fetchAll();

    // Ambil seluruh item obat sekaligus (anti N+1)
    $items_by_resep = [];
    if (!empty($reseps)) {
        $resep_ids = array_map(static fn($row) => (int)$row['id_resep'], $reseps);
        $ph = implode(',', array_fill(0, count($resep_ids), '?'));
        $stmt_d = $pdo->prepare("
            SELECT rd.*, o.nama_obat, o.satuan, o.stok
            FROM resep_detail rd
            JOIN obat o ON rd.id_obat = o.id_obat
            WHERE rd.id_resep IN ({$ph})
            ORDER BY rd.id ASC
        ");
        $stmt_d->execute($resep_ids);
        foreach ($stmt_d->fetchAll() as $it) {
            $items_by_resep[(int)$it['id_resep']][] = $it;
        }
    }
    ?>

    <style>
        .rx-tabs {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 14px;
        }
        .rx-tab {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 13px;
            border-radius: 999px;
            font-size: 12.5px;
            font-weight: 700;
            text-decoration: none;
            color: var(--text-muted);
            background: var(--surface);
            border: 1px solid var(--border-color);
            transition: all 0.15s ease;
        }
        .rx-tab:hover {
            border-color: var(--primary);
            color: var(--primary);
        }
        .rx-tab.is-active {
            background: var(--primary);
            border-color: var(--primary);
            color: #FFFFFF;
        }
        .rx-tab.is-active-lunas {
            background: #10B981;
            border-color: #10B981;
            color: #FFFFFF;
        }
        .rx-filter-row {
            display: grid;
            grid-template-columns: minmax(180px, 1.5fr) 160px 145px minmax(150px, 1fr) 135px auto;
            gap: 10px;
            align-items: center;
        }
        .rx-med-item {
            padding: 4px 0;
            border-bottom: 1px dashed var(--border-color);
            font-size: 12.5px;
            line-height: 1.4;
        }
        .rx-med-item:last-child {
            border-bottom: none;
            padding-bottom: 0;
        }
        .rx-med-item:first-child {
            padding-top: 0;
        }
        @media (max-width: 1100px) {
            .rx-filter-row {
                grid-template-columns: repeat(3, minmax(0, 1fr));
            }
        }
        @media (max-width: 680px) {
            .rx-filter-row {
                grid-template-columns: 1fr;
            }
        }
    </style>

    <!-- Header Ringkas + Info Antrean Kemarin + Shortcut Stok -->
    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <h1 style="font-family:var(--font-heading); font-size:var(--text-2xl); margin:0;">Antrean Resep</h1>
            <span class="badge badge-mint" style="font-size:11px;"><i class="bx bx-radio-circle-marked bx-burst"></i> Live</span>
            <?php if ($g_aktif_kemarin > 0 && $filter_periode === 'hari_ini'): ?>
                <a href="<?= $build_url(['periode' => 'aktif_semua', 'status' => '']) ?>" class="badge badge-warning" style="font-size:11.5px; padding:5px 11px; text-decoration:none;">
                    <i class="bx bx-history"></i> <?= $g_aktif_kemarin ?> Antrean Belum Selesai (Hari Sebelumnya)
                </a>
            <?php endif; ?>
        </div>
        <div class="d-flex gap-2">
            <a href="<?= base_url('apoteker/stok_obat.php') ?>" class="btn btn-secondary btn-sm">
                <i class="bx bxs-box"></i> Stok Obat
            </a>
            <a href="<?= base_url('apoteker/alert_stok.php') ?>" class="btn btn-warning btn-sm">
                <i class="bx bxs-error-circle"></i> Peringatan Stok
            </a>
        </div>
    </div>

    <!-- Tab Status Ringkas (Semua / Menunggu / Diracik / Selesai / Lunas / Dikembalikan) -->
    <div class="rx-tabs">
        <a href="<?= $build_url(['status' => '', 'page' => 1]) ?>" class="rx-tab <?= $filter_status === '' ? 'is-active' : '' ?>">
            Semua (<?= $c_all ?>)
        </a>
        <a href="<?= $build_url(['status' => 'antrean', 'page' => 1]) ?>" class="rx-tab <?= $filter_status === 'antrean' ? 'is-active' : '' ?>">
            Menunggu (<?= $c_antrean ?>)
        </a>
        <a href="<?= $build_url(['status' => 'disiapkan', 'page' => 1]) ?>" class="rx-tab <?= $filter_status === 'disiapkan' ? 'is-active' : '' ?>">
            Diracik (<?= $c_disiapkan ?>)
        </a>
        <a href="<?= $build_url(['status' => 'selesai_belum_bayar', 'page' => 1]) ?>" class="rx-tab <?= $filter_status === 'selesai_belum_bayar' ? 'is-active' : '' ?>">
            Selesai • Blm Bayar (<?= $c_selesai_blm ?>)
        </a>
        <a href="<?= $build_url(['status' => 'lunas', 'page' => 1]) ?>" class="rx-tab <?= $filter_status === 'lunas' ? 'is-active-lunas' : '' ?>">
            <i class="bx bx-check-double"></i> Lunas (<?= $c_lunas ?>)
        </a>
        <a href="<?= $build_url(['status' => 'dikembalikan', 'page' => 1]) ?>" class="rx-tab <?= $filter_status === 'dikembalikan' ? 'is-active' : '' ?>">
            Dikembalikan (<?= $c_dikembalikan ?>)
        </a>
    </div>

    <!-- Filter 1 Baris -->
    <div class="card p-3 mb-4" style="background:var(--surface);">
        <form method="GET" action="<?= base_url('apoteker/antrean_resep.php') ?>" class="rx-filter-row">
            <?php if ($filter_status !== ''): ?>
                <input type="hidden" name="status" value="<?= e($filter_status) ?>">
            <?php endif; ?>

            <input type="text" name="q" value="<?= e($filter_q) ?>" class="form-control form-control-sm" placeholder="Cari pasien, RM, obat, atau #resep...">

            <select name="periode" id="rx-filter-periode" class="form-select form-select-sm" onchange="onRxPeriodeChange(this)">
                <option value="hari_ini" <?= $filter_periode === 'hari_ini' ? 'selected' : '' ?>>Hari Ini</option>
                <option value="aktif_semua" <?= $filter_periode === 'aktif_semua' ? 'selected' : '' ?>>Aktif (Semua Hari)</option>
                <option value="7_hari" <?= $filter_periode === '7_hari' ? 'selected' : '' ?>>7 Hari Terakhir</option>
                <option value="tanggal" <?= $filter_periode === 'tanggal' ? 'selected' : '' ?>>Tanggal Tertentu</option>
                <option value="semua" <?= $filter_periode === 'semua' ? 'selected' : '' ?>>Semua Tanggal</option>
            </select>

            <input type="date" name="tanggal" id="rx-filter-tanggal" value="<?= e($filter_tanggal ?: $today) ?>" class="form-control form-control-sm" onchange="onRxTanggalPick()">

            <select name="dokter" class="form-select form-select-sm">
                <option value="">Semua Dokter</option>
                <?php foreach ($dokters_list as $dl): ?>
                    <option value="<?= (int)$dl['id_dokter'] ?>" <?= $filter_dokter === (int)$dl['id_dokter'] ? 'selected' : '' ?>>
                        <?= e(format_nama_dokter($dl['nama_lengkap'])) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <select name="khusus" class="form-select form-select-sm">
                <option value="" <?= $filter_khusus === '' ? 'selected' : '' ?>>Semua Pasien</option>
                <option value="alergi" <?= $filter_khusus === 'alergi' ? 'selected' : '' ?>>Ada Alergi</option>
                <option value="prioritas" <?= $filter_khusus === 'prioritas' ? 'selected' : '' ?>>Darurat</option>
            </select>

            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-primary btn-sm" style="height:36px;">
                    <i class="bx bx-filter-alt"></i> Filter
                </button>
                <?php if ($has_filter): ?>
                    <a href="<?= base_url('apoteker/antrean_resep.php') ?>" class="btn btn-secondary btn-sm" style="height:36px; display:inline-flex; align-items:center;">
                        Reset
                    </a>
                <?php endif; ?>
            </div>
        </form>
    </div>

    <!-- Tabel Antrean Resep Ringkas -->
    <div class="card p-0 mb-4" style="background:var(--surface); overflow:hidden;">
        <div class="table-responsive">
            <table class="table mb-0" style="font-size:13.5px;">
                <thead>
                    <tr>
                        <th style="width:130px;">Resep &amp; Tanggal</th>
                        <th style="width:210px;">Pasien &amp; Dokter</th>
                        <th>Daftar Obat &amp; Aturan Pakai</th>
                        <th style="width:155px;">Status</th>
                        <th class="text-end" style="width:190px;">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($reseps)): ?>
                        <tr>
                            <td colspan="5" class="text-center py-5 text-muted">
                                <?= $filter_periode === 'hari_ini' && !$has_filter
                                    ? 'Belum ada resep masuk pada hari ini (' . e(tanggal_indo($today, true)) . ').'
                                    : 'Tidak ada resep sesuai filter yang dipilih.' ?>
                                <?php if ($g_aktif_kemarin > 0 && $filter_periode === 'hari_ini'): ?>
                                    <div class="mt-2">
                                        <a href="<?= $build_url(['periode' => 'aktif_semua', 'status' => '']) ?>" class="btn btn-secondary btn-sm">
                                            Lihat <?= $g_aktif_kemarin ?> Antrean Aktif Hari Sebelumnya
                                        </a>
                                    </div>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($reseps as $resep):
                            $id_rx     = (int)$resep['id_resep'];
                            $items     = $items_by_resep[$id_rx] ?? [];
                            $is_lunas  = (($resep['status_tagihan'] ?? '') === 'lunas');
                            $st        = $resep['status'];
                            $tgl_iso   = !empty($resep['created_at']) ? date('Y-m-d', strtotime($resep['created_at'])) : ($resep['tanggal_periksa'] ?? '');
                            $tgl_short = $tgl_iso ? date('d/m/Y', strtotime($tgl_iso)) : '-';
                            $kode_ant  = !empty($resep['nomor_antrian']) ? format_kode_antrian($resep['kode_antrian'] ?? null, (int)$resep['nomor_antrian']) : '';
                        ?>
                            <tr id="rx-row-<?= $id_rx ?>" style="<?= ($st === 'selesai' && $is_lunas) ? 'background:rgba(16,185,129,0.035);' : '' ?>">
                                <td style="white-space:nowrap;">
                                    <strong style="font-family:var(--font-heading); font-size:15px; color:var(--primary);">#<?= $id_rx ?></strong>
                                    <?php if ($kode_ant !== ''): ?>
                                        <span class="badge badge-purple" style="font-size:10px; margin-left:4px;"><?= e($kode_ant) ?></span>
                                    <?php endif; ?>
                                    <div style="font-size:11.5px; color:var(--text-main); font-weight:600; margin-top:2px;">
                                        <?= e($tgl_short) ?> &bull; <?= waktu_indo($resep['created_at']) ?>
                                    </div>
                                    <?php if ($resep['prioritas'] > 0): ?>
                                        <span class="badge badge-danger" style="font-size:9.5px; margin-top:2px;">Darurat</span>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <strong style="font-size:14px;"><?= e($resep['nama_pasien']) ?></strong>
                                    <div style="font-size:11.5px; color:var(--text-muted);"><?= e($resep['no_rm'] ?: 'Tamu') ?></div>
                                    <div style="font-size:11.5px; color:var(--primary-teal); font-weight:600; margin-top:2px;">
                                        <?= e(format_nama_dokter($resep['nama_dokter'])) ?>
                                    </div>
                                    <?php if (!empty($resep['alergi_obat'])): ?>
                                        <div style="font-size:11px; color:#991B1B; background:#FEE2E2; padding:2px 7px; border-radius:5px; margin-top:4px; display:inline-block;">
                                            <i class="bx bxs-shield-x"></i> Alergi: <?= e($resep['alergi_obat']) ?>
                                        </div>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <?php foreach ($items as $it):
                                        $stok_kurang = ((int)$it['stok'] < (int)$it['jumlah'] && $st !== 'selesai');
                                    ?>
                                        <div class="rx-med-item">
                                            <div class="d-flex align-items-baseline justify-content-between gap-2 flex-wrap">
                                                <div>
                                                    <strong><?= e($it['nama_obat']) ?></strong>
                                                    <span class="badge badge-secondary" style="font-size:10.5px; margin-left:4px;">
                                                        <?= (int)$it['jumlah'] ?> <?= e($it['satuan']) ?>
                                                    </span>
                                                    <?php if ($stok_kurang): ?>
                                                        <span class="badge badge-danger" style="font-size:10px;">Stok <?= (int)$it['stok'] ?></span>
                                                    <?php endif; ?>
                                                </div>
                                                <div style="font-size:11.5px; color:var(--text-muted);">
                                                    <?php if (!empty($it['dosis'])): ?>
                                                        <span class="badge badge-info" style="font-size:10px;"><?= e($it['dosis']) ?></span>
                                                    <?php endif; ?>
                                                    <span><?= e($it['aturan_pakai'] ?: '-') ?></span>
                                                    <?php if (!empty($it['lama_hari'])): ?>
                                                        <span>&bull; <?= (int)$it['lama_hari'] ?> hr</span>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                            <?php if (!empty($it['catatan'])): ?>
                                                <div style="font-size:11px; color:#92400E; margin-top:2px;">
                                                    <i class="bx bx-note"></i> <?= e($it['catatan']) ?>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                    <?php if (!empty($resep['catatan_apoteker'])): ?>
                                        <div style="font-size:11px; color:#B91C1C; margin-top:4px;">
                                            <strong>Catatan Apotek:</strong> <?= e($resep['catatan_apoteker']) ?>
                                        </div>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <?php if ($st === 'selesai' && $is_lunas): ?>
                                        <span class="badge badge-success" style="font-size:12px;">
                                            <i class="bx bx-check-double"></i> Lunas
                                        </span>
                                        <?php if (!empty($resep['no_kuitansi'])): ?>
                                            <div style="font-size:10.5px; color:var(--text-muted); margin-top:3px;"><?= e($resep['no_kuitansi']) ?></div>
                                        <?php endif; ?>
                                    <?php elseif ($st === 'selesai'): ?>
                                        <span class="badge badge-info">Selesai</span>
                                        <div style="font-size:11px; color:#B45309; font-weight:600; margin-top:3px;">Belum bayar kasir</div>
                                    <?php elseif ($st === 'disiapkan'): ?>
                                        <span class="badge badge-mint">Diracik</span>
                                        <div style="font-size:10.5px; color:<?= $is_lunas ? 'var(--success)' : 'var(--text-muted)' ?>; font-weight:600; margin-top:3px;">
                                            Kasir: <?= $is_lunas ? 'Sudah Lunas' : 'Belum bayar' ?>
                                        </div>
                                    <?php elseif ($st === 'antrean'): ?>
                                        <span class="badge badge-warning">Menunggu</span>
                                        <?php if ($is_lunas): ?>
                                            <div style="font-size:10.5px; color:var(--success); font-weight:600; margin-top:3px;">Kasir: Sudah Lunas</div>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="badge badge-danger">Dikembalikan</span>
                                    <?php endif; ?>
                                </td>

                                <td class="text-end" style="white-space:nowrap;">
                                    <div class="d-inline-flex align-items-center justify-content-end gap-1">
                                        <?php if ($st === 'antrean'): ?>
                                            <form method="POST" action="<?= base_url('apoteker/antrean_resep.php') ?>" class="d-inline">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="id_resep" value="<?= $id_rx ?>">
                                                <input type="hidden" name="action" value="siapkan">
                                                <input type="hidden" name="return_query" value="<?= e($current_query_str) ?>">
                                                <button type="submit" class="btn btn-secondary btn-sm">
                                                    <i class="bx bxs-flask"></i> Siapkan
                                                </button>
                                            </form>
                                        <?php elseif ($st === 'disiapkan'): ?>
                                            <form method="POST" action="<?= base_url('apoteker/antrean_resep.php') ?>" class="d-inline" onsubmit="return confirmSubmit(event, 'Selesaikan Resep #<?= $id_rx ?>?', 'Stok obat akan otomatis dipotong.')">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="id_resep" value="<?= $id_rx ?>">
                                                <input type="hidden" name="action" value="selesai">
                                                <input type="hidden" name="return_query" value="<?= e($current_query_str) ?>">
                                                <button type="submit" class="btn btn-primary btn-sm">
                                                    <i class="bx bx-check-double"></i> Selesai
                                                </button>
                                            </form>
                                        <?php endif; ?>

                                        <a href="<?= base_url('apoteker/detail_resep.php?id_resep=' . $id_rx) ?>" class="btn btn-ghost btn-sm" title="Detail &amp; Cetak Resep">
                                            <i class="bx bx-show" style="font-size:17px;"></i>
                                        </a>

                                        <?php if ($st !== 'selesai'): ?>
                                            <button type="button" class="btn btn-ghost btn-sm text-danger" onclick="modalKembalikan(<?= $id_rx ?>)" title="Kembalikan ke Dokter">
                                                <i class="bx bx-undo" style="font-size:17px;"></i>
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php if ($total_pages > 1): ?>
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 px-4 py-3 border-top" style="font-size:12.5px;">
                <span class="text-muted">
                    Menampilkan <strong><?= $offset + 1 ?>–<?= min($offset + $per_page, $total_rows) ?></strong> dari <strong><?= $total_rows ?></strong> resep
                </span>
                <div class="d-flex gap-1">
                    <?php if ($page > 1): ?>
                        <a href="<?= $build_url(['page' => $page - 1]) ?>" class="btn btn-secondary btn-sm">&laquo; Prev</a>
                    <?php endif; ?>
                    <?php for ($p = 1; $p <= $total_pages; $p++): ?>
                        <a href="<?= $build_url(['page' => $p]) ?>" class="btn <?= $p === $page ? 'btn-primary' : 'btn-secondary' ?> btn-sm"><?= $p ?></a>
                    <?php endfor; ?>
                    <?php if ($page < $total_pages): ?>
                        <a href="<?= $build_url(['page' => $page + 1]) ?>" class="btn btn-secondary btn-sm">Next &raquo;</a>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <!-- Modal Kembalikan ke Dokter -->
    <div id="modal-kembalikan" class="modal-backdrop" onclick="if(event.target===this) closeModalKembalikan()" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.55); z-index:9999; align-items:center; justify-content:center; backdrop-filter:blur(3px);">
        <div class="card p-4" style="max-width:460px; width:92%; background:var(--surface); border-radius:12px;">
            <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom">
                <h4 style="margin:0; font-family:var(--font-heading);"><i class="bx bx-undo text-danger"></i> Kembalikan ke Dokter</h4>
                <button type="button" class="btn btn-ghost btn-sm" onclick="closeModalKembalikan()" style="font-size:20px;">&times;</button>
            </div>
            <form method="POST" action="<?= base_url('apoteker/antrean_resep.php') ?>" id="form-kembalikan">
                <?= csrf_field() ?>
                <input type="hidden" name="id_resep" id="kembalikan-id-resep" value="">
                <input type="hidden" name="action" value="kembalikan">
                <input type="hidden" name="return_query" value="<?= e($current_query_str) ?>">
                <div class="mb-3">
                    <label class="form-label font-bold required">Alasan Pengembalian</label>
                    <textarea name="catatan_apoteker" class="form-control" rows="3" required placeholder="Contoh: Stok obat habis / mohon konfirmasi alternatif"></textarea>
                </div>
                <div class="d-flex justify-content-end gap-2">
                    <button type="button" class="btn btn-secondary btn-sm" onclick="closeModalKembalikan()">Batal</button>
                    <button type="submit" class="btn btn-danger btn-sm">Kembalikan</button>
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
        if (periodeSel) periodeSel.value = 'tanggal';
    }

    function confirmSubmit(e, title, text) {
        e.preventDefault();
        const form = e.target;
        Swal.fire({
            title: title,
            text: text,
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'Ya, Selesai',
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
        modal.classList.add('is-open');
    }

    function closeModalKembalikan() {
        const modal = document.getElementById('modal-kembalikan');
        if (!modal) return;
        modal.classList.remove('is-open');
        modal.style.display = 'none';
    }

    // Auto-polling 8 detik: deteksi resep baru ATAU pembayaran kasir yang baru lunas
    var lastActiveCount = <?= (int)$g_active_count ?>;
    var lastLunasAll    = <?= (int)$g_lunas_all ?>;
    if (window.antreanResepTimer) {
        clearInterval(window.antreanResepTimer);
        window.antreanResepTimer = null;
    }
    var antreanResepTimer = setInterval(() => {
        if (!document.getElementById('modal-kembalikan')) {
            clearInterval(antreanResepTimer);
            antreanResepTimer = null;
            return;
        }
        fetch('<?= base_url('api/resep_antrian.php') ?>', { cache: 'no-store' })
            .then(res => res.json())
            .then(res => {
                if (res.status === 'success' && document.getElementById('modal-kembalikan')) {
                    const curActive = (res.counts.total_antrean || 0) + (res.counts.total_disiapkan || 0);
                    const curLunas  = res.counts.total_lunas_all ?? (res.counts.total_lunas_today || 0);
                    if (curActive > lastActiveCount || curLunas !== lastLunasAll) {
                        const msg = curActive > lastActiveCount
                            ? 'Resep baru masuk dari dokter!'
                            : 'Pembayaran kasir diperbarui (Lunas)!';
                        if (window.DENTARA && typeof DENTARA.toast === 'function') {
                            DENTARA.toast('info', msg);
                        }
                        setTimeout(() => {
                            if (window.DENTARA && typeof DENTARA.loadPage === 'function') {
                                DENTARA.loadPage(window.location.href, false);
                            } else {
                                window.location.reload();
                            }
                        }, 1000);
                    }
                }
            })
            .catch(() => {});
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
