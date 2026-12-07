<?php
/**
 * DENTARA - Portal Dokter: Riwayat Pemeriksaan Pasien EMR
 * File: dokter/riwayat_pasien.php
 */

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout_staff.php';

require_role(['dokter', 'admin']);

$user = current_user();
$id_dokter = (int)($user['id_dokter'] ?? 1);

render_staff_layout('Arsip Riwayat Rekam Medis Pasien', function() use ($id_dokter) {
    global $pdo;

    $today = date('Y-m-d');
    $search = trim($_GET['q'] ?? '');
    $tanggal_req = trim($_GET['tanggal'] ?? $today);
    $show_all_dates = ($tanggal_req === 'all' || $tanggal_req === '');
    $tanggal = (!$show_all_dates && preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal_req)) ? $tanggal_req : ($show_all_dates ? '' : $today);
    $is_today = ($tanggal === $today);

    $sql = "
        SELECT rm.*, p.nama_pasien, p.no_rm, p.nik, p.tgl_lahir, p.jenis_kelamin, p.alergi_obat,
               tp.rencana as rencana_kontrol, tp.tanggal_kontrol_berikut
        FROM rekam_medis rm
        JOIN pasien p ON rm.id_pasien = p.id_pasien
        LEFT JOIN treatment_plan tp ON rm.id_rekam = tp.id_rekam
        WHERE rm.id_dokter = ?
    ";
    $params = [$id_dokter];

    if ($tanggal !== '') {
        $sql .= " AND DATE(rm.tanggal_periksa) = ?";
        $params[] = $tanggal;
    }

    if ($search) {
        $sql .= " AND (p.nama_pasien LIKE ? OR p.no_rm LIKE ? OR rm.asesmen LIKE ?)";
        $params[] = "%{$search}%";
        $params[] = "%{$search}%";
        $params[] = "%{$search}%";
    }
    $sql .= " ORDER BY rm.tanggal_periksa DESC, rm.id_rekam DESC LIMIT 50";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rekams = $stmt->fetchAll();
?>
<div class="fade-in">
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-4 mb-6">
        <div>
            <h1 style="font-size:var(--text-2xl); margin-bottom:4px;">Arsip Rekam Medis Pasien</h1>
            <p class="text-muted" style="margin:0;">
                <?= $tanggal !== '' ? 'Riwayat pemeriksaan ' . ($is_today ? 'hari ini' : 'tanggal') . ' (' . tanggal_indo($tanggal, true) . ').' : 'Seluruh riwayat pemeriksaan, diagnosa, dan tindakan yang telah Anda berikan.' ?>
            </p>
        </div>
        <span class="badge badge-mint" style="font-size:14px; padding:6px 14px;">
            Total <?= $is_today ? 'Hari Ini' : ($tanggal !== '' ? date('d/m/Y', strtotime($tanggal)) : 'Semua') ?>: <?= count($rekams) ?> Rekam
        </span>
    </div>

    <!-- Search & Date Filter Box -->
    <div class="card p-4 mb-6">
        <form action="<?= base_url('dokter/riwayat_pasien.php') ?>" method="GET" class="d-flex align-items-center flex-wrap gap-2">
            <div class="input-icon-group flex-1" style="min-width:220px;">
                <i class="bx bx-search"></i>
                <input type="text" name="q" value="<?= e($search) ?>" class="form-control" placeholder="Cari Nama Pasien, No RM, atau Diagnosa...">
            </div>
            <input type="date" name="tanggal" value="<?= e($tanggal) ?>" class="form-control" style="width:165px;" title="Filter Tanggal Periksa">
            <button type="submit" class="btn btn-primary btn-sm"><i class="bx bx-search"></i> Cari Arsip</button>
            <?php if (!$show_all_dates): ?>
                <a href="<?= base_url('dokter/riwayat_pasien.php?tanggal=all' . ($search ? '&q=' . urlencode($search) : '')) ?>" class="btn btn-secondary btn-sm">Semua Tanggal</a>
            <?php endif; ?>
            <?php if (!$is_today || $search): ?>
                <a href="<?= base_url('dokter/riwayat_pasien.php') ?>" class="btn btn-ghost btn-sm">Hari Ini</a>
            <?php endif; ?>
        </form>
    </div>

    <!-- Tabel Arsip Rekam Medis -->
    <div class="card p-0" style="background:var(--surface); border:1px solid var(--border-color); border-radius:14px; box-shadow:0 2px 12px rgba(15,23,42,0.05); overflow:hidden;">
        <div class="table-wrapper" style="border:none; box-shadow:none; margin:0;">
            <table class="table-custom">
                <thead>
                    <tr>
                        <th>Tanggal Periksa</th>
                        <th>No. RM & Pasien</th>
                        <th>Diagnosa Asesmen</th>
                        <th>Rencana Terapi</th>
                        <th class="text-center">Cetak Rekam</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rekams)): ?>
                    <tr>
                        <td colspan="5" class="text-center p-5 text-muted">
                            Belum ada arsip riwayat rekam medis<?= $tanggal !== '' ? ' pada tanggal ' . tanggal_indo($tanggal, true) : '' ?>.
                        </td>
                    </tr>
                    <?php else: ?>
                        <?php foreach ($rekams as $r): ?>
                        <tr>
                            <td>
                                <strong><?= tanggal_indo($r['tanggal_periksa']) ?></strong>
                                <div style="font-size:12px; color:var(--text-muted);"><?= waktu_indo($r['created_at']) ?></div>
                            </td>
                            <td>
                                <strong style="color:var(--text-main); font-size:15px;"><?= e($r['nama_pasien']) ?></strong>
                                <span class="badge badge-mint" style="display:block; width:fit-content; margin-top:2px;"><?= e($r['no_rm']) ?></span>
                                <?php if ($r['alergi_obat']): ?>
                                    <span class="badge badge-danger" style="margin-top:2px;">Alergi: <?= e($r['alergi_obat']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <strong><?= e($r['asesmen']) ?></strong>
                                <div style="font-size:12px; color:var(--text-muted); margin-top:2px; max-width:260px;">
                                    O: <?= substr(e($r['objektif']), 0, 60) ?>...
                                </div>
                            </td>
                            <td style="max-width:240px; font-size:13px; color:var(--text-muted);">
                                <?= e($r['plan'] ?: '-') ?>
                                <?php if (!empty($r['rencana_kontrol']) || !empty($r['tanggal_kontrol_berikut'])): ?>
                                    <div style="margin-top:4px; font-size:11.5px; color:var(--primary);">
                                        <i class="bx bx-calendar"></i>
                                        Kontrol: <?= !empty($r['tanggal_kontrol_berikut']) ? tanggal_indo($r['tanggal_kontrol_berikut']) : 'Fleksibel' ?>
                                        <?= !empty($r['rencana_kontrol']) ? ' — ' . e($r['rencana_kontrol']) : '' ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td class="text-center">
                                <a href="<?= base_url('dokter/cetak_rekam.php?id_rekam=' . $r['id_rekam']) ?>" target="_blank" class="btn btn-secondary btn-sm no-spa">
                                    <i class="bx bx-printer"></i> Cetak Lembar EMR
                                </a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 px-4 py-3" style="background:#F8FAFC; border-top:1px solid var(--border-color); font-size:13px; color:var(--text-muted);">
            <span>
                Menampilkan <strong><?= count($rekams) ?></strong> arsip rekam medis<?= $tanggal !== '' ? ' untuk tanggal <strong>' . tanggal_indo($tanggal, true) . '</strong>' : ' dari seluruh tanggal' ?>.
            </span>
            <?php if (!$show_all_dates): ?>
                <a href="<?= base_url('dokter/riwayat_pasien.php?tanggal=all' . ($search ? '&q=' . urlencode($search) : '')) ?>" style="color:var(--primary); font-weight:700; text-decoration:none;">
                    Lihat arsip semua tanggal &rarr;
                </a>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php
}, 'riwayat_pasien');

