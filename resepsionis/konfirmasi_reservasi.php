<?php
/**
 * DENTARA - Portal Resepsionis: Manajemen Jadwal & Konfirmasi Reservasi
 * File: resepsionis/konfirmasi_reservasi.php
 */

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout_staff.php';

require_role(['resepsionis', 'admin']);

// ====================================================================
// HANDLE POST: Setujui / Tolak / Check-In 1-Klik / Reschedule / No-Show
// ====================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $return_query = '';
    if (!empty($_POST['return_query'])) {
        parse_str((string)$_POST['return_query'], $parsed_q);
        $clean_q = [];
        foreach (['status', 'periode', 'tanggal', 'dokter', 'q'] as $k) {
            if (isset($parsed_q[$k]) && is_string($parsed_q[$k]) && $parsed_q[$k] !== '') {
                $clean_q[$k] = $parsed_q[$k];
            }
        }
        if (!empty($clean_q)) {
            $return_query = '?' . http_build_query($clean_q);
        }
    }
    $redirect_back = base_url('resepsionis/konfirmasi_reservasi.php' . $return_query);

    if (!verify_csrf()) {
        set_flash('error', 'Token Kadaluarsa', 'Silakan ulangi aksi Anda.');
        header('Location: ' . $redirect_back);
        exit;
    }

    $action = trim((string)($_POST['action'] ?? ''));
    $id_res = (int)($_POST['id_reservasi'] ?? 0);
    $today  = date('Y-m-d');

    if ($id_res <= 0) {
        set_flash('error', 'Tidak Valid', 'Data reservasi tidak ditemukan.');
        header('Location: ' . $redirect_back);
        exit;
    }

    try {
        // Ambil detail reservasi target
        $stmt_get = $pdo->prepare("
            SELECT r.*, COALESCE(p.nama_pasien, r.nama_tamu) AS nama_pasien,
                   u.nama_lengkap AS nama_dokter
            FROM reservasi r
            LEFT JOIN pasien p ON r.id_pasien = p.id_pasien
            JOIN dokter d ON r.id_dokter = d.id_dokter
            JOIN pengguna u ON d.id_pengguna = u.id_pengguna
            WHERE r.id_reservasi = ?
        ");
        $stmt_get->execute([$id_res]);
        $res = $stmt_get->fetch();

        if (!$res) {
            throw new Exception('Reservasi tidak ditemukan di sistem.');
        }

        if ($action === 'setujui') {
            $stmt_u = $pdo->prepare("UPDATE reservasi SET status = 'dikonfirmasi' WHERE id_reservasi = ?");
            $stmt_u->execute([$id_res]);

            if (!empty($res['id_pasien'])) {
                kirim_notifikasi_pasien(
                    $pdo,
                    (int)$res['id_pasien'],
                    'Reservasi Dikonfirmasi!',
                    "Reservasi Anda kode {$res['kode_booking']} pada " . tanggal_indo($res['tanggal'], true) . " pukul " . substr($res['jam'], 0, 5) . " WIB telah dikonfirmasi."
                );
            }
            catat_log($pdo, 'KONFIRMASI_RESERVASI', "Menyetujui reservasi {$res['kode_booking']} ({$res['nama_pasien']})");
            set_flash('success', 'Reservasi Disetujui', "Jadwal {$res['nama_pasien']} ({$res['kode_booking']}) telah dikonfirmasi.");

        } elseif ($action === 'tolak') {
            $alasan = trim((string)($_POST['alasan_tolak'] ?? ''));
            if ($alasan === '') {
                $alasan = 'Jadwal dokter berhalangan';
            }
            $stmt_u = $pdo->prepare("
                UPDATE reservasi
                SET status = 'dibatalkan',
                    keluhan = CONCAT(COALESCE(keluhan, ''), CASE WHEN COALESCE(keluhan, '') = '' THEN '' ELSE ' ' END, '[Ditolak: ', ?, ']')
                WHERE id_reservasi = ?
            ");
            $stmt_u->execute([$alasan, $id_res]);

            if (!empty($res['id_pasien'])) {
                kirim_notifikasi_pasien(
                    $pdo,
                    (int)$res['id_pasien'],
                    'Reservasi Tidak Dapat Disetujui',
                    "Maaf, reservasi kode {$res['kode_booking']} dibatalkan: {$alasan}. Silakan pilih jadwal lain."
                );
            }
            catat_log($pdo, 'TOLAK_RESERVASI', "Menolak reservasi {$res['kode_booking']}: {$alasan}");
            set_flash('info', 'Reservasi Ditolak', "Reservasi {$res['kode_booking']} telah dibatalkan.");

        } elseif ($action === 'noshow') {
            if (in_array($res['status'], ['selesai', 'dibatalkan'], true)) {
                throw new Exception('Reservasi ini sudah selesai atau dibatalkan.');
            }
            $stmt_u = $pdo->prepare("
                UPDATE reservasi
                SET status = 'dibatalkan',
                    catatan_reschedule = CONCAT(COALESCE(catatan_reschedule, ''), CASE WHEN COALESCE(catatan_reschedule, '') = '' THEN '' ELSE ' | ' END, 'Tidak Hadir (No-Show)')
                WHERE id_reservasi = ?
            ");
            $stmt_u->execute([$id_res]);

            if (!empty($res['id_pasien'])) {
                kirim_notifikasi_pasien(
                    $pdo,
                    (int)$res['id_pasien'],
                    'Status Kunjungan: Tidak Hadir',
                    "Reservasi kode {$res['kode_booking']} tanggal " . tanggal_indo($res['tanggal']) . " ditandai tidak hadir (No-Show). Silakan buat jadwal baru jika masih ingin berkunjung."
                );
            }
            catat_log($pdo, 'RESERVASI_NOSHOW', "Menandai No-Show reservasi {$res['kode_booking']} ({$res['nama_pasien']})");
            set_flash('info', 'Ditandai Tidak Hadir', "Reservasi {$res['kode_booking']} dibatalkan (No-Show) dan kuota dokter kembali terbuka.");

        } elseif ($action === 'checkin') {
            if ($res['status'] !== 'dikonfirmasi') {
                throw new Exception('Hanya reservasi berstatus Dikonfirmasi yang dapat di-check-in.');
            }
            if ($res['tanggal'] !== $today) {
                throw new Exception('Check-in hanya dapat dilakukan untuk jadwal hari ini (' . tanggal_indo($today) . ').');
            }

            // Pastikan belum punya antrean
            $stmt_ex = $pdo->prepare("SELECT kode_antrian, nomor_antrian FROM antrian WHERE id_reservasi = ? LIMIT 1");
            $stmt_ex->execute([$id_res]);
            if ($stmt_ex->fetch()) {
                throw new Exception('Pasien ini sudah memiliki nomor antrean.');
            }

            $pdo->beginTransaction();
            $id_doc = (int)$res['id_dokter'];
            $ruang  = resolve_info_ruang_dokter($pdo, $id_doc, $today, $res['jam'] ?? null);

            $stmt_next = $pdo->prepare("SELECT COALESCE(MAX(nomor_antrian), 0) + 1 FROM antrian WHERE id_dokter = ? AND tanggal = ?");
            $stmt_next->execute([$id_doc, $today]);
            $next_nomor   = (int)$stmt_next->fetchColumn();
            $kode_antrian = format_kode_antrian(null, $next_nomor, $ruang['prefix']);

            $stmt_ins = $pdo->prepare("
                INSERT INTO antrian (id_reservasi, id_dokter, tanggal, nomor_antrian, kode_antrian, kode_ruangan, nama_ruangan, prioritas, status, waktu_checkin)
                VALUES (?, ?, ?, ?, ?, ?, ?, 0, 'menunggu', CURRENT_TIMESTAMP)
            ");
            $stmt_ins->execute([$id_res, $id_doc, $today, $next_nomor, $kode_antrian, $ruang['kode_ruangan'], $ruang['nama_ruangan']]);

            $stmt_upd = $pdo->prepare("UPDATE reservasi SET status = 'check_in' WHERE id_reservasi = ?");
            $stmt_upd->execute([$id_res]);
            $pdo->commit();

            $_SESSION['tv_res_ping'] = ['ts' => (int)round(microtime(true) * 1000)];
            catat_log($pdo, 'CHECKIN_RESERVASI', "Check-In 1-klik {$res['kode_booking']} ({$res['nama_pasien']}) -> {$kode_antrian}");
            set_flash('success', 'Check-In Berhasil!', "{$res['nama_pasien']} masuk antrean {$kode_antrian} ({$ruang['nama_ruangan']}).");

        } elseif ($action === 'reschedule') {
            if (!in_array($res['status'], ['menunggu', 'dikonfirmasi'], true)) {
                throw new Exception('Hanya reservasi berstatus Menunggu atau Dikonfirmasi yang dapat dijadwal ulang.');
            }
            $new_dokter  = (int)($_POST['new_id_dokter'] ?? 0);
            $new_tanggal = trim((string)($_POST['new_tanggal'] ?? ''));
            $new_jam     = trim((string)($_POST['new_jam'] ?? ''));
            $alasan_rsc  = trim((string)($_POST['alasan_reschedule'] ?? ''));

            if ($new_dokter <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $new_tanggal) || !preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $new_jam)) {
                throw new Exception('Dokter, tanggal, dan jam baru wajib diisi dengan benar.');
            }
            if (strlen($new_jam) === 5) {
                $new_jam .= ':00';
            }

            // Cek ketersediaan jadwal & kuota dokter jika pindah tanggal atau pindah dokter
            $same_slot = ($new_dokter === (int)$res['id_dokter'] && $new_tanggal === $res['tanggal']);
            if (!$same_slot) {
                $cek = cek_ketersediaan_jadwal_dokter($pdo, $new_dokter, $new_tanggal);
                if (!$cek['status']) {
                    throw new Exception($cek['message']);
                }
            }

            $old_info = tanggal_indo($res['tanggal']) . ' ' . substr($res['jam'], 0, 5);
            $note_rsc = "Dari {$old_info}" . ($alasan_rsc !== '' ? " ({$alasan_rsc})" : '');

            $stmt_u = $pdo->prepare("
                UPDATE reservasi
                SET id_dokter = ?, tanggal = ?, jam = ?, status = 'dikonfirmasi', catatan_reschedule = ?
                WHERE id_reservasi = ?
            ");
            $stmt_u->execute([$new_dokter, $new_tanggal, $new_jam, mb_substr($note_rsc, 0, 255), $id_res]);

            // Ambil nama dokter baru
            $stmt_dn = $pdo->prepare("SELECT u.nama_lengkap FROM dokter d JOIN pengguna u ON d.id_pengguna = u.id_pengguna WHERE d.id_dokter = ?");
            $stmt_dn->execute([$new_dokter]);
            $nama_dok_baru = format_nama_dokter((string)$stmt_dn->fetchColumn());

            if (!empty($res['id_pasien'])) {
                kirim_notifikasi_pasien(
                    $pdo,
                    (int)$res['id_pasien'],
                    'Jadwal Reservasi Diperbarui',
                    "Jadwal reservasi {$res['kode_booking']} telah dijadwal ulang ke " . tanggal_indo($new_tanggal, true) . " pukul " . substr($new_jam, 0, 5) . " WIB bersama {$nama_dok_baru}."
                );
            }

            catat_log($pdo, 'RESCHEDULE_RESERVASI', "Reschedule {$res['kode_booking']} ke {$new_tanggal} " . substr($new_jam, 0, 5) . " ({$nama_dok_baru})");
            set_flash('success', 'Jadwal Diperbarui!', "Reservasi {$res['kode_booking']} dipindahkan ke " . tanggal_indo($new_tanggal) . " pukul " . substr($new_jam, 0, 5) . " WIB.");
        }
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        set_flash('error', 'Gagal Memproses', $e->getMessage());
    }

    header('Location: ' . $redirect_back);
    exit;
}

render_staff_layout('Jadwal & Konfirmasi Reservasi', function() {
    global $pdo;

    $today = date('Y-m-d');

    $allowed_status = ['', 'menunggu', 'dikonfirmasi', 'check_in', 'selesai', 'dibatalkan'];
    $filter_status = trim((string)($_GET['status'] ?? ''));
    if (!in_array($filter_status, $allowed_status, true)) {
        $filter_status = '';
    }

    $allowed_periode = ['hari_ini', 'mendatang', 'tanggal', 'semua'];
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
    $filter_q = trim((string)($_GET['q'] ?? ''));
    $has_filter = ($filter_status !== '' || $filter_periode !== 'hari_ini' || $filter_dokter > 0 || $filter_q !== '');

    $base_params = [
        'status'  => $filter_status,
        'periode' => $filter_periode,
        'tanggal' => $filter_periode === 'tanggal' ? $filter_tanggal : '',
        'dokter'  => $filter_dokter > 0 ? (string)$filter_dokter : '',
        'q'       => $filter_q,
    ];
    $build_url = static function(array $overrides = []) use ($base_params): string {
        $merged = array_merge($base_params, $overrides);
        $clean = [];
        foreach ($merged as $k => $v) {
            if ($v === '' || $v === null) continue;
            if ($k === 'periode' && $v === 'hari_ini') continue;
            if ($k === 'tanggal' && ($merged['periode'] ?? 'hari_ini') !== 'tanggal') continue;
            $clean[$k] = $v;
        }
        $qs = http_build_query($clean);
        return base_url('resepsionis/konfirmasi_reservasi.php' . ($qs !== '' ? '?' . $qs : ''));
    };
    $current_query_str = http_build_query(array_filter($base_params, static fn($v) => $v !== ''));

    // Daftar dokter aktif (untuk filter & modal reschedule)
    $dokters_list = $pdo->query("
        SELECT d.id_dokter, d.spesialisasi, u.nama_lengkap
        FROM dokter d
        JOIN pengguna u ON d.id_pengguna = u.id_pengguna
        WHERE u.status = 'aktif'
        ORDER BY d.id_dokter ASC
    ")->fetchAll();

    // Total global reservasi berstatus 'menunggu' (hari ini & mendatang) sebagai pengingat cepat
    $stmt_pending_all = $pdo->prepare("SELECT COUNT(*) FROM reservasi WHERE status = 'menunggu' AND tanggal >= ?");
    $stmt_pending_all->execute([$today]);
    $total_menunggu_global = (int)$stmt_pending_all->fetchColumn();

    // Klausa WHERE non-status
    $where_base = [];
    $params_base = [];

    if ($filter_periode === 'hari_ini') {
        $where_base[] = "r.tanggal = ?";
        $params_base[] = $today;
    } elseif ($filter_periode === 'mendatang') {
        $where_base[] = "r.tanggal >= ?";
        $params_base[] = $today;
    } elseif ($filter_periode === 'tanggal' && $filter_tanggal !== '') {
        $where_base[] = "r.tanggal = ?";
        $params_base[] = $filter_tanggal;
    }

    if ($filter_dokter > 0) {
        $where_base[] = "r.id_dokter = ?";
        $params_base[] = $filter_dokter;
    }

    if ($filter_q !== '') {
        $like = '%' . $filter_q . '%';
        $where_base[] = "(r.kode_booking LIKE ? OR COALESCE(p.nama_pasien, r.nama_tamu) LIKE ? OR p.no_rm LIKE ? OR u.nama_lengkap LIKE ?)";
        array_push($params_base, $like, $like, $like, $like);
    }

    $where_base_sql = !empty($where_base) ? ('WHERE ' . implode(' AND ', $where_base)) : '';

    // Counter per status
    $stmt_cnt = $pdo->prepare("
        SELECT r.status, COUNT(*) AS jml
        FROM reservasi r
        LEFT JOIN pasien p ON r.id_pasien = p.id_pasien
        JOIN dokter d ON r.id_dokter = d.id_dokter
        JOIN pengguna u ON d.id_pengguna = u.id_pengguna
        {$where_base_sql}
        GROUP BY r.status
    ");
    $stmt_cnt->execute($params_base);
    $status_counts = ['menunggu' => 0, 'dikonfirmasi' => 0, 'check_in' => 0, 'selesai' => 0, 'dibatalkan' => 0];
    foreach ($stmt_cnt->fetchAll() as $sc) {
        if (isset($status_counts[$sc['status']])) {
            $status_counts[$sc['status']] = (int)$sc['jml'];
        }
    }
    $total_all = array_sum($status_counts);

    // Query utama daftar reservasi
    $where_main  = $where_base;
    $params_main = $params_base;
    if ($filter_status !== '') {
        $where_main[] = "r.status = ?";
        $params_main[] = $filter_status;
    }
    $where_main_sql = !empty($where_main) ? ('WHERE ' . implode(' AND ', $where_main)) : '';

    $stmt_list = $pdo->prepare("
        SELECT r.*,
               COALESCE(p.nama_pasien, r.nama_tamu) AS nama_pasien,
               COALESCE(p.no_hp, r.no_hp_tamu) AS no_hp,
               p.no_rm,
               u.nama_lengkap AS nama_dokter, d.spesialisasi,
               l.nama_layanan,
               a.kode_antrian, a.nomor_antrian, a.nama_ruangan AS ruang_antrian
        FROM reservasi r
        LEFT JOIN pasien p ON r.id_pasien = p.id_pasien
        JOIN dokter d ON r.id_dokter = d.id_dokter
        JOIN pengguna u ON d.id_pengguna = u.id_pengguna
        LEFT JOIN layanan l ON r.id_layanan = l.id_layanan
        LEFT JOIN antrian a ON a.id_reservasi = r.id_reservasi
        {$where_main_sql}
        ORDER BY
            FIELD(r.status, 'menunggu', 'dikonfirmasi', 'check_in', 'selesai', 'dibatalkan') ASC,
            r.tanggal ASC,
            r.jam ASC
        LIMIT 100
    ");
    $stmt_list->execute($params_main);
    $reservasis = $stmt_list->fetchAll();

    // Siapkan data JSON ringan untuk modal Reschedule
    $res_modal_map = [];
    foreach ($reservasis as $row) {
        $res_modal_map[(int)$row['id_reservasi']] = [
            'id_reservasi' => (int)$row['id_reservasi'],
            'kode_booking' => $row['kode_booking'],
            'nama_pasien'  => $row['nama_pasien'],
            'id_dokter'    => (int)$row['id_dokter'],
            'nama_dokter'  => format_nama_dokter($row['nama_dokter']),
            'tanggal'      => $row['tanggal'],
            'tanggal_indo' => tanggal_indo($row['tanggal'], true),
            'jam'          => substr((string)$row['jam'], 0, 5),
        ];
    }
?>
<style>
    .res-tabs {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        margin-bottom: 14px;
    }
    .res-tab {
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
    .res-tab:hover {
        border-color: var(--primary);
        color: var(--primary);
    }
    .res-tab.is-active {
        background: var(--primary);
        border-color: var(--primary);
        color: #FFFFFF;
    }
    .res-filter-row {
        display: grid;
        grid-template-columns: minmax(180px, 1.4fr) 165px 150px minmax(160px, 1fr) auto;
        gap: 10px;
        align-items: center;
    }
    @media (max-width: 960px) {
        .res-filter-row {
            grid-template-columns: repeat(2, minmax(0, 1fr));
        }
    }
    @media (max-width: 600px) {
        .res-filter-row {
            grid-template-columns: 1fr;
        }
    }
</style>

<div class="fade-in">
    <!-- Header Ringkas -->
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-3 mb-4">
        <div class="d-flex align-items-center gap-3 flex-wrap">
            <h1 style="font-size:var(--text-2xl); margin:0; font-family:var(--font-heading);">Jadwal &amp; Konfirmasi Reservasi</h1>
            <?php if ($total_menunggu_global > 0): ?>
                <a href="<?= $build_url(['periode' => 'mendatang', 'status' => 'menunggu']) ?>" class="badge badge-warning" style="font-size:12px; padding:5px 12px; text-decoration:none;">
                    <i class="bx bx-time-five"></i> <?= $total_menunggu_global ?> Menunggu Konfirmasi
                </a>
            <?php endif; ?>
        </div>
        <div class="d-flex gap-2">
            <a href="<?= base_url('resepsionis/checkin.php') ?>" class="btn btn-secondary btn-sm">
                <i class="bx bx-qr-scan"></i> Scan QR
            </a>
            <a href="<?= base_url('resepsionis/walkin.php') ?>" class="btn btn-primary btn-sm">
                <i class="bx bx-user-plus"></i> Walk-In
            </a>
        </div>
    </div>

    <!-- Tab Status -->
    <div class="res-tabs">
        <a href="<?= $build_url(['status' => '']) ?>" class="res-tab <?= $filter_status === '' ? 'is-active' : '' ?>">
            Semua (<?= $total_all ?>)
        </a>
        <a href="<?= $build_url(['status' => 'menunggu']) ?>" class="res-tab <?= $filter_status === 'menunggu' ? 'is-active' : '' ?>">
            Menunggu (<?= $status_counts['menunggu'] ?>)
        </a>
        <a href="<?= $build_url(['status' => 'dikonfirmasi']) ?>" class="res-tab <?= $filter_status === 'dikonfirmasi' ? 'is-active' : '' ?>">
            Dikonfirmasi (<?= $status_counts['dikonfirmasi'] ?>)
        </a>
        <a href="<?= $build_url(['status' => 'check_in']) ?>" class="res-tab <?= $filter_status === 'check_in' ? 'is-active' : '' ?>">
            Check-In (<?= $status_counts['check_in'] ?>)
        </a>
        <a href="<?= $build_url(['status' => 'selesai']) ?>" class="res-tab <?= $filter_status === 'selesai' ? 'is-active' : '' ?>">
            Selesai (<?= $status_counts['selesai'] ?>)
        </a>
        <a href="<?= $build_url(['status' => 'dibatalkan']) ?>" class="res-tab <?= $filter_status === 'dibatalkan' ? 'is-active' : '' ?>">
            Dibatalkan (<?= $status_counts['dibatalkan'] ?>)
        </a>
    </div>

    <!-- Baris Filter 1 Baris -->
    <div class="card p-3 mb-4" style="background:var(--surface);">
        <form method="GET" action="<?= base_url('resepsionis/konfirmasi_reservasi.php') ?>" class="res-filter-row">
            <?php if ($filter_status !== ''): ?>
                <input type="hidden" name="status" value="<?= e($filter_status) ?>">
            <?php endif; ?>

            <input type="text" name="q" value="<?= e($filter_q) ?>" class="form-control form-control-sm" placeholder="Cari kode booking, pasien, No. RM...">

            <select name="periode" id="res-filter-periode" class="form-select form-select-sm" onchange="onResPeriodeChange(this)">
                <option value="hari_ini" <?= $filter_periode === 'hari_ini' ? 'selected' : '' ?>>Hari Ini</option>
                <option value="mendatang" <?= $filter_periode === 'mendatang' ? 'selected' : '' ?>>Mendatang (&ge; Hari Ini)</option>
                <option value="tanggal" <?= $filter_periode === 'tanggal' ? 'selected' : '' ?>>Tanggal Tertentu</option>
                <option value="semua" <?= $filter_periode === 'semua' ? 'selected' : '' ?>>Semua Tanggal</option>
            </select>

            <input type="date" name="tanggal" id="res-filter-tanggal" value="<?= e($filter_tanggal ?: $today) ?>" class="form-control form-control-sm" onchange="onResTanggalPick()">

            <select name="dokter" class="form-select form-select-sm">
                <option value="">Semua Dokter</option>
                <?php foreach ($dokters_list as $dl): ?>
                    <option value="<?= (int)$dl['id_dokter'] ?>" <?= $filter_dokter === (int)$dl['id_dokter'] ? 'selected' : '' ?>>
                        <?= e(format_nama_dokter($dl['nama_lengkap'])) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-primary btn-sm" style="height:36px;">
                    <i class="bx bx-filter-alt"></i> Filter
                </button>
                <?php if ($has_filter): ?>
                    <a href="<?= base_url('resepsionis/konfirmasi_reservasi.php') ?>" class="btn btn-secondary btn-sm" style="height:36px; display:inline-flex; align-items:center;">
                        Reset
                    </a>
                <?php endif; ?>
            </div>
        </form>
    </div>

    <!-- Tabel Reservasi -->
    <div class="card p-0" style="background:var(--surface); overflow:hidden;">
        <div class="table-responsive">
            <table class="table mb-0" style="font-size:13.5px;">
                <thead>
                    <tr>
                        <th style="width:130px;">Kode &amp; Status</th>
                        <th style="width:130px;">Jadwal</th>
                        <th>Pasien</th>
                        <th>Dokter &amp; Layanan</th>
                        <th>Keluhan</th>
                        <th class="text-end" style="width:240px;">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($reservasis)): ?>
                        <tr>
                            <td colspan="6" class="text-center py-5 text-muted">
                                Tidak ada data reservasi pada filter ini.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($reservasis as $r):
                            $st = $r['status'];
                            $st_badge = match ($st) {
                                'menunggu'     => '<span class="badge badge-warning">Menunggu</span>',
                                'dikonfirmasi' => '<span class="badge badge-info">Dikonfirmasi</span>',
                                'check_in'     => '<span class="badge badge-mint">Check-In</span>',
                                'selesai'      => '<span class="badge badge-success">Selesai</span>',
                                'dibatalkan'   => '<span class="badge badge-danger">Dibatalkan</span>',
                                default        => '<span class="badge badge-secondary">' . e(ucfirst($st)) . '</span>'
                            };

                            $nama_dok_tampil = format_nama_dokter($r['nama_dokter']);
                            $jam_tampil = substr((string)$r['jam'], 0, 5);
                            $tgl_tampil = tanggal_indo($r['tanggal']);

                            // Siapkan link Pengingat WhatsApp otomatis
                            $phone_clean = preg_replace('/[^0-9]/', '', (string)($r['no_hp'] ?? ''));
                            if (substr($phone_clean, 0, 1) === '0') {
                                $phone_clean = '62' . substr($phone_clean, 1);
                            }
                            $wa_msg = $st === 'menunggu'
                                ? "Halo {$r['nama_pasien']}, kami dari DENTARA Dental Care ingin mengonfirmasi pengajuan jadwal Anda pada {$tgl_tampil} pukul {$jam_tampil} WIB bersama {$nama_dok_tampil} (Kode: {$r['kode_booking']})."
                                : "Halo {$r['nama_pasien']}, pengingat jadwal kunjungan Anda di DENTARA Dental Care pada {$tgl_tampil} pukul {$jam_tampil} WIB bersama {$nama_dok_tampil} (Kode Booking: {$r['kode_booking']}). Mohon hadir 10 menit sebelumnya.";
                            $wa_url = $phone_clean !== '' ? ('https://wa.me/' . $phone_clean . '?text=' . rawurlencode($wa_msg)) : '';

                            $is_today_res = ($r['tanggal'] === $today);
                            $kode_ant = !empty($r['kode_antrian']) ? $r['kode_antrian'] : (!empty($r['nomor_antrian']) ? ('#' . $r['nomor_antrian']) : '');
                        ?>
                            <tr id="res-row-<?= (int)$r['id_reservasi'] ?>">
                                <td>
                                    <strong style="font-family:var(--font-heading); font-size:15px; color:var(--primary);"><?= e($r['kode_booking']) ?></strong>
                                    <div class="d-flex flex-wrap gap-1 mt-1">
                                        <?= $st_badge ?>
                                        <?php if ($kode_ant !== ''): ?>
                                            <span class="badge badge-purple" style="font-size:10px;"><?= e($kode_ant) ?></span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td style="white-space:nowrap;">
                                    <strong><?= e(date('d/m/Y', strtotime($r['tanggal']))) ?></strong>
                                    <div style="font-size:12px; color:var(--primary); font-weight:700;"><?= e($jam_tampil) ?> WIB</div>
                                    <?php if (!empty($r['catatan_reschedule'])): ?>
                                        <span class="badge badge-warning" style="font-size:9.5px; margin-top:2px;" title="<?= e($r['catatan_reschedule']) ?>">Diubah</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <strong><?= e($r['nama_pasien']) ?></strong>
                                    <div style="font-size:11.5px; color:var(--text-muted);">
                                        <?= $r['no_rm'] ? e($r['no_rm']) : 'Pasien Baru' ?>
                                        <?= $r['no_hp'] ? ' &bull; ' . e($r['no_hp']) : '' ?>
                                    </div>
                                </td>
                                <td>
                                    <div style="font-weight:600;"><?= e($nama_dok_tampil) ?></div>
                                    <div style="font-size:11.5px; color:var(--text-muted);"><?= e($r['nama_layanan'] ?: 'Pemeriksaan Umum') ?></div>
                                </td>
                                <td style="max-width:210px; font-size:12.5px; color:var(--text-muted);">
                                    <?= e($r['keluhan'] ?: '-') ?>
                                    <?php if (!empty($r['catatan_reschedule'])): ?>
                                        <div style="font-size:11px; color:#B45309; margin-top:2px;"><?= e($r['catatan_reschedule']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end" style="white-space:nowrap;">
                                    <div class="d-inline-flex align-items-center justify-content-end gap-1 flex-wrap">
                                        <?php if ($st === 'menunggu'): ?>
                                            <form method="POST" action="<?= base_url('resepsionis/konfirmasi_reservasi.php') ?>" class="d-inline">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="setujui">
                                                <input type="hidden" name="id_reservasi" value="<?= (int)$r['id_reservasi'] ?>">
                                                <input type="hidden" name="return_query" value="<?= e($current_query_str) ?>">
                                                <button type="submit" class="btn btn-primary btn-sm" title="Setujui Reservasi">
                                                    <i class="bx bx-check"></i> Setujui
                                                </button>
                                            </form>
                                            <button type="button" class="btn btn-secondary btn-sm" onclick="bukaModalReschedule(<?= (int)$r['id_reservasi'] ?>)" title="Ubah Jadwal (Reschedule)">
                                                <i class="bx bx-calendar-edit"></i>
                                            </button>
                                            <button type="button" class="btn btn-outline-danger btn-sm" onclick="tolakReservasi(<?= (int)$r['id_reservasi'] ?>, '<?= e($r['kode_booking']) ?>')" title="Tolak Reservasi">
                                                <i class="bx bx-x"></i>
                                            </button>

                                        <?php elseif ($st === 'dikonfirmasi'): ?>
                                            <?php if ($is_today_res): ?>
                                                <form method="POST" action="<?= base_url('resepsionis/konfirmasi_reservasi.php') ?>" class="d-inline">
                                                    <?= csrf_field() ?>
                                                    <input type="hidden" name="action" value="checkin">
                                                    <input type="hidden" name="id_reservasi" value="<?= (int)$r['id_reservasi'] ?>">
                                                    <input type="hidden" name="return_query" value="<?= e($current_query_str) ?>">
                                                    <button type="submit" class="btn btn-primary btn-sm" title="Check-In &amp; Terbitkan Antrean">
                                                        <i class="bx bx-log-in-circle"></i> Check-In
                                                    </button>
                                                </form>
                                            <?php endif; ?>
                                            <button type="button" class="btn btn-secondary btn-sm" onclick="bukaModalReschedule(<?= (int)$r['id_reservasi'] ?>)" title="Ubah Jadwal (Reschedule)">
                                                <i class="bx bx-calendar-edit"></i> Ubah
                                            </button>
                                            <button type="button" class="btn btn-outline-danger btn-sm" onclick="tandaiNoShow(<?= (int)$r['id_reservasi'] ?>, '<?= e($r['kode_booking']) ?>')" title="Tandai Tidak Hadir (No-Show)">
                                                No-Show
                                            </button>
                                        <?php endif; ?>

                                        <?php if ($wa_url !== ''): ?>
                                            <a href="<?= e($wa_url) ?>" target="_blank" class="btn btn-sm no-spa" title="Kirim Pengingat WhatsApp"
                                               style="background:#ECFDF5; color:#059669; border:1px solid #A7F3D0;">
                                                <i class="bx bxl-whatsapp" style="font-size:16px;"></i>
                                            </a>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Modal Reschedule (Ubah Tanggal / Jam / Dokter) -->
<div id="modal-reschedule" class="modal-backdrop" onclick="if(event.target===this) tutupModalReschedule()" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.6); z-index:9999; align-items:center; justify-content:center; backdrop-filter:blur(3px);">
    <div class="card p-4" style="max-width:480px; width:92%; background:var(--surface); border-radius:12px;">
        <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom">
            <h4 style="margin:0; font-family:var(--font-heading);">Ubah Jadwal (Reschedule)</h4>
            <button type="button" class="btn btn-ghost btn-sm" onclick="tutupModalReschedule()" style="font-size:20px;">&times;</button>
        </div>

        <div class="p-3 mb-3 rounded d-flex justify-content-between align-items-center" style="background:var(--surface-subtle); border:1px solid var(--border-color);">
            <div>
                <strong id="rsc-nama" style="font-size:15px;">-</strong>
                <div class="text-muted" style="font-size:12px;" id="rsc-old">-</div>
            </div>
            <span class="badge badge-primary" id="rsc-kode">--</span>
        </div>

        <form method="POST" action="<?= base_url('resepsionis/konfirmasi_reservasi.php') ?>" id="form-reschedule">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="reschedule">
            <input type="hidden" name="id_reservasi" id="rsc-id" value="">
            <input type="hidden" name="return_query" value="<?= e($current_query_str) ?>">

            <div class="mb-3">
                <label class="form-label required font-bold" style="font-size:12.5px;">Dokter</label>
                <select name="new_id_dokter" id="rsc-dokter" class="form-select" required onchange="cekKuotaReschedule()">
                    <?php foreach ($dokters_list as $dl): ?>
                        <option value="<?= (int)$dl['id_dokter'] ?>">
                            <?= e(format_nama_dokter($dl['nama_lengkap'])) ?> (<?= e(format_spesialisasi_dokter($dl['spesialisasi'])) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="grid grid-cols-2 gap-3 mb-2">
                <div>
                    <label class="form-label required font-bold" style="font-size:12.5px;">Tanggal Baru</label>
                    <input type="date" name="new_tanggal" id="rsc-tanggal" class="form-control" min="<?= e($today) ?>" required onchange="cekKuotaReschedule()">
                </div>
                <div>
                    <label class="form-label required font-bold" style="font-size:12.5px;">Jam Baru</label>
                    <input type="time" name="new_jam" id="rsc-jam" class="form-control" required>
                </div>
            </div>

            <div id="rsc-kuota-info" style="font-size:12px; margin-bottom:12px; min-height:18px;"></div>

            <div class="mb-3">
                <label class="form-label font-bold" style="font-size:12.5px;">Alasan (Opsional)</label>
                <input type="text" name="alasan_reschedule" id="rsc-alasan" class="form-control" placeholder="Contoh: Permintaan pasien via WA">
            </div>

            <div class="d-flex justify-content-end gap-2 pt-2 border-top">
                <button type="button" class="btn btn-secondary btn-sm" onclick="tutupModalReschedule()">Batal</button>
                <button type="submit" class="btn btn-primary btn-sm" id="rsc-submit-btn">Simpan Jadwal</button>
            </div>
        </form>
    </div>
</div>

<!-- Form Hidden untuk Tolak & No-Show -->
<form method="POST" action="<?= base_url('resepsionis/konfirmasi_reservasi.php') ?>" id="form-res-action" style="display:none;">
    <?= csrf_field() ?>
    <input type="hidden" name="action" id="ra-action" value="">
    <input type="hidden" name="id_reservasi" id="ra-id" value="">
    <input type="hidden" name="alasan_tolak" id="ra-alasan" value="">
    <input type="hidden" name="return_query" value="<?= e($current_query_str) ?>">
</form>

<script>
var RES_ITEMS = <?= json_encode($res_modal_map, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
var activeRscItem = null;

function onResPeriodeChange(sel) {
    const tgl = document.getElementById('res-filter-tanggal');
    if (tgl && sel.value === 'tanggal' && !tgl.value) {
        tgl.value = '<?= e($today) ?>';
    }
}

function onResTanggalPick() {
    const p = document.getElementById('res-filter-periode');
    if (p) p.value = 'tanggal';
}

function tolakReservasi(id, kode) {
    Swal.fire({
        title: `Tolak Reservasi ${kode}?`,
        input: 'text',
        inputPlaceholder: 'Alasan penolakan (mis. jadwal dokter penuh)',
        inputValidator: (v) => !v ? 'Isi alasan penolakan.' : undefined,
        showCancelButton: true,
        confirmButtonText: 'Tolak',
        cancelButtonText: 'Batal',
        confirmButtonColor: '#EF4444'
    }).then((res) => {
        if (res.isConfirmed) {
            document.getElementById('ra-action').value = 'tolak';
            document.getElementById('ra-id').value = id;
            document.getElementById('ra-alasan').value = res.value;
            document.getElementById('form-res-action').submit();
        }
    });
}

function tandaiNoShow(id, kode) {
    Swal.fire({
        title: `Tandai Tidak Hadir (${kode})?`,
        text: 'Reservasi akan dibatalkan (No-Show) dan kuota dokter kembali terbuka.',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Ya, No-Show',
        cancelButtonText: 'Batal',
        confirmButtonColor: '#EF4444'
    }).then((res) => {
        if (res.isConfirmed) {
            document.getElementById('ra-action').value = 'noshow';
            document.getElementById('ra-id').value = id;
            document.getElementById('ra-alasan').value = '';
            document.getElementById('form-res-action').submit();
        }
    });
}

function bukaModalReschedule(idRes) {
    const item = RES_ITEMS[String(idRes)] || RES_ITEMS[Number(idRes)];
    if (!item) return;

    activeRscItem = item;
    document.getElementById('rsc-id').value = item.id_reservasi;
    document.getElementById('rsc-kode').innerText = item.kode_booking;
    document.getElementById('rsc-nama').innerText = item.nama_pasien;
    document.getElementById('rsc-old').innerText = `Jadwal lama: ${item.tanggal_indo} • ${item.jam} WIB`;
    document.getElementById('rsc-dokter').value = String(item.id_dokter);
    document.getElementById('rsc-tanggal').value = item.tanggal >= '<?= e($today) ?>' ? item.tanggal : '<?= e($today) ?>';
    document.getElementById('rsc-jam').value = item.jam || '09:00';
    document.getElementById('rsc-alasan').value = '';

    const modal = document.getElementById('modal-reschedule');
    modal.style.display = 'flex';
    modal.classList.add('is-open');
    document.body.style.overflow = 'hidden';
    cekKuotaReschedule();
}

function tutupModalReschedule() {
    const modal = document.getElementById('modal-reschedule');
    if (!modal) return;
    modal.classList.remove('is-open');
    modal.style.display = 'none';
    document.body.style.overflow = '';
}

async function cekKuotaReschedule() {
    const dok = document.getElementById('rsc-dokter').value;
    const tgl = document.getElementById('rsc-tanggal').value;
    const info = document.getElementById('rsc-kuota-info');
    const btn = document.getElementById('rsc-submit-btn');
    if (!dok || !tgl || !info) return;

    if (activeRscItem && Number(dok) === Number(activeRscItem.id_dokter) && tgl === activeRscItem.tanggal) {
        info.className = 'text-muted';
        info.innerHTML = '<i class="bx bx-info-circle"></i> Tanggal &amp; dokter sama (hanya ubah jam).';
        if (btn) btn.disabled = false;
        return;
    }

    info.className = 'text-muted';
    info.innerHTML = 'Memeriksa kuota dokter...';

    try {
        const resp = await fetch(`<?= base_url('api/cek_kuota.php') ?>?dokter=${encodeURIComponent(dok)}&tanggal=${encodeURIComponent(tgl)}`);
        const data = await resp.json();
        if (data.status) {
            info.className = 'text-success';
            info.innerHTML = `<i class="bx bx-check-circle"></i> Tersedia (${data.hari}, ${data.jam_mulai}–${data.jam_selesai} WIB • sisa ${data.sisa}/${data.kuota_total})`;
            if (btn) btn.disabled = false;
        } else {
            info.className = 'text-danger';
            info.innerHTML = `<i class="bx bx-error-circle"></i> ${data.message || 'Jadwal tidak tersedia.'}`;
            if (btn) btn.disabled = true;
        }
    } catch (_) {
        info.textContent = '';
        if (btn) btn.disabled = false;
    }
}

if (window._dentaraResEsc) {
    document.removeEventListener('keydown', window._dentaraResEsc);
}
window._dentaraResEsc = function(e) {
    if (e.key === 'Escape') tutupModalReschedule();
};
document.addEventListener('keydown', window._dentaraResEsc);

if (window.DENTARA && typeof DENTARA.onLeave === 'function') {
    DENTARA.onLeave(function() {
        if (window._dentaraResEsc) {
            document.removeEventListener('keydown', window._dentaraResEsc);
            window._dentaraResEsc = null;
        }
        document.body.style.overflow = '';
    });
}
</script>
<?php
    $tv_res_ping = $_SESSION['tv_res_ping'] ?? null;
    if ($tv_res_ping) {
        unset($_SESSION['tv_res_ping']);
    }
?>
<?php if ($tv_res_ping): ?>
<script>
(function() {
    const payload = <?= json_encode($tv_res_ping) ?>;
    try {
        if ('BroadcastChannel' in window) {
            const ch = new BroadcastChannel('dentara_tv_call');
            ch.postMessage(payload);
            ch.close();
        }
    } catch (_) {}
    try {
        localStorage.setItem('dentara_tv_call_ping', JSON.stringify(payload));
    } catch (_) {}
})();
</script>
<?php endif; ?>
<?php
}, 'konfirmasi');
