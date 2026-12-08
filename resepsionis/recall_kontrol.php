<?php
/**
 * DENTARA - Portal Resepsionis: Jadwal Kontrol & Recall Pasien (Treatment Plan)
 * File: resepsionis/recall_kontrol.php
 */

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout_staff.php';

require_role(['resepsionis', 'admin']);

// ====================================================================
// HANDLE POST: Buat Booking Kontrol / Kirim Pengingat / Tandai Selesai
// ====================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $return_query = '';
    if (!empty($_POST['return_query'])) {
        parse_str((string)$_POST['return_query'], $parsed_q);
        $clean_q = [];
        foreach (['tab', 'dokter', 'q'] as $k) {
            if (isset($parsed_q[$k]) && is_string($parsed_q[$k]) && $parsed_q[$k] !== '') {
                $clean_q[$k] = $parsed_q[$k];
            }
        }
        if (!empty($clean_q)) {
            $return_query = '?' . http_build_query($clean_q);
        }
    }
    $redirect_back = base_url('resepsionis/recall_kontrol.php' . $return_query);

    if (!verify_csrf()) {
        set_flash('error', 'Token Kadaluarsa', 'Silakan coba lagi.');
        header('Location: ' . $redirect_back);
        exit;
    }

    $action  = trim((string)($_POST['action'] ?? ''));
    $id_plan = (int)($_POST['id_plan'] ?? 0);

    if ($id_plan <= 0) {
        set_flash('error', 'Tidak Valid', 'Data rencana kontrol tidak ditemukan.');
        header('Location: ' . $redirect_back);
        exit;
    }

    try {
        $stmt_tp = $pdo->prepare("
            SELECT tp.*, p.nama_pasien, u.nama_lengkap AS nama_dokter
            FROM treatment_plan tp
            JOIN pasien p ON tp.id_pasien = p.id_pasien
            JOIN dokter d ON tp.id_dokter = d.id_dokter
            JOIN pengguna u ON d.id_pengguna = u.id_pengguna
            WHERE tp.id_plan = ?
        ");
        $stmt_tp->execute([$id_plan]);
        $tp = $stmt_tp->fetch();

        if (!$tp) {
            throw new Exception('Data rencana kontrol tidak ditemukan.');
        }

        if ($action === 'buat_booking') {
            $id_dokter = (int)($_POST['id_dokter'] ?? $tp['id_dokter']);
            $tanggal   = trim((string)($_POST['tanggal'] ?? ''));
            $jam       = trim((string)($_POST['jam'] ?? '09:00'));

            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal) || !preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $jam)) {
                throw new Exception('Tanggal dan jam kunjungan wajib diisi dengan benar.');
            }
            if (strlen($jam) === 5) {
                $jam .= ':00';
            }

            $pdo->beginTransaction();
            $booking = buat_reservasi_pasien($pdo, [
                'id_dokter'          => $id_dokter,
                'id_pasien'          => (int)$tp['id_pasien'],
                'id_layanan'         => null,
                'tanggal'            => $tanggal,
                'jam'                => $jam,
                'keluhan'            => 'Kontrol lanjutan: ' . $tp['rencana'],
                'sumber'             => 'online',
                'id_plan'            => $id_plan,
                'skip_default_notif' => true,
            ]);

            $stmt_dn = $pdo->prepare("SELECT u.nama_lengkap FROM dokter d JOIN pengguna u ON d.id_pengguna = u.id_pengguna WHERE d.id_dokter = ?");
            $stmt_dn->execute([$id_dokter]);
            $nama_dok = format_nama_dokter((string)$stmt_dn->fetchColumn());

            kirim_notifikasi_pasien(
                $pdo,
                (int)$tp['id_pasien'],
                'Jadwal Kontrol Berhasil Dibooking!',
                "Resepsionis telah menjadwalkan kontrol Anda pada " . tanggal_indo($tanggal, true) . " pukul " . substr($jam, 0, 5) . " WIB bersama {$nama_dok} (Kode Booking: {$booking['kode_booking']}). Rencana: {$tp['rencana']}."
            );
            $pdo->commit();

            catat_log($pdo, 'RECALL_BOOKING', "Membuat booking kontrol {$booking['kode_booking']} untuk {$tp['nama_pasien']} (Plan #{$id_plan})");
            set_flash('success', 'Booking Kontrol Dibuat!', "{$tp['nama_pasien']} terjadwal pada " . tanggal_indo($tanggal) . " pukul " . substr($jam, 0, 5) . " WIB (Kode: {$booking['kode_booking']}).");

        } elseif ($action === 'kirim_pengingat') {
            $tgl_info = !empty($tp['tanggal_kontrol_berikut'])
                ? tanggal_indo($tp['tanggal_kontrol_berikut'], true)
                : 'sesuai kenyamanan Anda';
            $nama_dok = format_nama_dokter($tp['nama_dokter']);

            kirim_notifikasi_pasien(
                $pdo,
                (int)$tp['id_pasien'],
                'Pengingat Jadwal Kontrol Gigi',
                "Halo {$tp['nama_pasien']}, mengingatkan rencana kontrol lanjutan Anda bersama {$nama_dok} ({$tp['rencana']}) pada tanggal anjuran {$tgl_info}. Silakan lakukan booking di Portal Pasien atau hubungi resepsionis."
            );
            catat_log($pdo, 'RECALL_NOTIF', "Mengirim pengingat kontrol Plan #{$id_plan} ke {$tp['nama_pasien']}");
            set_flash('success', 'Pengingat Terkirim', "Notifikasi pengingat kontrol telah dikirim ke Portal Pasien {$tp['nama_pasien']}.");

        } elseif ($action === 'tandai_selesai') {
            $stmt_u = $pdo->prepare("UPDATE treatment_plan SET status = 'selesai' WHERE id_plan = ?");
            $stmt_u->execute([$id_plan]);
            catat_log($pdo, 'RECALL_SELESAI', "Menandai selesai rencana kontrol #{$id_plan} ({$tp['nama_pasien']})");
            set_flash('info', 'Kontrol Diselesaikan', "Rencana kontrol {$tp['nama_pasien']} ditandai selesai.");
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

render_staff_layout('Jadwal Kontrol & Recall Pasien', function() {
    global $pdo;

    $today     = date('Y-m-d');
    $next_7d   = date('Y-m-d', strtotime('+7 days'));

    $allowed_tabs = ['aktif', 'terlewat', 'minggu_ini', 'dibooking', 'selesai'];
    $filter_tab = trim((string)($_GET['tab'] ?? 'aktif'));
    if (!in_array($filter_tab, $allowed_tabs, true)) {
        $filter_tab = 'aktif';
    }

    $filter_dokter = max(0, (int)($_GET['dokter'] ?? 0));
    $filter_q      = trim((string)($_GET['q'] ?? ''));
    $has_filter    = ($filter_tab !== 'aktif' || $filter_dokter > 0 || $filter_q !== '');

    $base_params = [
        'tab'    => $filter_tab,
        'dokter' => $filter_dokter > 0 ? (string)$filter_dokter : '',
        'q'      => $filter_q,
    ];
    $build_url = static function(array $overrides = []) use ($base_params): string {
        $merged = array_merge($base_params, $overrides);
        $clean = [];
        foreach ($merged as $k => $v) {
            if ($v === '' || $v === null) continue;
            if ($k === 'tab' && $v === 'aktif') continue;
            $clean[$k] = $v;
        }
        $qs = http_build_query($clean);
        return base_url('resepsionis/recall_kontrol.php' . ($qs !== '' ? '?' . $qs : ''));
    };
    $current_query_str = http_build_query(array_filter($base_params, static fn($v) => $v !== ''));

    // Daftar dokter aktif
    $dokters_list = $pdo->query("
        SELECT d.id_dokter, d.spesialisasi, u.nama_lengkap
        FROM dokter d
        JOIN pengguna u ON d.id_pengguna = u.id_pengguna
        WHERE u.status = 'aktif'
        ORDER BY d.id_dokter ASC
    ")->fetchAll();

    // Filter non-tab (dokter + keyword)
    $where_base = [];
    $params_base = [];
    if ($filter_dokter > 0) {
        $where_base[] = "tp.id_dokter = ?";
        $params_base[] = $filter_dokter;
    }
    if ($filter_q !== '') {
        $like = '%' . $filter_q . '%';
        $where_base[] = "(p.nama_pasien LIKE ? OR p.no_rm LIKE ? OR tp.rencana LIKE ? OR u.nama_lengkap LIKE ?)";
        array_push($params_base, $like, $like, $like, $like);
    }
    $where_base_sql = !empty($where_base) ? ('WHERE ' . implode(' AND ', $where_base)) : '';

    // Hitung counter tab
    $stmt_cnt = $pdo->prepare("
        SELECT
            SUM(CASE WHEN tp.status IN ('direncanakan', 'dijalani') THEN 1 ELSE 0 END) AS c_aktif,
            SUM(CASE WHEN tp.status = 'direncanakan' AND (res.id_reservasi IS NULL) AND tp.tanggal_kontrol_berikut IS NOT NULL AND tp.tanggal_kontrol_berikut < ? THEN 1 ELSE 0 END) AS c_terlewat,
            SUM(CASE WHEN tp.status = 'direncanakan' AND (res.id_reservasi IS NULL) AND tp.tanggal_kontrol_berikut BETWEEN ? AND ? THEN 1 ELSE 0 END) AS c_minggu_ini,
            SUM(CASE WHEN tp.status = 'dijalani' OR (tp.status = 'direncanakan' AND res.id_reservasi IS NOT NULL) THEN 1 ELSE 0 END) AS c_dibooking,
            SUM(CASE WHEN tp.status = 'selesai' THEN 1 ELSE 0 END) AS c_selesai
        FROM treatment_plan tp
        JOIN pasien p ON tp.id_pasien = p.id_pasien
        JOIN dokter d ON tp.id_dokter = d.id_dokter
        JOIN pengguna u ON d.id_pengguna = u.id_pengguna
        LEFT JOIN reservasi res ON tp.id_reservasi = res.id_reservasi AND res.status != 'dibatalkan'
        {$where_base_sql}
    ");
    $stmt_cnt->execute(array_merge([$today, $today, $next_7d], $params_base));
    $cnt = $stmt_cnt->fetch() ?: [];

    // Filter tab utama
    $where_main  = $where_base;
    $params_main = $params_base;
    if ($filter_tab === 'aktif') {
        $where_main[] = "tp.status IN ('direncanakan', 'dijalani')";
    } elseif ($filter_tab === 'terlewat') {
        $where_main[] = "tp.status = 'direncanakan' AND res.id_reservasi IS NULL AND tp.tanggal_kontrol_berikut IS NOT NULL AND tp.tanggal_kontrol_berikut < ?";
        $params_main[] = $today;
    } elseif ($filter_tab === 'minggu_ini') {
        $where_main[] = "tp.status = 'direncanakan' AND res.id_reservasi IS NULL AND tp.tanggal_kontrol_berikut BETWEEN ? AND ?";
        array_push($params_main, $today, $next_7d);
    } elseif ($filter_tab === 'dibooking') {
        $where_main[] = "(tp.status = 'dijalani' OR (tp.status = 'direncanakan' AND res.id_reservasi IS NOT NULL))";
    } elseif ($filter_tab === 'selesai') {
        $where_main[] = "tp.status = 'selesai'";
    }
    $where_main_sql = !empty($where_main) ? ('WHERE ' . implode(' AND ', $where_main)) : '';

    $stmt_list = $pdo->prepare("
        SELECT tp.*,
               p.nama_pasien, p.no_rm, p.no_hp,
               u.nama_lengkap AS nama_dokter, d.spesialisasi,
               res.kode_booking, res.tanggal AS tanggal_booking, res.jam AS jam_booking, res.status AS status_booking
        FROM treatment_plan tp
        JOIN pasien p ON tp.id_pasien = p.id_pasien
        JOIN dokter d ON tp.id_dokter = d.id_dokter
        JOIN pengguna u ON d.id_pengguna = u.id_pengguna
        LEFT JOIN reservasi res ON tp.id_reservasi = res.id_reservasi AND res.status != 'dibatalkan'
        {$where_main_sql}
        ORDER BY
            (tp.status = 'direncanakan' AND res.id_reservasi IS NULL) DESC,
            (tp.tanggal_kontrol_berikut IS NULL) ASC,
            tp.tanggal_kontrol_berikut ASC,
            tp.id_plan DESC
        LIMIT 100
    ");
    $stmt_list->execute($params_main);
    $plans = $stmt_list->fetchAll();

    // Data JSON untuk modal Booking Kontrol
    $plan_modal_map = [];
    foreach ($plans as $pl) {
        $tgl_def = (!empty($pl['tanggal_kontrol_berikut']) && $pl['tanggal_kontrol_berikut'] >= $today)
            ? $pl['tanggal_kontrol_berikut']
            : $today;
        $plan_modal_map[(int)$pl['id_plan']] = [
            'id_plan'      => (int)$pl['id_plan'],
            'nama_pasien'  => $pl['nama_pasien'],
            'no_rm'        => $pl['no_rm'] ?: '-',
            'id_dokter'    => (int)$pl['id_dokter'],
            'nama_dokter'  => format_nama_dokter($pl['nama_dokter']),
            'rencana'      => $pl['rencana'],
            'tanggal_def'  => $tgl_def,
        ];
    }
?>
<style>
    .recall-tabs {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        margin-bottom: 14px;
    }
    .recall-tab {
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
    .recall-tab:hover {
        border-color: var(--primary);
        color: var(--primary);
    }
    .recall-tab.is-active {
        background: var(--primary);
        border-color: var(--primary);
        color: #FFFFFF;
    }
    .recall-tab.is-active-danger {
        background: #DC2626;
        border-color: #DC2626;
        color: #FFFFFF;
    }
    .recall-filter-row {
        display: grid;
        grid-template-columns: minmax(200px, 1.6fr) minmax(180px, 1fr) auto;
        gap: 10px;
        align-items: center;
    }
    @media (max-width: 720px) {
        .recall-filter-row {
            grid-template-columns: 1fr;
        }
    }
</style>

<div class="fade-in">
    <!-- Header Ringkas -->
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-3 mb-4">
        <h1 style="font-size:var(--text-2xl); margin:0; font-family:var(--font-heading);">Jadwal Kontrol &amp; Recall Pasien</h1>
        <a href="<?= base_url('resepsionis/konfirmasi_reservasi.php') ?>" class="btn btn-secondary btn-sm">
            <i class="bx bxs-calendar-check"></i> Jadwal Reservasi
        </a>
    </div>

    <!-- Tab Ringkas -->
    <div class="recall-tabs">
        <a href="<?= $build_url(['tab' => 'aktif']) ?>" class="recall-tab <?= $filter_tab === 'aktif' ? 'is-active' : '' ?>">
            Semua Aktif (<?= (int)($cnt['c_aktif'] ?? 0) ?>)
        </a>
        <a href="<?= $build_url(['tab' => 'terlewat']) ?>" class="recall-tab <?= $filter_tab === 'terlewat' ? 'is-active-danger' : '' ?>">
            <i class="bx bx-error-circle"></i> Terlewat (<?= (int)($cnt['c_terlewat'] ?? 0) ?>)
        </a>
        <a href="<?= $build_url(['tab' => 'minggu_ini']) ?>" class="recall-tab <?= $filter_tab === 'minggu_ini' ? 'is-active' : '' ?>">
            Minggu Ini (<?= (int)($cnt['c_minggu_ini'] ?? 0) ?>)
        </a>
        <a href="<?= $build_url(['tab' => 'dibooking']) ?>" class="recall-tab <?= $filter_tab === 'dibooking' ? 'is-active' : '' ?>">
            Sudah Dibooking (<?= (int)($cnt['c_dibooking'] ?? 0) ?>)
        </a>
        <a href="<?= $build_url(['tab' => 'selesai']) ?>" class="recall-tab <?= $filter_tab === 'selesai' ? 'is-active' : '' ?>">
            Selesai (<?= (int)($cnt['c_selesai'] ?? 0) ?>)
        </a>
    </div>

    <!-- Filter 1 Baris -->
    <div class="card p-3 mb-4" style="background:var(--surface);">
        <form method="GET" action="<?= base_url('resepsionis/recall_kontrol.php') ?>" class="recall-filter-row">
            <?php if ($filter_tab !== 'aktif'): ?>
                <input type="hidden" name="tab" value="<?= e($filter_tab) ?>">
            <?php endif; ?>

            <input type="text" name="q" value="<?= e($filter_q) ?>" class="form-control form-control-sm" placeholder="Cari nama pasien, No. RM, atau rencana kontrol...">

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
                    <a href="<?= base_url('resepsionis/recall_kontrol.php') ?>" class="btn btn-secondary btn-sm" style="height:36px; display:inline-flex; align-items:center;">
                        Reset
                    </a>
                <?php endif; ?>
            </div>
        </form>
    </div>

    <!-- Tabel Kontrol & Recall -->
    <div class="card p-0" style="background:var(--surface); overflow:hidden;">
        <div class="table-responsive">
            <table class="table mb-0" style="font-size:13.5px;">
                <thead>
                    <tr>
                        <th style="width:140px;">Tanggal Anjuran</th>
                        <th>Pasien</th>
                        <th>Dokter &amp; Rencana Kontrol</th>
                        <th style="width:155px;">Status</th>
                        <th class="text-end" style="width:230px;">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($plans)): ?>
                        <tr>
                            <td colspan="5" class="text-center py-5 text-muted">
                                Tidak ada jadwal kontrol pada filter ini.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($plans as $pl):
                            $tgl_k = $pl['tanggal_kontrol_berikut'];
                            $has_booking = !empty($pl['kode_booking']);
                            $is_selesai  = ($pl['status'] === 'selesai');
                            $is_overdue  = (!$has_booking && !$is_selesai && !empty($tgl_k) && $tgl_k < $today);
                            $is_this_wk  = (!$has_booking && !$is_selesai && !empty($tgl_k) && $tgl_k >= $today && $tgl_k <= $next_7d);

                            $time_badge = '';
                            if (!empty($tgl_k) && !$is_selesai && !$has_booking) {
                                $diff = (int)((strtotime($tgl_k) - strtotime($today)) / 86400);
                                if ($diff < 0) {
                                    $time_badge = '<span class="badge badge-danger" style="font-size:10px;">Terlewat ' . abs($diff) . ' hari</span>';
                                } elseif ($diff === 0) {
                                    $time_badge = '<span class="badge badge-warning" style="font-size:10px;">Hari Ini</span>';
                                } elseif ($diff <= 7) {
                                    $time_badge = '<span class="badge badge-mint" style="font-size:10px;">' . $diff . ' hari lagi</span>';
                                } else {
                                    $time_badge = '<span class="badge badge-secondary" style="font-size:10px;">' . $diff . ' hari lagi</span>';
                                }
                            }

                            $nama_dok = format_nama_dokter($pl['nama_dokter']);
                            $phone_clean = preg_replace('/[^0-9]/', '', (string)($pl['no_hp'] ?? ''));
                            if (substr($phone_clean, 0, 1) === '0') {
                                $phone_clean = '62' . substr($phone_clean, 1);
                            }
                            $tgl_wa = !empty($tgl_k) ? tanggal_indo($tgl_k, true) : 'sesuai jadwal Anda';
                            $wa_msg = $has_booking
                                ? "Halo {$pl['nama_pasien']}, pengingat jadwal kontrol Anda di DENTARA Dental Care pada " . tanggal_indo($pl['tanggal_booking']) . " pukul " . substr($pl['jam_booking'], 0, 5) . " WIB bersama {$nama_dok} (Kode: {$pl['kode_booking']})."
                                : "Halo {$pl['nama_pasien']}, kami dari DENTARA Dental Care mengingatkan jadwal kontrol lanjutan Anda bersama {$nama_dok} ({$pl['rencana']}) pada tanggal anjuran {$tgl_wa}. Apakah ingin kami bantu jadwalkan?";
                            $wa_url = $phone_clean !== '' ? ('https://wa.me/' . $phone_clean . '?text=' . rawurlencode($wa_msg)) : '';
                        ?>
                            <tr id="recall-row-<?= (int)$pl['id_plan'] ?>" style="<?= $is_overdue ? 'background:rgba(239,68,68,0.035);' : ($is_this_wk ? 'background:rgba(43,181,160,0.04);' : '') ?>">
                                <td style="white-space:nowrap;">
                                    <strong><?= !empty($tgl_k) ? e(date('d/m/Y', strtotime($tgl_k))) : 'Fleksibel' ?></strong>
                                    <?php if ($time_badge !== ''): ?>
                                        <div class="mt-1"><?= $time_badge ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <strong><?= e($pl['nama_pasien']) ?></strong>
                                    <div style="font-size:11.5px; color:var(--text-muted);">
                                        <?= e($pl['no_rm'] ?: '-') ?><?= !empty($pl['no_hp']) ? ' &bull; ' . e($pl['no_hp']) : '' ?>
                                    </div>
                                </td>
                                <td>
                                    <div style="font-weight:600;"><?= e($nama_dok) ?></div>
                                    <div style="font-size:12.5px; color:var(--text-muted);"><?= e($pl['rencana']) ?></div>
                                </td>
                                <td>
                                    <?php if ($is_selesai): ?>
                                        <span class="badge badge-success">Selesai</span>
                                    <?php elseif ($has_booking): ?>
                                        <a href="<?= base_url('resepsionis/konfirmasi_reservasi.php?periode=semua&q=' . urlencode($pl['kode_booking'])) ?>" class="badge badge-mint" style="text-decoration:none;">
                                            Booked #<?= e($pl['kode_booking']) ?>
                                        </a>
                                        <div style="font-size:11px; color:var(--text-muted); margin-top:2px;">
                                            <?= e(date('d/m/Y', strtotime($pl['tanggal_booking']))) ?> &bull; <?= e(substr($pl['jam_booking'], 0, 5)) ?>
                                        </div>
                                    <?php else: ?>
                                        <span class="badge badge-warning">Belum Booking</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end" style="white-space:nowrap;">
                                    <div class="d-inline-flex align-items-center justify-content-end gap-1">
                                        <?php if (!$is_selesai && !$has_booking): ?>
                                            <button type="button" class="btn btn-primary btn-sm" onclick="bukaModalBookingKontrol(<?= (int)$pl['id_plan'] ?>)" title="Buatkan Booking Jadwal Kontrol">
                                                <i class="bx bx-calendar-plus"></i> Booking
                                            </button>
                                            <form method="POST" action="<?= base_url('resepsionis/recall_kontrol.php') ?>" class="d-inline">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="kirim_pengingat">
                                                <input type="hidden" name="id_plan" value="<?= (int)$pl['id_plan'] ?>">
                                                <input type="hidden" name="return_query" value="<?= e($current_query_str) ?>">
                                                <button type="submit" class="btn btn-secondary btn-sm" title="Kirim Pengingat ke Portal Pasien">
                                                    <i class="bx bx-bell"></i>
                                                </button>
                                            </form>
                                            <form method="POST" action="<?= base_url('resepsionis/recall_kontrol.php') ?>" class="d-inline" onsubmit="return confirm('Tandai rencana kontrol ini selesai?')">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="tandai_selesai">
                                                <input type="hidden" name="id_plan" value="<?= (int)$pl['id_plan'] ?>">
                                                <input type="hidden" name="return_query" value="<?= e($current_query_str) ?>">
                                                <button type="submit" class="btn btn-ghost btn-sm text-success" title="Tandai Selesai">
                                                    <i class="bx bx-check-circle" style="font-size:17px;"></i>
                                                </button>
                                            </form>
                                        <?php endif; ?>

                                        <?php if ($wa_url !== ''): ?>
                                            <a href="<?= e($wa_url) ?>" target="_blank" class="btn btn-sm no-spa" title="Hubungi via WhatsApp"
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

<!-- Modal Booking Jadwal Kontrol -->
<div id="modal-booking-kontrol" class="modal-backdrop" onclick="if(event.target===this) tutupModalBookingKontrol()" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.6); z-index:9999; align-items:center; justify-content:center; backdrop-filter:blur(3px);">
    <div class="card p-4" style="max-width:460px; width:92%; background:var(--surface); border-radius:12px;">
        <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom">
            <h4 style="margin:0; font-family:var(--font-heading);">Buatkan Booking Kontrol</h4>
            <button type="button" class="btn btn-ghost btn-sm" onclick="tutupModalBookingKontrol()" style="font-size:20px;">&times;</button>
        </div>

        <div class="p-3 mb-3 rounded" style="background:var(--surface-subtle); border:1px solid var(--border-color); font-size:13px;">
            <strong id="bk-nama" style="font-size:15px;">-</strong>
            <span class="text-muted" id="bk-rm" style="font-size:12px; margin-left:6px;"></span>
            <div class="text-muted mt-1" id="bk-rencana" style="font-size:12px;">-</div>
        </div>

        <form method="POST" action="<?= base_url('resepsionis/recall_kontrol.php') ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="buat_booking">
            <input type="hidden" name="id_plan" id="bk-id-plan" value="">
            <input type="hidden" name="return_query" value="<?= e($current_query_str) ?>">

            <div class="mb-3">
                <label class="form-label required font-bold" style="font-size:12.5px;">Dokter</label>
                <select name="id_dokter" id="bk-dokter" class="form-select" required onchange="cekKuotaKontrol()">
                    <?php foreach ($dokters_list as $dl): ?>
                        <option value="<?= (int)$dl['id_dokter'] ?>">
                            <?= e(format_nama_dokter($dl['nama_lengkap'])) ?> (<?= e(format_spesialisasi_dokter($dl['spesialisasi'])) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="grid grid-cols-2 gap-3 mb-2">
                <div>
                    <label class="form-label required font-bold" style="font-size:12.5px;">Tanggal Kontrol</label>
                    <input type="date" name="tanggal" id="bk-tanggal" class="form-control" min="<?= e($today) ?>" required onchange="cekKuotaKontrol()">
                </div>
                <div>
                    <label class="form-label required font-bold" style="font-size:12.5px;">Jam</label>
                    <input type="time" name="jam" id="bk-jam" class="form-control" value="09:00" required>
                </div>
            </div>

            <div id="bk-kuota-info" style="font-size:12px; margin-bottom:14px; min-height:18px;"></div>

            <div class="d-flex justify-content-end gap-2 pt-2 border-top">
                <button type="button" class="btn btn-secondary btn-sm" onclick="tutupModalBookingKontrol()">Batal</button>
                <button type="submit" class="btn btn-primary btn-sm" id="bk-submit-btn">Simpan Booking</button>
            </div>
        </form>
    </div>
</div>

<script>
var RECALL_PLANS = <?= json_encode($plan_modal_map, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

function bukaModalBookingKontrol(idPlan) {
    const item = RECALL_PLANS[String(idPlan)] || RECALL_PLANS[Number(idPlan)];
    if (!item) return;

    document.getElementById('bk-id-plan').value = item.id_plan;
    document.getElementById('bk-nama').innerText = item.nama_pasien;
    document.getElementById('bk-rm').innerText = item.no_rm;
    document.getElementById('bk-rencana').innerText = item.rencana;
    document.getElementById('bk-dokter').value = String(item.id_dokter);
    document.getElementById('bk-tanggal').value = item.tanggal_def;
    document.getElementById('bk-jam').value = '09:00';

    const modal = document.getElementById('modal-booking-kontrol');
    modal.style.display = 'flex';
    modal.classList.add('is-open');
    document.body.style.overflow = 'hidden';
    cekKuotaKontrol();
}

function tutupModalBookingKontrol() {
    const modal = document.getElementById('modal-booking-kontrol');
    if (!modal) return;
    modal.classList.remove('is-open');
    modal.style.display = 'none';
    document.body.style.overflow = '';
}

async function cekKuotaKontrol() {
    const dok = document.getElementById('bk-dokter').value;
    const tgl = document.getElementById('bk-tanggal').value;
    const info = document.getElementById('bk-kuota-info');
    const btn = document.getElementById('bk-submit-btn');
    if (!dok || !tgl || !info) return;

    info.className = 'text-muted';
    info.innerHTML = 'Memeriksa jadwal dokter...';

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

if (window._dentaraRecallEsc) {
    document.removeEventListener('keydown', window._dentaraRecallEsc);
}
window._dentaraRecallEsc = function(e) {
    if (e.key === 'Escape') tutupModalBookingKontrol();
};
document.addEventListener('keydown', window._dentaraRecallEsc);

if (window.DENTARA && typeof DENTARA.onLeave === 'function') {
    DENTARA.onLeave(function() {
        if (window._dentaraRecallEsc) {
            document.removeEventListener('keydown', window._dentaraRecallEsc);
            window._dentaraRecallEsc = null;
        }
        document.body.style.overflow = '';
    });
}
</script>
<?php
}, 'recall');
