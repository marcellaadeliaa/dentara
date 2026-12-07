<?php
/**
 * DENTARA - Portal Dokter: Transparansi Fee Sharing & Rincian Pasien
 * File: dokter/fee_sharing.php
 */

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout_staff.php';

require_role(['dokter', 'admin']);

$user = current_user();
$is_admin = (($user['role'] ?? '') === 'admin');

if ($is_admin) {
    $all_dokters = $pdo->query("
        SELECT d.id_dokter, u.nama_lengkap, d.spesialisasi
        FROM dokter d
        JOIN pengguna u ON d.id_pengguna = u.id_pengguna
        ORDER BY u.nama_lengkap ASC
    ")->fetchAll();
    $id_dokter = (int)($_GET['id_dokter'] ?? ($_POST['id_dokter'] ?? ($all_dokters[0]['id_dokter'] ?? 0)));
} else {
    $all_dokters = [];
    $id_dokter = (int)($user['id_dokter'] ?? 0);
}

$periode_raw = trim($_GET['periode'] ?? ($_POST['periode'] ?? date('Y-m')));
$periode = preg_match('/^\d{4}-\d{2}$/', $periode_raw) ? $periode_raw : date('Y-m');

if ($id_dokter <= 0) {
    set_flash('error', 'Profil Dokter Tidak Ditemukan', 'Akun Anda belum terhubung dengan profil dokter.');
    header('Location: ' . base_url('dokter/panel_antrian.php'));
    exit;
}

// Handle POST: Kirim Komplain / Catatan Selisih Fee ke Admin
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        set_flash('error', 'Token Keamanan Kadaluarsa', 'Silakan ulangi pengiriman formulir.');
        header('Location: ' . base_url('dokter/fee_sharing.php?periode=' . urlencode($periode) . ($is_admin ? '&id_dokter=' . $id_dokter : '')));
        exit;
    }

    $action = $_POST['action'] ?? '';
    if ($action === 'kirim_komplain') {
        $id_rekam_komplain = (int)($_POST['id_rekam'] ?? 0);
        $pesan = trim($_POST['pesan'] ?? '');

        if ($pesan === '') {
            set_flash('warning', 'Pesan Kosong', 'Harap tuliskan keterangan selisih atau pasien yang ingin diklarifikasi.');
        } else {
            try {
                $stmt_ins = $pdo->prepare("
                    INSERT INTO fee_komplain (id_dokter, periode_bulan, id_rekam, pesan, status)
                    VALUES (?, ?, ?, ?, 'menunggu')
                ");
                $stmt_ins->execute([
                    $id_dokter,
                    $periode,
                    $id_rekam_komplain > 0 ? $id_rekam_komplain : null,
                    $pesan
                ]);
                catat_log($pdo, 'KOMPLAIN_FEE_DOKTER', "Dokter #{$id_dokter} mengirim catatan selisih fee periode {$periode}");
                set_flash('success', 'Laporan Terkirim', 'Catatan selisih fee Anda telah dikirim ke Admin Klinik untuk ditinjau.');
            } catch (Exception $e) {
                set_flash('error', 'Gagal Mengirim Laporan', $e->getMessage());
            }
        }
    }

    header('Location: ' . base_url('dokter/fee_sharing.php?periode=' . urlencode($periode) . ($is_admin ? '&id_dokter=' . $id_dokter : '')));
    exit;
}

// Handle Export CSV Rincian Pasien Dokter
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $data = get_fee_sharing_detail_pasien($pdo, $id_dokter, $periode);
    $dok_info = $data['dokter'];
    $persen = (float)($dok_info['persen_fee'] ?? 0);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=rincian_fee_dokter_' . $id_dokter . '_' . $periode . '.csv');

    $out = fopen('php://output', 'w');
    fputcsv($out, ['Tanggal Periksa', 'No Antrean', 'No RM', 'Nama Pasien', 'Tindakan Medis', 'Status Tagihan', 'No Kuitansi', 'Omset Tindakan', 'Persen Fee (%)', 'Nominal Fee', 'Masuk Hitungan Fee']);

    foreach ($data['items'] as $it) {
        $tindakan_str = empty($it['tindakan_list'])
            ? 'Konsultasi saja (Tanpa tindakan)'
            : implode('; ', array_map(fn($t) => $t['nama_layanan'] . ($t['nomor_gigi'] ? " (#{$t['nomor_gigi']})" : '') . " x{$t['jumlah']}", $it['tindakan_list']));
        $status_tagihan = $it['status_tagihan'] ? strtoupper(str_replace('_', ' ', $it['status_tagihan'])) : 'BELUM ADA TAGIHAN';
        fputcsv($out, [
            $it['tanggal_periksa'],
            $it['nomor_antrian'] ? format_kode_antrian($it['kode_antrian'] ?? null, (int)$it['nomor_antrian']) : '-',
            $it['no_rm'] ?: '-',
            $it['nama_pasien'],
            $tindakan_str,
            $status_tagihan,
            $it['no_kuitansi'] ?: '-',
            $it['omset_tindakan'],
            $persen,
            $it['nominal_fee'],
            $it['masuk_fee'] ? 'Ya (Lunas)' : ($it['is_lunas'] ? 'Lunas (Rp 0 tindakan)' : 'Menunggu Pelunasan')
        ]);
    }
    fclose($out);
    exit;
}

render_staff_layout('Fee Sharing & Rincian Pasien', function() use ($id_dokter, $periode, $is_admin, $all_dokters) {
    global $pdo;

    $data = get_fee_sharing_detail_pasien($pdo, $id_dokter, $periode);
    $dokter = $data['dokter'];
    $items = $data['items'];
    $sum = $data['summary'];
    $persen_fee = (float)($dokter['persen_fee'] ?? 0);

    // Cek data kunci fee dari admin
    $stmt_lock = $pdo->prepare("
        SELECT * FROM fee_sharing
        WHERE id_dokter = ? AND periode_bulan = ?
        ORDER BY id_fee DESC LIMIT 1
    ");
    $stmt_lock->execute([$id_dokter, $periode]);
    $fee_lock = $stmt_lock->fetch();

    // Ambil riwayat komplain dokter periode ini
    $stmt_komp = $pdo->prepare("
        SELECT k.*, rm.tanggal_periksa, p.nama_pasien
        FROM fee_komplain k
        LEFT JOIN rekam_medis rm ON k.id_rekam = rm.id_rekam
        LEFT JOIN pasien p ON rm.id_pasien = p.id_pasien
        WHERE k.id_dokter = ? AND k.periode_bulan = ?
        ORDER BY k.id_komplain DESC
    ");
    $stmt_komp->execute([$id_dokter, $periode]);
    $komplains = $stmt_komp->fetchAll();

    $klinik = $pdo->query("SELECT * FROM pengaturan_klinik LIMIT 1")->fetch() ?: [];
?>

<style>
@media print {
    .no-print, .staff-sidebar, .staff-topbar, .sidebar-overlay, #spa-progress-bar {
        display: none !important;
    }
    .staff-main, .content-wrapper, .fade-in {
        margin: 0 !important;
        padding: 0 !important;
        width: 100% !important;
    }
    .print-only-header {
        display: block !important;
    }
}
.print-only-header {
    display: none;
    border-bottom: 2px solid #0F172A;
    padding-bottom: 10px;
    margin-bottom: 16px;
}
</style>

<div class="fade-in">
    <!-- Header Cetak PDF -->
    <div class="print-only-header">
        <div style="display:flex; justify-content:space-between; align-items:center;">
            <div>
                <h2 style="margin:0; font-size:16pt;"><?= e($klinik['nama_klinik'] ?? 'DENTARA Dental Care') ?></h2>
                <div style="font-size:9pt; color:#475569;">Laporan Transparansi Jasa Medis &amp; Rincian Pasien Dokter</div>
            </div>
            <div style="text-align:right; font-size:9pt;">
                <div><strong><?= e($dokter['nama_lengkap'] ?? '-') ?></strong> (<?= e(format_spesialisasi_dokter($dokter['spesialisasi'] ?? '')) ?>)</div>
                <div>Periode: <?= tanggal_indo($periode . '-01') ?></div>
            </div>
        </div>
    </div>

    <!-- Header Halaman -->
    <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3 no-print">
        <div>
            <h1 style="font-size:var(--text-2xl); margin:0;">Transparansi Fee Sharing Dokter</h1>
            <p class="text-muted" style="margin:0;">
                Rincian lengkap seluruh pasien yang Anda tangani dan perhitungan pendapatan jasa medis (<?= number_format($persen_fee, 1) ?>% dari tindakan).
            </p>
        </div>
        <div class="d-flex gap-2 flex-wrap">
            <button type="button" class="btn btn-warning btn-sm" onclick="bukaModalKomplain()">
                <i class="bx bx-message-square-error"></i> Laporkan Selisih / Komplain
            </button>
            <a href="<?= base_url('dokter/fee_sharing.php?periode=' . urlencode($periode) . ($is_admin ? '&id_dokter=' . $id_dokter : '') . '&export=csv') ?>" class="btn btn-secondary btn-sm no-spa">
                <i class="bx bx-download"></i> Export CSV
            </a>
            <button type="button" class="btn btn-primary btn-sm" onclick="window.print()">
                <i class="bx bx-printer"></i> Cetak Rincian
            </button>
        </div>
    </div>

    <!-- Filter Periode & Dokter (jika admin) -->
    <div class="card p-3 mb-4 no-print" style="background:var(--surface);">
        <form method="GET" action="<?= base_url('dokter/fee_sharing.php') ?>" class="d-flex align-items-center gap-3 flex-wrap">
            <div class="d-flex align-items-center gap-2">
                <label class="form-label font-bold mb-0">Periode Bulan:</label>
                <input type="month" name="periode" class="form-control" style="max-width:190px;" value="<?= e($periode) ?>" onchange="this.form.submit()">
            </div>

            <?php if ($is_admin && !empty($all_dokters)): ?>
            <div class="d-flex align-items-center gap-2">
                <label class="form-label font-bold mb-0">Lihat Dokter:</label>
                <select name="id_dokter" class="form-select" style="max-width:260px;" onchange="this.form.submit()">
                    <?php foreach ($all_dokters as $ad): ?>
                        <option value="<?= (int)$ad['id_dokter'] ?>" <?= (int)$ad['id_dokter'] === $id_dokter ? 'selected' : '' ?>>
                            <?= e($ad['nama_lengkap']) ?> (<?= e(format_spesialisasi_dokter($ad['spesialisasi'])) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>

            <button type="submit" class="btn btn-secondary btn-sm">Tampilkan</button>
        </form>
    </div>

    <!-- 4 Kartu Ringkasan -->
    <div class="row g-4 mb-4">
        <div class="col-12 col-sm-6 col-xl-3">
            <div class="card p-4 h-100" style="background:var(--surface); border-left:5px solid var(--primary-teal);">
                <div style="font-size:var(--text-xs); color:var(--text-muted); font-weight:700;">PENDAPATAN FEE (TAGIHAN LUNAS)</div>
                <div style="font-size:var(--text-2xl); font-weight:800; font-family:var(--font-heading); color:var(--primary-teal); margin-top:4px;">
                    <?= rupiah($sum['nominal_fee_lunas']) ?>
                </div>
                <div style="font-size:12px; color:var(--text-muted); margin-top:4px;">
                    Dari omset tindakan lunas: <strong><?= rupiah($sum['omset_lunas']) ?></strong>
                </div>
                <?php if ($fee_lock): ?>
                    <div style="font-size:11px; color:var(--success); margin-top:4px;">
                        <i class="bx bx-check-double"></i> Dikunci Admin: <?= rupiah($fee_lock['nominal_fee']) ?>
                    </div>
                <?php else: ?>
                    <div style="font-size:11px; color:var(--text-muted); margin-top:4px;">
                        <i class="bx bx-time"></i> Belum dikunci Admin bulan ini
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="col-12 col-sm-6 col-xl-3">
            <div class="card p-4 h-100" style="background:var(--surface); border-left:5px solid var(--accent-orange);">
                <div style="font-size:var(--text-xs); color:var(--text-muted); font-weight:700;">POTENSI FEE MENUNGGU KASIR</div>
                <div style="font-size:var(--text-2xl); font-weight:800; font-family:var(--font-heading); color:var(--accent-orange); margin-top:4px;">
                    <?= rupiah($sum['nominal_fee_pending']) ?>
                </div>
                <div style="font-size:12px; color:var(--text-muted); margin-top:4px;">
                    Omset tindakan belum lunas: <strong><?= rupiah($sum['omset_pending']) ?></strong>
                </div>
            </div>
        </div>

        <div class="col-12 col-sm-6 col-xl-3">
            <div class="card p-4 h-100" style="background:var(--surface); border-left:5px solid var(--accent-blue);">
                <div style="font-size:var(--text-xs); color:var(--text-muted); font-weight:700;">JUMLAH PASIEN DITANGANI</div>
                <div style="font-size:var(--text-2xl); font-weight:800; font-family:var(--font-heading); color:var(--accent-blue); margin-top:4px;">
                    <?= $sum['total_ditangani'] ?> Pasien
                </div>
                <div style="font-size:12px; margin-top:4px;">
                    <span class="badge badge-success" style="font-size:11px;"><?= $sum['pasien_lunas'] ?> Lunas</span>
                    <?php if ($sum['pasien_belum_lunas'] > 0): ?>
                        <span class="badge badge-warning" style="font-size:11px;"><?= $sum['pasien_belum_lunas'] ?> Belum Bayar</span>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="col-12 col-sm-6 col-xl-3">
            <div class="card p-4 h-100" style="background:var(--surface); border-left:5px solid var(--soft-violet, #8B7CF6);">
                <div style="font-size:var(--text-xs); color:var(--text-muted); font-weight:700;">PORSI BAGI HASIL ANDA</div>
                <div style="font-size:var(--text-2xl); font-weight:800; font-family:var(--font-heading); margin-top:4px;">
                    <?= number_format($persen_fee, 1) ?>%
                </div>
                <div style="font-size:12px; color:var(--text-muted); margin-top:4px;">
                    <?= e($dokter['nama_lengkap'] ?? '') ?> &bull; STR: <?= e($dokter['no_str'] ?: '-') ?>
                </div>
            </div>
        </div>
    </div>

    <?php if ($fee_lock && abs((float)$fee_lock['nominal_fee'] - $sum['nominal_fee_lunas']) >= 1): ?>
    <div class="alert alert-warning mb-4">
        <i class="bx bx-error-circle" style="font-size:20px;"></i>
        <div>
            <strong>Perhatian Selisih Angka Kunci:</strong> Nominal yang pernah dikunci Admin sebesar <strong><?= rupiah($fee_lock['nominal_fee']) ?></strong> berbeda dengan perhitungan transaksi lunas terkini (<strong><?= rupiah($sum['nominal_fee_lunas']) ?></strong>). Kemungkinan ada tagihan pasien yang baru lunas setelah periode dikunci — Anda dapat menghubungi Admin atau menggunakan tombol <em>Laporkan Selisih / Komplain</em>.
        </div>
    </div>
    <?php endif; ?>

    <!-- Tabel Rincian Per Pasien -->
    <div class="card p-0 mb-4" style="background:var(--surface); overflow:hidden;">
        <div class="p-4 border-bottom d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <h3 style="font-family:var(--font-heading); font-size:var(--text-lg); margin:0;">
                    <i class="bx bx-list-ul text-primary"></i> Rincian Pasien Ditangani &amp; Perhitungan Fee
                </h3>
                <div class="text-muted" style="font-size:12px;">
                    Menampilkan seluruh pemeriksaan Anda pada periode <strong><?= tanggal_indo($periode . '-01') ?></strong> beserta status pelunasan kasir.
                </div>
            </div>
            <span class="badge badge-mint"><?= count($items) ?> Kunjungan</span>
        </div>

        <div class="table-responsive">
            <table class="table mb-0">
                <thead>
                    <tr>
                        <th style="width:45px;">No</th>
                        <th>Tanggal &amp; Antrean</th>
                        <th>Pasien &amp; Diagnosa</th>
                        <th>Rincian Tindakan Medis</th>
                        <th class="text-center">Status Kasir</th>
                        <th class="text-end">Omset Tindakan</th>
                        <th class="text-end">Fee Dokter (<?= number_format($persen_fee, 1) ?>%)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($items)): ?>
                        <tr>
                            <td colspan="7" class="text-center py-5 text-muted">
                                Belum ada catatan pemeriksaan pasien pada periode ini.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($items as $idx => $it): ?>
                            <tr style="<?= !$it['is_lunas'] ? 'background:rgba(245, 158, 11, 0.04);' : '' ?>">
                                <td><?= $idx + 1 ?></td>
                                <td>
                                    <strong><?= tanggal_indo($it['tanggal_periksa']) ?></strong>
                                    <div class="text-muted" style="font-size:11.5px;">
                                        <?= $it['nomor_antrian'] ? e(format_kode_antrian($it['kode_antrian'] ?? null, (int)$it['nomor_antrian'])) : '-' ?>
                                        <?= !empty($it['nama_ruangan']) ? ' &bull; ' . e($it['nama_ruangan']) : '' ?>
                                        <?= $it['kode_booking'] ? ' &bull; ' . e($it['kode_booking']) : '' ?>
                                    </div>
                                </td>
                                <td>
                                    <strong><?= e($it['nama_pasien']) ?></strong>
                                    <div style="font-size:11.5px; color:var(--text-muted);">
                                        RM: <?= e($it['no_rm'] ?: '-') ?>
                                    </div>
                                    <?php if (!empty($it['asesmen'])): ?>
                                        <div style="font-size:11.5px; color:var(--text-muted); max-width:210px;">
                                            Dx: <?= e(mb_strimwidth($it['asesmen'], 0, 55, '...')) ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (empty($it['tindakan_list'])): ?>
                                        <span class="badge badge-secondary" style="font-size:11px;">Konsultasi saja (Tanpa tindakan)</span>
                                    <?php else: ?>
                                        <ul style="margin:0; padding-left:16px; font-size:12.5px;">
                                            <?php foreach ($it['tindakan_list'] as $tl): ?>
                                                <li>
                                                    <strong><?= e($tl['nama_layanan']) ?></strong>
                                                    <?= $tl['nomor_gigi'] ? '<span class="badge badge-mint" style="font-size:10px;">Gigi #' . e($tl['nomor_gigi']) . '</span>' : '' ?>
                                                    <span class="text-muted">(<?= (int)$tl['jumlah'] ?> &times; <?= rupiah($tl['tarif_saat_itu']) ?>)</span>
                                                </li>
                                            <?php endforeach; ?>
                                        </ul>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <?php if ($it['is_lunas']): ?>
                                        <span class="badge badge-success">Lunas</span>
                                        <?php if (!empty($it['no_kuitansi'])): ?>
                                            <div style="font-size:11px; color:var(--text-muted); margin-top:2px;"><?= e($it['no_kuitansi']) ?></div>
                                        <?php endif; ?>
                                    <?php elseif ($it['status_tagihan'] === 'belum_bayar'): ?>
                                        <span class="badge badge-warning">Belum Bayar</span>
                                        <div style="font-size:10.5px; color:#B45309; margin-top:2px;">Menunggu kasir</div>
                                    <?php else: ?>
                                        <span class="badge badge-secondary">Tanpa Tagihan</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end font-bold"><?= rupiah($it['omset_tindakan']) ?></td>
                                <td class="text-end">
                                    <?php if ($it['masuk_fee']): ?>
                                        <strong style="color:var(--primary-teal); font-size:15px;"><?= rupiah($it['nominal_fee']) ?></strong>
                                        <div style="font-size:10.5px; color:var(--success);">Masuk hitungan</div>
                                    <?php elseif (!$it['is_lunas'] && $it['nominal_fee'] > 0): ?>
                                        <strong style="color:var(--accent-orange);"><?= rupiah($it['nominal_fee']) ?></strong>
                                        <div style="font-size:10.5px; color:#B45309;">Tertunda (blm lunas)</div>
                                    <?php else: ?>
                                        <span class="text-muted">Rp 0</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
                <?php if (!empty($items)): ?>
                <tfoot>
                    <tr style="background:var(--surface-subtle); font-weight:800;">
                        <td colspan="5" class="text-end">TOTAL LUNAS (SIAP DITERIMA):</td>
                        <td class="text-end"><?= rupiah($sum['omset_lunas']) ?></td>
                        <td class="text-end text-primary" style="font-size:16px;"><?= rupiah($sum['nominal_fee_lunas']) ?></td>
                    </tr>
                </tfoot>
                <?php endif; ?>
            </table>
        </div>
    </div>

    <!-- Riwayat Komplain / Catatan Selisih Dokter -->
    <div class="card p-4 mb-4 no-print" style="background:var(--surface);">
        <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
            <h3 style="font-family:var(--font-heading); font-size:var(--text-lg); margin:0;">
                <i class="bx bx-message-square-detail text-warning"></i> Riwayat Catatan Selisih / Komplain Periode Ini
            </h3>
            <button type="button" class="btn btn-secondary btn-sm" onclick="bukaModalKomplain()">
                <i class="bx bx-plus"></i> Buat Catatan Baru
            </button>
        </div>

        <?php if (empty($komplains)): ?>
            <p class="text-muted mb-0" style="font-size:13px;">
                Belum ada catatan selisih atau komplain yang Anda kirimkan untuk periode ini.
            </p>
        <?php else: ?>
            <div style="display:flex; flex-direction:column; gap:10px;">
                <?php foreach ($komplains as $k): ?>
                    <div class="p-3 rounded" style="border:1px solid var(--border-color); background:var(--surface-subtle);">
                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-1">
                            <div>
                                <span class="badge <?= $k['status'] === 'ditanggapi' ? 'badge-success' : 'badge-warning' ?>">
                                    <?= $k['status'] === 'ditanggapi' ? 'Sudah Ditanggapi Admin' : 'Menunggu Tanggapan Admin' ?>
                                </span>
                                <?php if (!empty($k['nama_pasien'])): ?>
                                    <span class="badge badge-secondary" style="font-size:11px;">
                                        Pasien: <?= e($k['nama_pasien']) ?> (<?= tanggal_indo($k['tanggal_periksa']) ?>)
                                    </span>
                                <?php endif; ?>
                            </div>
                            <small class="text-muted"><?= format_datetime_indo($k['created_at']) ?></small>
                        </div>
                        <div style="font-size:13.5px; margin-top:4px;"><?= nl2br(e($k['pesan'])) ?></div>
                        <?php if (!empty($k['balasan_admin'])): ?>
                            <div class="mt-2 p-2 rounded" style="background:rgba(43,181,160,0.08); border-left:3px solid var(--primary-teal); font-size:13px;">
                                <strong>Tanggapan Admin:</strong> <?= nl2br(e($k['balasan_admin'])) ?>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Modal Kirim Komplain / Selisih -->
<div id="modal-komplain-fee" class="modal-backdrop no-print" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.6); z-index:9999; align-items:center; justify-content:center;">
    <div class="card p-4" style="max-width:520px; width:92%; background:var(--surface); border-radius:12px;">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <h4 style="margin:0; font-family:var(--font-heading);">
                <i class="bx bx-message-square-error text-warning"></i> Laporkan Selisih / Komplain Fee
            </h4>
            <button type="button" class="btn btn-ghost btn-sm" onclick="tutupModalKomplain()">&times;</button>
        </div>

        <form method="POST" action="<?= base_url('dokter/fee_sharing.php?periode=' . urlencode($periode) . ($is_admin ? '&id_dokter=' . $id_dokter : '')) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="kirim_komplain">
            <input type="hidden" name="periode" value="<?= e($periode) ?>">
            <?php if ($is_admin): ?>
                <input type="hidden" name="id_dokter" value="<?= $id_dokter ?>">
            <?php endif; ?>

            <div class="mb-3">
                <label class="form-label font-bold">Pasien Terkait (Opsional)</label>
                <select name="id_rekam" class="form-select">
                    <option value="">-- Umum / Seluruh Periode <?= e($periode) ?> --</option>
                    <?php foreach ($items as $it): ?>
                        <option value="<?= (int)$it['id_rekam'] ?>">
                            <?= tanggal_indo($it['tanggal_periksa']) ?> — <?= e($it['nama_pasien']) ?> (<?= $it['is_lunas'] ? 'Lunas' : 'Belum Bayar' ?> - <?= rupiah($it['nominal_fee']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="mb-4">
                <label class="form-label font-bold">Keterangan Selisih / Pertanyaan <span class="text-danger">*</span></label>
                <textarea name="pesan" class="form-control" rows="4" required placeholder="Contoh: Saya menangani 5 pasien minggu ini, namun 2 pasien atas nama ... belum masuk rincian lunas. Mohon dicek di kasir/admin."></textarea>
            </div>

            <div class="d-flex justify-content-end gap-2">
                <button type="button" class="btn btn-secondary" onclick="tutupModalKomplain()">Batal</button>
                <button type="submit" class="btn btn-primary">Kirim ke Admin</button>
            </div>
        </form>
    </div>
</div>

<script>
function bukaModalKomplain() {
    document.getElementById('modal-komplain-fee').style.display = 'flex';
}
function tutupModalKomplain() {
    document.getElementById('modal-komplain-fee').style.display = 'none';
}
</script>
<?php
}, 'fee_sharing');
