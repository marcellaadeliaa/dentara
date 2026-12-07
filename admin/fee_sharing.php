<?php
/**
 * DENTARA - Portal Admin: Perhitungan & Slip Fee Sharing Dokter
 * File: admin/fee_sharing.php
 */

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout_staff.php';

require_role(['admin']);

$periode_raw = $_GET['periode'] ?? ($_POST['periode'] ?? date('Y-m'));
$periode = preg_match('/^\d{4}-\d{2}$/', $periode_raw) ? $periode_raw : date('Y-m');

// Handle Export CSV
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=fee_sharing_dokter_' . $periode . '.csv');

    $output = fopen('php://output', 'w');
    fputcsv($output, ['ID Dokter', 'Nama Dokter', 'Spesialisasi', 'Periode', 'Total Pasien Ditangani', 'Pasien Lunas', 'Pasien Belum Bayar', 'Total Omset Tindakan (Lunas)', 'Persen Fee (%)', 'Nominal Fee Dokter (Lunas)', 'Potensi Fee Pending']);

    $rekap_csv = get_fee_sharing_rekap($pdo, $periode);
    foreach ($rekap_csv as $row) {
        fputcsv($output, [
            $row['id_dokter'],
            $row['nama_lengkap'],
            format_spesialisasi_dokter($row['spesialisasi']),
            $periode,
            $row['total_ditangani'],
            $row['jumlah_pasien'],
            $row['pasien_belum_lunas'],
            $row['omset_tindakan'],
            $row['persen_fee'],
            $row['nominal_fee'],
            $row['nominal_fee_pending']
        ]);
    }
    fclose($output);
    exit;
}

// Handle POST: Simpan/Kunci Fee atau Tanggapi Komplain Dokter
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        set_flash('error', 'Token Keamanan Kadaluarsa', 'Silakan coba lagi.');
        header('Location: ' . base_url('admin/fee_sharing.php?periode=' . urlencode($periode)));
        exit;
    }

    $action = $_POST['action'] ?? 'kunci_fee';

    try {
        if ($action === 'tanggapi_komplain') {
            $id_komplain = (int)($_POST['id_komplain'] ?? 0);
            $balasan = trim($_POST['balasan_admin'] ?? '');
            if ($id_komplain <= 0 || $balasan === '') {
                throw new Exception('Harap isi tanggapan admin terlebih dahulu.');
            }
            $stmt_rep = $pdo->prepare("
                UPDATE fee_komplain
                SET balasan_admin = ?, status = 'ditanggapi', updated_at = CURRENT_TIMESTAMP
                WHERE id_komplain = ?
            ");
            $stmt_rep->execute([$balasan, $id_komplain]);
            catat_log($pdo, 'Tanggapi Komplain Fee', "Menanggapi komplain fee #$id_komplain periode $periode");
            set_flash('success', 'Tanggapan Tersimpan', 'Tanggapan admin untuk catatan selisih dokter telah dikirim.');
        } else {
            $id_dokter = (int)($_POST['id_dokter'] ?? 0);
            if ($id_dokter <= 0) {
                throw new Exception('Dokter tidak valid.');
            }

            // Hitung langsung di server berdasarkan data lunas agar sinkron 100%
            $detail = get_fee_sharing_detail_pasien($pdo, $id_dokter, $periode);
            if (empty($detail['dokter'])) {
                throw new Exception('Data dokter tidak ditemukan.');
            }
            $sum = $detail['summary'];
            $persen_default = (float)($detail['dokter']['persen_fee'] ?? 0);
            $persen_input_raw = isset($_POST['persen_fee']) && trim((string)$_POST['persen_fee']) !== ''
                ? (float)$_POST['persen_fee']
                : $persen_default;
            if ($persen_input_raw < 0 || $persen_input_raw > 100) {
                throw new Exception('Persentase bagi hasil harus berada di antara 0% hingga 100%.');
            }
            $persen = round($persen_input_raw, 2);
            $jml_pasien = (int)$sum['pasien_lunas'];
            $omset = (float)$sum['omset_lunas'];
            $nominal = round(($omset * $persen) / 100, 2);

            if (!empty($_POST['update_master_persen'])) {
                $stmt_mp = $pdo->prepare("UPDATE dokter SET persen_fee = ? WHERE id_dokter = ?");
                $stmt_mp->execute([$persen, $id_dokter]);
            }

            $stmt_chk = $pdo->prepare("SELECT id_fee FROM fee_sharing WHERE id_dokter = ? AND periode_bulan = ? ORDER BY id_fee DESC LIMIT 1");
            $stmt_chk->execute([$id_dokter, $periode]);
            $existing_id = $stmt_chk->fetchColumn();

            if ($existing_id) {
                $stmt_upd = $pdo->prepare("
                    UPDATE fee_sharing
                    SET jumlah_pasien = ?, total_pendapatan_tindakan = ?, persen_fee = ?, nominal_fee = ?, created_at = CURRENT_TIMESTAMP
                    WHERE id_fee = ?
                ");
                $stmt_upd->execute([$jml_pasien, $omset, $persen, $nominal, $existing_id]);
                $aksi_label = 'diperbarui';
            } else {
                $stmt_ins = $pdo->prepare("
                    INSERT INTO fee_sharing (id_dokter, periode_bulan, jumlah_pasien, total_pendapatan_tindakan, persen_fee, nominal_fee)
                    VALUES (?, ?, ?, ?, ?, ?)
                ");
                $stmt_ins->execute([$id_dokter, $periode, $jml_pasien, $omset, $persen, $nominal]);
                $aksi_label = 'dikunci';
            }

            $nama_dok = $detail['dokter']['nama_lengkap'] ?? ('Dokter #' . $id_dokter);
            catat_log($pdo, 'Kunci Fee Dokter', "Fee {$nama_dok} periode {$periode} {$aksi_label}: " . rupiah($nominal) . " ({$jml_pasien} pasien lunas, {$persen}%)");
            set_flash(
                'success',
                $existing_id ? 'Fee Berhasil Diperbarui!' : 'Fee Berhasil Dikunci!',
                "Fee {$nama_dok} periode {$periode} telah {$aksi_label} sebesar " . rupiah($nominal) . " ({$jml_pasien} pasien lunas, bagi hasil " . number_format($persen, 1) . "%)."
            );
        }
    } catch (Exception $e) {
        set_flash('error', 'Gagal Memproses Data', $e->getMessage());
    }

    header('Location: ' . base_url('admin/fee_sharing.php?periode=' . urlencode($periode)));
    exit;
}

render_staff_layout('Fee Sharing Dokter', function() use ($periode) {
    global $pdo;

    // Profil klinik untuk kop surat
    $klinik = $pdo->query("SELECT * FROM pengaturan_klinik LIMIT 1")->fetch() ?: [];

    // Ambil data rekap + rincian pasien menggunakan helper konsisten
    $rekap_fee = get_fee_sharing_rekap($pdo, $periode);

    // Ambil daftar komplain fee dokter
    $stmt_komp = $pdo->prepare("
        SELECT k.*, u.nama_lengkap AS nama_dokter, rm.tanggal_periksa, p.nama_pasien
        FROM fee_komplain k
        JOIN dokter d ON k.id_dokter = d.id_dokter
        JOIN pengguna u ON d.id_pengguna = u.id_pengguna
        LEFT JOIN rekam_medis rm ON k.id_rekam = rm.id_rekam
        LEFT JOIN pasien p ON rm.id_pasien = p.id_pasien
        WHERE k.periode_bulan = ? OR k.status = 'menunggu'
        ORDER BY FIELD(k.status, 'menunggu', 'ditanggapi') ASC, k.id_komplain DESC
    ");
    $stmt_komp->execute([$periode]);
    $komplains = $stmt_komp->fetchAll();

    $grand_omset = 0;
    $grand_fee = 0;
    $grand_pasien = 0;
    $grand_ditangani = 0;
    foreach ($rekap_fee as $r) {
        $grand_omset += $r['omset_tindakan'];
        $grand_fee += $r['nominal_fee'];
        $grand_pasien += (int)$r['jumlah_pasien'];
        $grand_ditangani += (int)$r['total_ditangani'];
    }
    ?>

    <!-- STYLE DEDIKASI CETAK LAPORAN PROFESIONAL -->
    <style>
    @media screen {
        .print-document-sheet {
            display: none !important;
        }
    }
    @media print {
        @page {
            size: A4 portrait;
            margin: 12mm 12mm 12mm 12mm;
        }
        * {
            box-sizing: border-box !important;
        }
        html, body {
            background: #FFFFFF !important;
            color: #0F172A !important;
            font-family: 'Nunito', Arial, sans-serif !important;
            font-size: 9pt !important;
            margin: 0 !important;
            padding: 0 !important;
            -webkit-print-color-adjust: exact !important;
            print-color-adjust: exact !important;
        }
        .no-print,
        .screen-ui,
        .staff-sidebar,
        .staff-topbar,
        .sidebar-overlay,
        #spa-progress-bar,
        .theme-toggle-btn {
            display: none !important;
        }
        .staff-main, .content-wrapper, .fade-in {
            margin: 0 !important;
            padding: 0 !important;
            width: 100% !important;
            max-width: 100% !important;
        }
        .print-document-sheet {
            display: none !important;
            width: 100% !important;
            padding: 6mm 8mm !important;
            background: #FFFFFF !important;
            color: #0F172A !important;
        }
        .print-document-sheet.print-active {
            display: block !important;
        }
        .print-document-sheet table {
            page-break-inside: auto;
        }
        .print-document-sheet tr {
            page-break-inside: avoid;
            page-break-after: auto;
        }
    }

    /* Professional Print Styling Elements */
    .print-kop-surat {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 16px;
        border-bottom: 2.5px solid #0F172A;
        padding-bottom: 10px;
        margin-bottom: 14px;
    }
    .print-kop-brand {
        display: flex;
        align-items: center;
        gap: 12px;
        flex: 1;
        min-width: 0;
    }
    .print-kop-brand .logo-img {
        width: 56px;
        height: 56px;
        object-fit: contain;
    }
    .print-kop-info h1 {
        font-size: 15pt;
        font-weight: 800;
        margin: 0;
        color: #0F172A;
        font-family: 'Fredoka', 'Nunito', sans-serif;
        letter-spacing: 0.4px;
    }
    .print-kop-info .tagline {
        font-size: 7.5pt;
        font-weight: 700;
        color: #0D9488;
        letter-spacing: 0.6px;
        margin-top: 2px;
    }
    .print-kop-info p {
        font-size: 7.5pt;
        margin: 2px 0 0 0;
        color: #475569;
    }
    .print-kop-badge {
        text-align: right;
        flex-shrink: 0;
        white-space: nowrap;
    }
    .print-kop-badge .doc-title-badge {
        font-size: 7.5pt;
        font-weight: 800;
        color: #0F172A;
        background: #F1F5F9;
        padding: 4px 10px;
        border-radius: 5px;
        display: inline-block;
        border: 1px solid #94A3B8;
        letter-spacing: 0.3px;
    }
    .print-kop-badge .doc-meta {
        font-size: 7.5pt;
        color: #475569;
        margin-top: 3px;
    }

    .print-report-title {
        text-align: center;
        margin-bottom: 14px;
    }
    .print-report-title h2 {
        font-size: 13pt;
        font-weight: 800;
        margin: 0;
        color: #0F172A;
        letter-spacing: 0.5px;
    }
    .print-report-title .sub-periode {
        font-size: 9pt;
        color: #475569;
        margin-top: 2px;
        font-weight: 600;
    }

    /* 3 Summary Badges */
    .print-metrics-summary {
        display: grid;
        grid-template-columns: repeat(3, 1fr);
        gap: 10px;
        margin-bottom: 14px;
    }
    .print-metric-card {
        border: 1px solid #CBD5E1;
        border-radius: 6px;
        padding: 8px 12px;
        background: #F8FAFC;
    }
    .print-metric-card .metric-label {
        font-size: 7.5pt;
        font-weight: 700;
        color: #64748B;
        text-transform: uppercase;
        letter-spacing: 0.4px;
    }
    .print-metric-card .metric-val {
        font-size: 13pt;
        font-weight: 800;
        margin-top: 2px;
        color: #0F172A;
    }

    /* Formal Table */
    .table-formal-print {
        width: 100%;
        border-collapse: collapse;
        margin-bottom: 14px;
        font-size: 8.5pt;
    }
    .table-formal-print th, 
    .table-formal-print td {
        border: 1px solid #CBD5E1;
        padding: 6px 8px;
        vertical-align: middle;
    }
    .table-formal-print th {
        background: #F1F5F9;
        font-weight: 800;
        color: #1E293B;
        text-align: left;
    }
    .table-formal-print tbody tr:nth-child(even) {
        background: #F8FAFC;
    }
    .table-formal-print tfoot th {
        background: #E2E8F0;
        font-weight: 800;
        border-top: 2px solid #0F172A;
    }

    /* Legal Note & Signature */
    .print-legal-note {
        font-size: 7.5pt;
        color: #64748B;
        font-style: italic;
        margin-bottom: 24px;
        line-height: 1.4;
    }
    .print-sign-area {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        page-break-inside: avoid;
        margin-top: 20px;
    }
    .print-sign-box {
        text-align: center;
        width: 180px;
        font-size: 8.5pt;
    }
    .print-sign-space {
        height: 60px;
    }
    .print-sign-name {
        font-weight: 800;
        border-bottom: 1px solid #0F172A;
        padding-bottom: 2px;
        margin-bottom: 2px;
    }
    .print-sign-role {
        font-size: 7.5pt;
        color: #64748B;
    }

    /* Styling Tab Filter & Summary di Modal Rincian Pasien */
    .rincian-summary-grid {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 10px;
        margin-bottom: 14px;
    }
    .rincian-summary-card {
        border: 1px solid var(--border-color);
        border-radius: 10px;
        padding: 10px 12px;
        background: var(--surface-subtle);
    }
    .rincian-filter-tabs {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        margin-bottom: 12px;
    }
    .rincian-tab-btn {
        border: 1px solid var(--border-color);
        background: var(--surface-subtle);
        color: var(--text-muted);
        border-radius: 999px;
        padding: 5px 13px;
        font-size: 12px;
        font-weight: 700;
        cursor: pointer;
        transition: all 0.15s ease;
    }
    .rincian-tab-btn.is-active {
        background: var(--primary);
        border-color: var(--primary);
        color: #FFFFFF;
    }
    @media (max-width: 680px) {
        .rincian-summary-grid {
            grid-template-columns: 1fr;
        }
    }
    </style>

    <!-- ================================================================= -->
    <!-- 1. TAMPILAN SCREEN INTERAKTIF (DISEMBUNYIKAN OTOMATIS SAAT CETAK) -->
    <!-- ================================================================= -->
    <div class="screen-ui no-print">
        <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
            <div>
                <h1 style="font-family:var(--font-heading); margin:0;">Perhitungan Fee Sharing Dokter Gigi</h1>
                <p class="text-muted" style="margin:0;">Berdasarkan omset tindakan medis yang tagihannya telah berstatus lunas.</p>
            </div>
            <div class="d-flex gap-2">
                <a href="<?= base_url('admin/fee_sharing.php?periode=' . $periode . '&export=csv') ?>" class="btn btn-secondary btn-sm">
                    <i class="bx bx-download"></i> Export Data CSV
                </a>
                <button type="button" class="btn btn-primary btn-sm" onclick="cetakRekapLaporan()">
                    <i class="bx bx-printer"></i> Cetak Rekap Fee (PDF)
                </button>
            </div>
        </div>

        <!-- Filter Periode Bulan -->
        <div class="card p-3 mb-4" style="background:var(--surface);">
            <form method="GET" class="d-flex align-items-center gap-2 flex-wrap">
                <label class="form-label font-bold mb-0">Pilih Periode Bulan:</label>
                <input type="month" name="periode" class="form-control" style="max-width:200px;" value="<?= e($periode) ?>" onchange="this.form.submit()">
                <button type="submit" class="btn btn-secondary btn-sm">Tampilkan</button>
            </form>
        </div>

        <!-- Summary Box -->
        <div class="row g-4 mb-4">
            <div class="col-12 col-md-6">
                <div class="card p-4" style="background:var(--surface); border-left:5px solid var(--primary-teal);">
                    <div style="font-size:var(--text-xs); color:var(--text-muted); font-weight:700;">TOTAL OMSET TINDAKAN DOKTER (LUNAS)</div>
                    <div style="font-size:var(--text-3xl); font-weight:800; font-family:var(--font-heading); color:var(--primary-teal);">
                        <?= rupiah($grand_omset) ?>
                    </div>
                    <div class="text-muted" style="font-size:12px;">Periode <?= tanggal_indo($periode . '-01') ?></div>
                </div>
            </div>
            <div class="col-12 col-md-6">
                <div class="card p-4" style="background:var(--surface); border-left:5px solid var(--accent-orange);">
                    <div style="font-size:var(--text-xs); color:var(--text-muted); font-weight:700;">TOTAL ALOKASI FEE DOKTER</div>
                    <div style="font-size:var(--text-3xl); font-weight:800; font-family:var(--font-heading); color:var(--accent-orange);">
                        <?= rupiah($grand_fee) ?>
                    </div>
                    <div class="text-muted" style="font-size:12px;">Bagi hasil ke seluruh dokter gigi</div>
                </div>
            </div>
        </div>

        <!-- Tabel Rekap Fee per Dokter -->
        <div class="card p-0 mb-4" style="background:var(--surface); overflow:hidden;">
            <div class="table-responsive">
                <table class="table mb-0">
                    <thead>
                        <tr>
                            <th>Dokter Gigi</th>
                            <th>Spesialisasi & STR</th>
                            <th class="text-center">Pasien (Lunas / Total)</th>
                            <th class="text-end">Omset Tindakan</th>
                            <th class="text-center">Bagi Hasil (%)</th>
                            <th class="text-end">Nominal Fee Dokter</th>
                            <th class="text-center" style="width:270px;">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($rekap_fee)): ?>
                            <tr>
                                <td colspan="7" class="text-center py-5 text-muted">Belum ada data dokter atau transaksi medis.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($rekap_fee as $rf): 
                                $nominal_hitung = (float)$rf['nominal_fee'];
                                $sudah_kunci = !empty($rf['id_fee']);
                                $selisih_kunci = $sudah_kunci && abs((float)$rf['nominal_tersimpan'] - $nominal_hitung) >= 1;
                                $locked_time_label = !empty($rf['locked_at']) ? date('d/m H:i', strtotime($rf['locked_at'])) : '';
                            ?>
                                <tr>
                                    <td>
                                        <strong><?= e($rf['nama_lengkap']) ?></strong>
                                    </td>
                                    <td>
                                        <div><?= e(format_spesialisasi_dokter($rf['spesialisasi'])) ?></div>
                                        <div class="text-muted" style="font-size:11px;">STR: <?= e($rf['no_str'] ?: '-') ?></div>
                                    </td>
                                    <td class="text-center font-bold">
                                        <span class="badge badge-success"><?= (int)$rf['jumlah_pasien'] ?> Lunas</span>
                                        <span class="badge badge-secondary"><?= (int)$rf['total_ditangani'] ?> Ditangani</span>
                                        <?php if ((int)$rf['pasien_belum_lunas'] > 0): ?>
                                            <div style="font-size:10.5px; color:#B45309; margin-top:2px;">
                                                <?= (int)$rf['pasien_belum_lunas'] ?> blm bayar
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end font-bold">
                                        <?= rupiah($rf['omset_tindakan']) ?>
                                        <?php if ((float)$rf['omset_pending'] > 0): ?>
                                            <div style="font-size:10.5px; color:var(--text-muted); font-weight:normal;">
                                                + <?= rupiah($rf['omset_pending']) ?> pending
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <span class="badge badge-mint"><?= number_format($rf['persen_fee'], 1) ?> %</span>
                                    </td>
                                    <td class="text-end font-bold" style="font-size:var(--text-base); color:var(--primary-teal);">
                                        <?= rupiah($nominal_hitung) ?>
                                        <?php if ($sudah_kunci): ?>
                                            <div style="font-size:10.5px; color:<?= $selisih_kunci ? '#B45309' : 'var(--success)' ?>; font-weight:600; margin-top:2px;">
                                                <i class="bx bx-check-double"></i> Terkunci: <?= rupiah($rf['nominal_tersimpan']) ?>
                                                <?php if ($selisih_kunci): ?>
                                                    <span>(Perlu Update)</span>
                                                <?php elseif ($locked_time_label): ?>
                                                    <span class="text-muted" style="font-weight:400;">&bull; <?= e($locked_time_label) ?></span>
                                                <?php endif; ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <div class="d-flex justify-content-center gap-1 flex-wrap" style="white-space:nowrap;">
                                            <button type="button" class="btn btn-ghost btn-sm text-info" onclick="bukaModalRincian(<?= (int)$rf['id_dokter'] ?>)" title="Lihat Rincian Pasien Lunas &amp; Belum Bayar">
                                                <i class="bx bx-list-ul" style="font-size:17px;"></i> Rincian
                                            </button>
                                            <button type="button" class="btn btn-ghost btn-sm text-primary" onclick="bukaModalKunci(<?= (int)$rf['id_dokter'] ?>)" title="Kunci / Perbarui Nominal Fee ke Pembukuan">
                                                <i class="bx <?= $sudah_kunci ? 'bx-refresh' : 'bx-lock-alt' ?>" style="font-size:17px;"></i> <?= $sudah_kunci ? 'Update' : 'Kunci' ?>
                                            </button>
                                            <button type="button" class="btn btn-ghost btn-sm text-warning" onclick="bukaModalSlip(<?= (int)$rf['id_dokter'] ?>)" title="Lihat &amp; Cetak Slip Jasa Medis">
                                                <i class="bx bx-printer" style="font-size:17px;"></i> Slip
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Panel Catatan Selisih / Komplain dari Dokter -->
        <div class="card p-4 mb-4" style="background:var(--surface);">
            <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                <div>
                    <h3 style="font-family:var(--font-heading); font-size:var(--text-lg); margin:0;">
                        <i class="bx bx-message-square-error text-warning"></i> Komplain / Catatan Selisih Fee Dokter
                    </h3>
                    <div class="text-muted" style="font-size:12px;">Laporan transparansi dari portal dokter jika ada pasien yang belum sesuai.</div>
                </div>
                <span class="badge badge-secondary"><?= count($komplains) ?> Catatan</span>
            </div>

            <?php if (empty($komplains)): ?>
                <p class="text-muted mb-0" style="font-size:13px;">Tidak ada laporan selisih fee dari dokter pada periode ini.</p>
            <?php else: ?>
                <div style="display:flex; flex-direction:column; gap:12px;">
                    <?php foreach ($komplains as $k): ?>
                        <div class="p-3 rounded" style="border:1px solid var(--border-color); background:var(--surface-subtle);">
                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-1">
                                <div>
                                    <strong><?= e($k['nama_dokter']) ?></strong>
                                    <span class="badge badge-secondary" style="font-size:11px;">Periode <?= e($k['periode_bulan']) ?></span>
                                    <?php if (!empty($k['nama_pasien'])): ?>
                                        <span class="badge badge-info" style="font-size:11px;">Pasien: <?= e($k['nama_pasien']) ?> (<?= tanggal_indo($k['tanggal_periksa']) ?>)</span>
                                    <?php endif; ?>
                                </div>
                                <span class="badge <?= $k['status'] === 'ditanggapi' ? 'badge-success' : 'badge-warning' ?>">
                                    <?= $k['status'] === 'ditanggapi' ? 'Sudah Ditanggapi' : 'Perlu Ditinjau' ?>
                                </span>
                            </div>
                            <div style="font-size:13.5px; margin:6px 0;"><?= nl2br(e($k['pesan'])) ?></div>
                            <?php if (!empty($k['balasan_admin'])): ?>
                                <div class="p-2 rounded mb-2" style="background:rgba(43,181,160,0.08); border-left:3px solid var(--primary-teal); font-size:12.5px;">
                                    <strong>Balasan Admin:</strong> <?= nl2br(e($k['balasan_admin'])) ?>
                                </div>
                            <?php endif; ?>
                            <form method="POST" action="<?= base_url('admin/fee_sharing.php?periode=' . urlencode($periode)) ?>" class="d-flex gap-2 align-items-center mt-2 flex-wrap">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="tanggapi_komplain">
                                <input type="hidden" name="periode" value="<?= e($periode) ?>">
                                <input type="hidden" name="id_komplain" value="<?= (int)$k['id_komplain'] ?>">
                                <input type="text" name="balasan_admin" class="form-control form-control-sm" style="flex:1; min-width:220px;" placeholder="Tulis tanggapan/penjelasan admin..." value="<?= e($k['balasan_admin'] ?? '') ?>" required>
                                <button type="submit" class="btn btn-primary btn-sm">
                                    <i class="bx bx-send"></i> <?= $k['status'] === 'ditanggapi' ? 'Perbarui Tanggapan' : 'Kirim Tanggapan' ?>
                                </button>
                            </form>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- ================================================================= -->
    <!-- 2. LEMBAR DOKUMEN CETAK RESMI: REKAPITULASI FEE SHARING (A4 FORMAL)-->
    <!-- ================================================================= -->
    <div id="print-rekap-area" class="print-document-sheet print-active">
        <!-- Kop Surat Resmi -->
        <div class="print-kop-surat">
            <div class="print-kop-brand">
                <div style="width:48px; height:48px; border-radius:50%; background:var(--primary-teal); color:#fff; display:flex; align-items:center; justify-content:center; font-size:24px;">
                    <i class="bx bxs-institution"></i>
                </div>
                <div class="print-kop-info">
                    <h1><?= e($klinik['nama_klinik'] ?? 'DENTARA DENTAL CARE & CLINIC') ?></h1>
                    <div class="tagline">SISTEM INFORMASI MANAJEMEN PELAYANAN KESEHATAN GIGI TERPADU</div>
                    <p><?= e($klinik['alamat'] ?? 'Jl. Ir. H. Juanda No. 128, Dago, Bandung, Jawa Barat 40135') ?></p>
                    <p>Telp: <?= e($klinik['telepon'] ?? '022-87654321') ?> &bull; WhatsApp: <?= e($klinik['whatsapp'] ?? '0812-3456-7890') ?> &bull; Email: <?= e($klinik['email'] ?? 'info@dentara.id') ?></p>
                </div>
            </div>
            <div class="print-kop-badge">
                <div class="doc-title-badge">BERKAS RESMI KEUANGAN</div>
                <div class="doc-meta">No: <strong>FS/<?= date('Ym', strtotime($periode . '-01')) ?>/DNT</strong></div>
                <div class="doc-meta">Tanggal: <?= tanggal_indo(date('Y-m-d'), true) ?></div>
            </div>
        </div>

        <!-- Judul Laporan -->
        <div class="print-report-title">
            <h2>LAPORAN REKAPITULASI FEE SHARING DOKTER GIGI</h2>
            <div class="sub-periode">Periode Pembukuan: <?= tanggal_indo($periode . '-01') ?></div>
        </div>

        <!-- Ringkasan Eksekutif Finansial -->
        <div class="print-metrics-summary">
            <div class="print-metric-card">
                <div class="metric-label">Jumlah Dokter Praktik</div>
                <div class="metric-val"><?= count($rekap_fee) ?> Dokter</div>
            </div>
            <div class="print-metric-card">
                <div class="metric-label">Total Omset Tindakan (Lunas)</div>
                <div class="metric-val" style="color:#0284C7;"><?= rupiah($grand_omset) ?></div>
            </div>
            <div class="print-metric-card">
                <div class="metric-label">Total Alokasi Jasa Medis Dokter</div>
                <div class="metric-val" style="color:#0D9488;"><?= rupiah($grand_fee) ?></div>
            </div>
        </div>

        <!-- Tabel Rincian Rekap Formal -->
        <table class="table-formal-print">
            <thead>
                <tr>
                    <th style="width:28px;" class="text-center">No</th>
                    <th>Nama Dokter Gigi</th>
                    <th>Spesialisasi & No. STR</th>
                    <th class="text-center" style="width:65px;">Pasien</th>
                    <th class="text-end" style="width:130px;">Omset Tindakan</th>
                    <th class="text-center" style="width:65px;">Bagi Hasil</th>
                    <th class="text-end" style="width:135px;">Nominal Fee</th>
                    <th class="text-center" style="width:75px;">Status</th>
                </tr>
            </thead>
            <tbody>
                <?php 
                $no = 1;
                foreach ($rekap_fee as $rf): 
                    $nominal_hitung = ($rf['omset_tindakan'] * $rf['persen_fee']) / 100;
                    $sudah_kunci = !empty($rf['id_fee']);
                ?>
                <tr>
                    <td class="text-center"><?= $no++ ?></td>
                    <td><strong><?= e(format_nama_dokter($rf['nama_lengkap'])) ?></strong></td>
                    <td>
                        <div><?= e(format_spesialisasi_dokter($rf['spesialisasi'])) ?></div>
                        <div style="font-size:7.5pt; color:#64748B;">STR: <?= e($rf['no_str'] ?: '-') ?></div>
                    </td>
                    <td class="text-center font-bold"><?= (int)$rf['jumlah_pasien'] ?></td>
                    <td class="text-end"><?= rupiah($rf['omset_tindakan']) ?></td>
                    <td class="text-center"><?= number_format($rf['persen_fee'], 1) ?> %</td>
                    <td class="text-end font-bold" style="color:#0F172A;"><?= rupiah($nominal_hitung) ?></td>
                    <td class="text-center">
                        <span style="font-size:7.5pt; padding:2px 6px; border-radius:4px; font-weight:700; background:<?= $sudah_kunci ? '#DCFCE7; color:#166534;' : '#FEF3C7; color:#92400E;' ?>">
                            <?= $sudah_kunci ? 'Terkunci' : 'Draft' ?>
                        </span>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr>
                    <th colspan="3" class="text-center">TOTAL KESELURUHAN</th>
                    <th class="text-center"><?= $grand_pasien ?> Pasien</th>
                    <th class="text-end"><?= rupiah($grand_omset) ?></th>
                    <th class="text-center">-</th>
                    <th class="text-end" style="color:#0F172A; font-size:9pt;"><?= rupiah($grand_fee) ?></th>
                    <th class="text-center">-</th>
                </tr>
            </tfoot>
        </table>

        <!-- Catatan Legalitas -->
        <div class="print-legal-note">
            Catatan: Rekapitulasi ini dihasilkan secara otomatis oleh Sistem Informasi Klinik Gigi DENTARA berdasarkan tindakan pelayanan medis yang telah diverifikasi dan tagihannya berstatus LUNAS pada periode terkait.
        </div>

        <!-- 3 Kolom Tanda Tangan Resmi -->
        <div class="print-sign-area">
            <div class="print-sign-box">
                <div>Dibuat Oleh,</div>
                <div class="print-sign-role">Bagian Keuangan & Kasir</div>
                <div class="print-sign-space"></div>
                <div class="print-sign-name">Cindy Claudia, S.Ak</div>
                <div class="print-sign-role">Staff Keuangan Klinik</div>
            </div>

            <div class="print-sign-box">
                <div>Diperiksa Oleh,</div>
                <div class="print-sign-role">Manajer Operasional</div>
                <div class="print-sign-space"></div>
                <div class="print-sign-name">Nabila Putri, S.Farm</div>
                <div class="print-sign-role">Penanggung Jawab Operasional</div>
            </div>

            <div class="print-sign-box">
                <div>Disetujui Oleh,</div>
                <div class="print-sign-role">Direktur / Owner Klinik</div>
                <div class="print-sign-space"></div>
                <div class="print-sign-name">drg. Hendra Pratama, Sp.Ort</div>
                <div class="print-sign-role">SIP: 503/SIP.D/2020/001</div>
            </div>
        </div>
    </div>

    <!-- ================================================================= -->
    <!-- 3. MODAL & DOKUMEN CETAK SLIP FEE INDIVIDUAL DOKTER              -->
    <!-- ================================================================= -->
    <div id="modal-slip" class="modal-backdrop no-print" onclick="if(event.target===this) tutupModalSlip()" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.6); z-index:9999; align-items:center; justify-content:center; backdrop-filter:blur(3px);">
        <div class="card p-4" style="max-width:560px; width:92%; max-height:90vh; overflow-y:auto; background:var(--surface); border-radius:12px; box-shadow:0 20px 25px -5px rgba(0,0,0,0.1);" id="modal-slip-card">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h4 style="margin:0; font-family:var(--font-heading); color:var(--primary-teal);">
                    <i class="bx bx-receipt"></i> Slip Jasa Medis Dokter
                </h4>
                <button type="button" class="btn btn-ghost btn-sm" onclick="tutupModalSlip()" style="font-size:20px;">&times;</button>
            </div>

            <!-- Preview Slip di Modal -->
            <div class="border-top border-bottom py-3 mb-3" style="font-size:var(--text-sm);">
                <div class="d-flex justify-content-between mb-2">
                    <span class="text-muted">Nama Dokter Gigi:</span>
                    <strong id="slip-nama">-</strong>
                </div>
                <div class="d-flex justify-content-between mb-2">
                    <span class="text-muted">Spesialisasi:</span>
                    <span id="slip-spesialis">-</span>
                </div>
                <div class="d-flex justify-content-between mb-2">
                    <span class="text-muted">Nomor STR:</span>
                    <span id="slip-str">-</span>
                </div>
                <div class="d-flex justify-content-between mb-2">
                    <span class="text-muted">Periode Pembukuan:</span>
                    <strong id="slip-periode">-</strong>
                </div>
                <div class="d-flex justify-content-between mb-2">
                    <span class="text-muted">Status Pembukuan:</span>
                    <span id="slip-status-kunci">-</span>
                </div>
                <div class="d-flex justify-content-between mb-2">
                    <span class="text-muted">Pasien Lunas / Total Ditangani:</span>
                    <span id="slip-pasien">-</span>
                </div>
                <div class="d-flex justify-content-between mb-2">
                    <span class="text-muted">Total Omset Tindakan (Lunas):</span>
                    <strong id="slip-omset">-</strong>
                </div>
                <div class="d-flex justify-content-between mb-2" id="slip-pending-row" style="display:none;">
                    <span class="text-muted">Omset Pending (Belum Bayar):</span>
                    <span style="color:#B45309; font-weight:600;" id="slip-pending">-</span>
                </div>
                <div class="d-flex justify-content-between mb-2">
                    <span class="text-muted">Porsi Bagi Hasil Dokter:</span>
                    <span class="badge badge-mint" id="slip-persen">-</span>
                </div>
                <div class="d-flex justify-content-between border-top pt-2 mt-2 font-bold" style="font-size:16px;">
                    <span>TOTAL JASA MEDIS DITERIMA:</span>
                    <span class="text-primary" id="slip-nominal">-</span>
                </div>
            </div>

            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                <button type="button" class="btn btn-ghost btn-sm text-info" onclick="bukaRincianDariSlip()">
                    <i class="bx bx-list-ul"></i> Lihat Rincian Pasien
                </button>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-secondary btn-sm" onclick="tutupModalSlip()">Tutup</button>
                    <button type="button" class="btn btn-primary btn-sm" onclick="cetakSlipIndividual()">
                        <i class="bx bx-printer"></i> Cetak Dokumen Slip (PDF)
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Lembar Cetak Slip Individual (Khusus Print) -->
    <div id="print-slip-sheet" class="print-document-sheet">
        <div class="print-kop-surat">
            <div class="print-kop-brand">
                <div style="width:48px; height:48px; border-radius:50%; background:var(--primary-teal); color:#fff; display:flex; align-items:center; justify-content:center; font-size:24px;">
                    <i class="bx bxs-institution"></i>
                </div>
                <div class="print-kop-info">
                    <h1><?= e($klinik['nama_klinik'] ?? 'DENTARA DENTAL CARE & CLINIC') ?></h1>
                    <div class="tagline">SISTEM INFORMASI MANAJEMEN PELAYANAN KESEHATAN GIGI TERPADU</div>
                    <p><?= e($klinik['alamat'] ?? 'Jl. Ir. H. Juanda No. 128, Dago, Bandung, Jawa Barat 40135') ?></p>
                    <p>Telp: <?= e($klinik['telepon'] ?? '022-87654321') ?> &bull; Email: <?= e($klinik['email'] ?? 'info@dentara.id') ?></p>
                </div>
            </div>
            <div class="print-kop-badge">
                <div class="doc-title-badge">SLIP RESMI JASA MEDIS</div>
                <div class="doc-meta">Tanggal: <?= tanggal_indo(date('Y-m-d'), true) ?></div>
            </div>
        </div>

        <div class="print-report-title" style="margin-bottom:16px;">
            <h2>SLIP PENGHASILAN JASA MEDIS DOKTER GIGI</h2>
            <div class="sub-periode" id="print-slip-periode-title">-</div>
        </div>

        <table class="table-formal-print" style="margin-bottom:16px;">
            <tbody>
                <tr>
                    <td style="width:210px; background:#F8FAFC;"><strong>Nama Dokter Gigi</strong></td>
                    <td id="print-slip-nama"><strong>-</strong></td>
                </tr>
                <tr>
                    <td style="background:#F8FAFC;"><strong>Spesialisasi &amp; STR</strong></td>
                    <td id="print-slip-spesialis">-</td>
                </tr>
                <tr>
                    <td style="background:#F8FAFC;"><strong>Periode Pelayanan</strong></td>
                    <td id="print-slip-periode">-</td>
                </tr>
                <tr>
                    <td style="background:#F8FAFC;"><strong>Total Pasien Lunas / Ditangani</strong></td>
                    <td id="print-slip-pasien">-</td>
                </tr>
                <tr>
                    <td style="background:#F8FAFC;"><strong>Total Omset Tindakan (Lunas)</strong></td>
                    <td id="print-slip-omset" class="font-bold">-</td>
                </tr>
                <tr>
                    <td style="background:#F8FAFC;"><strong>Persentase Pembagian Fee</strong></td>
                    <td id="print-slip-persen">-</td>
                </tr>
                <tr style="background:#F0FDFA;">
                    <td style="background:#CCFBF1;"><strong>TOTAL JASA MEDIS DITERIMA</strong></td>
                    <td id="print-slip-nominal" style="font-size:12pt; font-weight:800; color:#0F766E;">-</td>
                </tr>
            </tbody>
        </table>

        <!-- Rincian Pasien Lunas pada Slip Cetak -->
        <div id="print-slip-rincian-wrap" style="margin-bottom:16px;"></div>

        <div class="print-legal-note" style="margin-bottom:32px;">
            Bukti pembayaran jasa medis dokter ini sah dan telah diverifikasi oleh bagian akuntansi &amp; keuangan klinik DENTARA berdasarkan data rekam medis dan pembayaran lunas yang terverifikasi.
        </div>

        <div class="print-sign-area">
            <div class="print-sign-box" style="width:220px;">
                <div>Dikeluarkan Oleh,</div>
                <div class="print-sign-role">Bagian Keuangan Klinik</div>
                <div class="print-sign-space" style="height:70px;"></div>
                <div class="print-sign-name">Cindy Claudia, S.Ak</div>
                <div class="print-sign-role">Finance &amp; Accounting Staff</div>
            </div>

            <div class="print-sign-box" style="width:220px;">
                <div>Diterima Oleh,</div>
                <div class="print-sign-role">Dokter Gigi Bersangkutan</div>
                <div class="print-sign-space" style="height:70px;"></div>
                <div class="print-sign-name" id="print-slip-sign-doctor">-</div>
                <div class="print-sign-role">Dokter Gigi / Spesialis</div>
            </div>
        </div>
    </div>

    <!-- ================================================================= -->
    <!-- 4. MODAL RINCIAN PASIEN PER DOKTER (LUNAS & BELUM BAYAR)         -->
    <!-- ================================================================= -->
    <div id="modal-rincian-pasien" class="modal-backdrop no-print" onclick="if(event.target===this) tutupModalRincian()" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.65); z-index:9999; align-items:center; justify-content:center; backdrop-filter:blur(3px);">
        <div class="card p-4" style="max-width:980px; width:95%; max-height:88vh; overflow-y:auto; background:var(--surface); border-radius:12px;">
            <div class="d-flex justify-content-between align-items-center mb-3 border-bottom pb-2">
                <div>
                    <h4 style="margin:0; font-family:var(--font-heading); color:var(--primary-teal);" id="rincian-modal-title">Rincian Pasien Dokter</h4>
                    <div class="text-muted" style="font-size:12px;" id="rincian-modal-subtitle"></div>
                </div>
                <button type="button" class="btn btn-ghost btn-sm" onclick="tutupModalRincian()" style="font-size:20px;">&times;</button>
            </div>
            <div id="rincian-modal-body"></div>
            <div class="d-flex justify-content-end gap-2 mt-3">
                <button type="button" class="btn btn-secondary btn-sm" onclick="tutupModalRincian()">Tutup</button>
            </div>
        </div>
    </div>

    <!-- ================================================================= -->
    <!-- 5. MODAL KUNCI / UPDATE FEE DOKTER                               -->
    <!-- ================================================================= -->
    <div id="modal-kunci-fee" class="modal-backdrop no-print" onclick="if(event.target===this) tutupModalKunci()" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.65); z-index:9999; align-items:center; justify-content:center; backdrop-filter:blur(3px);">
        <div class="card p-4" style="max-width:540px; width:92%; background:var(--surface); border-radius:12px; box-shadow:0 20px 25px -5px rgba(0,0,0,0.15);">
            <div class="d-flex justify-content-between align-items-center mb-3 border-bottom pb-2">
                <h4 style="margin:0; font-family:var(--font-heading); color:var(--primary-teal);" id="kunci-modal-title">
                    <i class="bx bx-lock-alt"></i> Kunci / Update Fee Dokter
                </h4>
                <button type="button" class="btn btn-ghost btn-sm" onclick="tutupModalKunci()" style="font-size:20px;">&times;</button>
            </div>

            <form method="POST" action="<?= base_url('admin/fee_sharing.php?periode=' . urlencode($periode)) ?>" id="form-kunci-fee">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="kunci_fee">
                <input type="hidden" name="periode" value="<?= e($periode) ?>">
                <input type="hidden" name="id_dokter" id="kunci-id-dokter" value="">

                <div class="p-3 rounded mb-3" style="background:var(--surface-subtle); border:1px solid var(--border-color); font-size:13px;">
                    <div class="d-flex justify-content-between mb-1">
                        <span class="text-muted">Dokter Gigi:</span>
                        <strong id="kunci-nama-dokter">-</strong>
                    </div>
                    <div class="d-flex justify-content-between mb-1">
                        <span class="text-muted">Periode:</span>
                        <strong><?= e(tanggal_indo($periode . '-01')) ?> (<?= e($periode) ?>)</strong>
                    </div>
                    <div class="d-flex justify-content-between mb-1">
                        <span class="text-muted">Pasien Lunas / Belum Bayar:</span>
                        <span id="kunci-pasien-info">-</span>
                    </div>
                    <div class="d-flex justify-content-between mb-1">
                        <span class="text-muted">Omset Tindakan (Lunas):</span>
                        <strong id="kunci-omset">-</strong>
                    </div>
                    <div class="d-flex justify-content-between" id="kunci-prev-row" style="display:none; border-top:1px dashed var(--border-color); padding-top:6px; margin-top:6px;">
                        <span class="text-muted">Terkunci Sebelumnya:</span>
                        <strong id="kunci-prev-val" style="color:#B45309;">-</strong>
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label font-bold" style="font-size:13px;">Persentase Bagi Hasil Dokter (%)</label>
                    <div class="d-flex align-items-center gap-2">
                        <input type="number" name="persen_fee" id="kunci-persen-input" class="form-control" step="0.5" min="0" max="100" required oninput="hitungPreviewKunci()" style="max-width:130px;">
                        <span class="font-bold text-muted">%</span>
                        <div style="margin-left:auto; text-align:right;">
                            <div style="font-size:11px; color:var(--text-muted);">Nominal Fee Baru</div>
                            <div style="font-size:18px; font-weight:800; color:var(--primary-teal);" id="kunci-nominal-preview">Rp 0</div>
                        </div>
                    </div>
                    <label class="d-flex align-items-center gap-2 mt-2 mb-0" style="font-size:12px; color:var(--text-muted); cursor:pointer;">
                        <input type="checkbox" name="update_master_persen" id="kunci-update-master" value="1">
                        <span>Simpan juga sebagai persentase default di profil dokter ini</span>
                    </label>
                </div>

                <div class="alert alert-info p-2 mb-3" style="font-size:12px;">
                    <i class="bx bx-info-circle"></i> Hanya tindakan dari pasien berstatus <strong>Lunas</strong> yang dihitung masuk pembukuan fee. Pasien yang belum bayar akan otomatis masuk saat Anda klik <strong>Update</strong> setelah kasir melunasinya.
                </div>

                <div class="d-flex justify-content-end gap-2">
                    <button type="button" class="btn btn-secondary btn-sm" onclick="tutupModalKunci()">Batal</button>
                    <button type="submit" class="btn btn-primary btn-sm" id="kunci-submit-btn">
                        <i class="bx bx-lock-alt"></i> Simpan &amp; Kunci Fee
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- SCRIPT KONTROL MODAL, RINCIAN PASIEN, UPDATE FEE, & CETAK -->
    <script>
    var REKAP_FEE_DATA = <?= json_encode($rekap_fee, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var FEE_PERIODE = <?= json_encode($periode) ?>;
    var FEE_PERIODE_LABEL = <?= json_encode(tanggal_indo($periode . '-01')) ?>;
    var activeDoctorData = null;
    var activeRincianDoc = null;
    var activeRincianFilter = 'semua';
    var activeKunciDoc = null;

    function escHtml(str) {
        return String(str ?? '').replace(/[&<>"']/g, s => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[s]));
    }

    function formatRupiah(val) {
        return 'Rp ' + Math.round(Number(val) || 0).toLocaleString('id-ID');
    }

    function formatTanggalRingkas(isoDate) {
        if (!isoDate) return '-';
        const parts = String(isoDate).split('-');
        if (parts.length !== 3) return isoDate;
        const bln = ['Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agu','Sep','Okt','Nov','Des'];
        const m = parseInt(parts[1], 10) - 1;
        return `${parseInt(parts[2], 10)} ${bln[m] || parts[1]} ${parts[0]}`;
    }

    function openFeeModal(id) {
        const el = document.getElementById(id);
        if (!el) return;
        el.style.display = 'flex';
        el.classList.add('is-open');
        document.body.style.overflow = 'hidden';
    }

    function closeFeeModal(id) {
        const el = document.getElementById(id);
        if (!el) return;
        el.classList.remove('is-open');
        el.style.display = 'none';
        document.body.style.overflow = '';
    }

    function renderRincianTable(filterMode) {
        activeRincianFilter = filterMode || 'semua';
        const doc = activeRincianDoc;
        if (!doc) return;

        const allItems = doc.detail_pasien || [];
        const lunasItems = allItems.filter(it => !!it.is_lunas);
        const belumItems = allItems.filter(it => !it.is_lunas);

        let items = allItems;
        if (activeRincianFilter === 'lunas') items = lunasItems;
        else if (activeRincianFilter === 'belum') items = belumItems;

        let html = `
            <div class="rincian-summary-grid">
                <div class="rincian-summary-card">
                    <div style="font-size:11px; color:var(--text-muted); font-weight:700; text-transform:uppercase;">Total Ditangani</div>
                    <div style="font-size:20px; font-weight:800;">${doc.total_ditangani} Pasien</div>
                    <div style="font-size:11.5px; color:var(--text-muted);">Bagi hasil ${Number(doc.persen_fee).toFixed(1)}%</div>
                </div>
                <div class="rincian-summary-card" style="border-left:4px solid var(--success);">
                    <div style="font-size:11px; color:var(--text-muted); font-weight:700; text-transform:uppercase;">Sudah Bayar (Lunas)</div>
                    <div style="font-size:20px; font-weight:800; color:var(--success);">${doc.jumlah_pasien} Pasien</div>
                    <div style="font-size:11.5px; color:var(--text-main);">Omset ${formatRupiah(doc.omset_tindakan)} &bull; Fee <strong class="text-primary">${formatRupiah(doc.nominal_fee)}</strong></div>
                </div>
                <div class="rincian-summary-card" style="border-left:4px solid #F59E0B;">
                    <div style="font-size:11px; color:var(--text-muted); font-weight:700; text-transform:uppercase;">Belum Bayar (Pending)</div>
                    <div style="font-size:20px; font-weight:800; color:#B45309;">${doc.pasien_belum_lunas} Pasien</div>
                    <div style="font-size:11.5px; color:var(--text-main);">Omset ${formatRupiah(doc.omset_pending)} &bull; Potensi <strong>${formatRupiah(doc.nominal_fee_pending)}</strong></div>
                </div>
            </div>

            <div class="rincian-filter-tabs">
                <button type="button" class="rincian-tab-btn ${activeRincianFilter === 'semua' ? 'is-active' : ''}" onclick="renderRincianTable('semua')">
                    Semua Pasien (${allItems.length})
                </button>
                <button type="button" class="rincian-tab-btn ${activeRincianFilter === 'lunas' ? 'is-active' : ''}" onclick="renderRincianTable('lunas')">
                    Sudah Bayar / Lunas (${lunasItems.length})
                </button>
                <button type="button" class="rincian-tab-btn ${activeRincianFilter === 'belum' ? 'is-active' : ''}" onclick="renderRincianTable('belum')">
                    Belum Bayar (${belumItems.length})
                </button>
            </div>
        `;

        if (!items.length) {
            html += `<div class="text-center py-4 text-muted" style="border:1px dashed var(--border-color); border-radius:10px;">Tidak ada data pasien pada kategori ini untuk periode ${escHtml(FEE_PERIODE)}.</div>`;
        } else {
            html += `
                <div class="table-responsive">
                    <table class="table table-sm mb-0" style="font-size:13px;">
                        <thead>
                            <tr>
                                <th style="width:105px;">Tanggal</th>
                                <th>Pasien &amp; No. RM</th>
                                <th>Tindakan Medis</th>
                                <th class="text-center">Status Bayar</th>
                                <th class="text-end">Omset Tindakan</th>
                                <th class="text-end">Fee (${Number(doc.persen_fee).toFixed(1)}%)</th>
                            </tr>
                        </thead>
                        <tbody>
            `;
            items.forEach(it => {
                const tindakanList = (it.tindakan_list || []).length
                    ? it.tindakan_list.map(t => `${escHtml(t.nama_layanan)}${t.nomor_gigi ? ' (#' + escHtml(t.nomor_gigi) + ')' : ''} &times;${t.jumlah}`).join('<br>')
                    : '<span class="text-muted">Konsultasi saja (Tanpa tindakan)</span>';
                const statusBadge = it.is_lunas
                    ? `<span class="badge badge-success">Sudah Bayar (Lunas)</span>${it.no_kuitansi ? '<div style="font-size:10.5px;" class="text-muted mt-1">' + escHtml(it.no_kuitansi) + '</div>' : ''}`
                    : (it.status_tagihan === 'belum_bayar'
                        ? '<span class="badge badge-warning">Belum Bayar</span><div style="font-size:10.5px; color:#B45309; margin-top:2px;">Menunggu kasir</div>'
                        : '<span class="badge badge-secondary">Tanpa Tagihan</span>');
                const feeColor = it.masuk_fee ? 'var(--primary-teal)' : (it.nominal_fee > 0 && !it.is_lunas ? '#B45309' : 'var(--text-muted)');
                const feeSub = (!it.is_lunas && it.nominal_fee > 0) ? '<div style="font-size:10px; color:#B45309;">(Pending)</div>' : '';
                html += `
                    <tr style="${!it.is_lunas ? 'background:rgba(245,158,11,0.05);' : ''}">
                        <td style="white-space:nowrap;">${escHtml(formatTanggalRingkas(it.tanggal_periksa))}</td>
                        <td>
                            <strong>${escHtml(it.nama_pasien)}</strong>
                            <div style="font-size:11px;" class="text-muted">${escHtml(it.no_rm || '-')}${it.kode_booking ? ' &bull; ' + escHtml(it.kode_booking) : ''}</div>
                        </td>
                        <td>${tindakanList}</td>
                        <td class="text-center">${statusBadge}</td>
                        <td class="text-end" style="white-space:nowrap;">${formatRupiah(it.omset_tindakan)}</td>
                        <td class="text-end" style="white-space:nowrap;"><strong style="color:${feeColor};">${formatRupiah(it.nominal_fee)}</strong>${feeSub}</td>
                    </tr>
                `;
            });
            html += `
                        </tbody>
                        <tfoot>
                            <tr style="font-weight:800; background:var(--surface-subtle);">
                                <td colspan="4" class="text-end">TOTAL SUDAH BAYAR / LUNAS (MASUK FEE):</td>
                                <td class="text-end" style="white-space:nowrap;">${formatRupiah(doc.omset_tindakan)}</td>
                                <td class="text-end text-primary" style="white-space:nowrap;">${formatRupiah(doc.nominal_fee)}</td>
                            </tr>
            `;
            if (Number(doc.omset_pending) > 0 || Number(doc.pasien_belum_lunas) > 0) {
                html += `
                            <tr style="font-weight:700; background:rgba(245,158,11,0.08); color:#92400E;">
                                <td colspan="4" class="text-end">TOTAL BELUM BAYAR / PENDING (${doc.pasien_belum_lunas} Pasien):</td>
                                <td class="text-end" style="white-space:nowrap;">${formatRupiah(doc.omset_pending)}</td>
                                <td class="text-end" style="white-space:nowrap;">${formatRupiah(doc.nominal_fee_pending)}</td>
                            </tr>
                `;
            }
            html += `
                        </tfoot>
                    </table>
                </div>
            `;
        }

        document.getElementById('rincian-modal-body').innerHTML = html;
    }

    function bukaModalRincian(idDokter) {
        const doc = REKAP_FEE_DATA.find(d => Number(d.id_dokter) === Number(idDokter));
        if (!doc) return;

        activeRincianDoc = doc;
        document.getElementById('rincian-modal-title').innerText = 'Rincian Pasien — ' + doc.nama_lengkap;
        document.getElementById('rincian-modal-subtitle').innerText =
            `Periode ${FEE_PERIODE_LABEL} (${FEE_PERIODE}) • ${doc.jumlah_pasien} Sudah Bayar & ${doc.pasien_belum_lunas} Belum Bayar • Bagi Hasil ${Number(doc.persen_fee).toFixed(1)}%`;

        renderRincianTable('semua');
        openFeeModal('modal-rincian-pasien');
    }

    function tutupModalRincian() {
        closeFeeModal('modal-rincian-pasien');
    }

    function bukaModalKunci(idDokter) {
        const doc = REKAP_FEE_DATA.find(d => Number(d.id_dokter) === Number(idDokter));
        if (!doc) return;

        activeKunciDoc = doc;
        const sudahKunci = !!doc.id_fee;
        document.getElementById('kunci-modal-title').innerHTML = sudahKunci
            ? '<i class="bx bx-refresh"></i> Update Fee Terkunci Dokter'
            : '<i class="bx bx-lock-alt"></i> Kunci Fee Dokter ke Pembukuan';
        document.getElementById('kunci-id-dokter').value = doc.id_dokter;
        document.getElementById('kunci-nama-dokter').innerText = doc.nama_lengkap;
        document.getElementById('kunci-pasien-info').innerHTML =
            `<span class="badge badge-success">${doc.jumlah_pasien} Lunas</span> <span class="badge badge-warning">${doc.pasien_belum_lunas} Belum Bayar</span>`;
        document.getElementById('kunci-omset').innerText = formatRupiah(doc.omset_tindakan);

        const prevRow = document.getElementById('kunci-prev-row');
        if (sudahKunci) {
            prevRow.style.display = 'flex';
            const tglKunci = doc.locked_at ? ` (${doc.locked_at})` : '';
            document.getElementById('kunci-prev-val').innerText = formatRupiah(doc.nominal_tersimpan) + tglKunci;
        } else {
            prevRow.style.display = 'none';
        }

        const persenInput = document.getElementById('kunci-persen-input');
        persenInput.value = Number(doc.persen_fee || 0).toFixed(1);
        document.getElementById('kunci-update-master').checked = false;
        document.getElementById('kunci-submit-btn').innerHTML = sudahKunci
            ? '<i class="bx bx-check-double"></i> Perbarui Fee Terkunci'
            : '<i class="bx bx-lock-alt"></i> Simpan &amp; Kunci Fee';

        hitungPreviewKunci();
        openFeeModal('modal-kunci-fee');
    }

    function hitungPreviewKunci() {
        if (!activeKunciDoc) return;
        const persen = Math.max(0, Math.min(100, parseFloat(document.getElementById('kunci-persen-input').value || '0') || 0));
        const nominal = (Number(activeKunciDoc.omset_tindakan || 0) * persen) / 100;
        document.getElementById('kunci-nominal-preview').innerText = formatRupiah(nominal);
    }

    function tutupModalKunci() {
        closeFeeModal('modal-kunci-fee');
    }

    function cetakRekapLaporan() {
        const rekapEl = document.getElementById('print-rekap-area');
        const slipEl = document.getElementById('print-slip-sheet');
        if (slipEl) slipEl.classList.remove('print-active');
        if (rekapEl) rekapEl.classList.add('print-active');
        window.print();
    }

    function bukaModalSlip(idDokter) {
        const rf = REKAP_FEE_DATA.find(d => Number(d.id_dokter) === Number(idDokter));
        if (!rf) return;

        const nominal = Number(rf.nominal_fee || 0);
        activeDoctorData = { rf, nominal, periode: FEE_PERIODE };

        const namaDok = /^(drg?\.?|prof\.?)\s+/i.test(rf.nama_lengkap || '') ? rf.nama_lengkap : ('drg. ' + (rf.nama_lengkap || ''));
        const spDok = ['Dokter Gigi', 'Umum', ''].includes(rf.spesialisasi || '') ? 'Dokter Gigi' : ('Spesialis ' + rf.spesialisasi);

        document.getElementById('slip-nama').innerText = namaDok;
        document.getElementById('slip-spesialis').innerText = spDok;
        document.getElementById('slip-str').innerText = rf.no_str ? rf.no_str : '-';
        document.getElementById('slip-periode').innerText = `${FEE_PERIODE_LABEL} (${FEE_PERIODE})`;
        document.getElementById('slip-status-kunci').innerHTML = rf.id_fee
            ? `<span class="badge badge-success">Terkunci (${formatRupiah(rf.nominal_tersimpan)})</span>`
            : '<span class="badge badge-warning">Draft (Belum Dikunci)</span>';
        document.getElementById('slip-pasien').innerText = `${rf.jumlah_pasien} Lunas / ${rf.total_ditangani} Total Ditangani`;
        document.getElementById('slip-omset').innerText = formatRupiah(rf.omset_tindakan);

        const pendingRow = document.getElementById('slip-pending-row');
        if (Number(rf.omset_pending) > 0 || Number(rf.pasien_belum_lunas) > 0) {
            pendingRow.style.display = 'flex';
            document.getElementById('slip-pending').innerText = `${formatRupiah(rf.omset_pending)} (${rf.pasien_belum_lunas} pasien blm bayar)`;
        } else {
            pendingRow.style.display = 'none';
        }

        document.getElementById('slip-persen').innerText = Number(rf.persen_fee).toFixed(1) + ' %';
        document.getElementById('slip-nominal').innerText = formatRupiah(nominal);

        openFeeModal('modal-slip');
    }

    function bukaRincianDariSlip() {
        if (!activeDoctorData) return;
        const idDok = activeDoctorData.rf.id_dokter;
        tutupModalSlip();
        bukaModalRincian(idDok);
    }

    function tutupModalSlip() {
        closeFeeModal('modal-slip');
    }

    function cetakSlipIndividual() {
        if (!activeDoctorData) return;
        const { rf, nominal, periode } = activeDoctorData;

        const namaDok = /^(drg?\.?|prof\.?)\s+/i.test(rf.nama_lengkap || '') ? rf.nama_lengkap : ('drg. ' + (rf.nama_lengkap || ''));
        const spDok = ['Dokter Gigi', 'Umum', ''].includes(rf.spesialisasi || '') ? 'Dokter Gigi' : ('Spesialis ' + rf.spesialisasi);

        document.getElementById('print-slip-periode-title').innerText = `Periode Pembukuan: ${FEE_PERIODE_LABEL} (${periode})`;
        document.getElementById('print-slip-nama').innerText = namaDok;
        document.getElementById('print-slip-spesialis').innerText = spDok + ' (STR: ' + (rf.no_str || '-') + ')';
        document.getElementById('print-slip-periode').innerText = `${FEE_PERIODE_LABEL} (${periode})`;
        document.getElementById('print-slip-pasien').innerText = `${rf.jumlah_pasien} Pasien Lunas (dari ${rf.total_ditangani} Total Ditangani)`;
        document.getElementById('print-slip-omset').innerText = formatRupiah(rf.omset_tindakan);
        document.getElementById('print-slip-persen').innerText = Number(rf.persen_fee).toFixed(1) + ' %';
        document.getElementById('print-slip-nominal').innerText = formatRupiah(nominal);
        document.getElementById('print-slip-sign-doctor').innerText = namaDok;

        // Lampirkan tabel rincian pasien lunas pada dokumen cetak slip
        const lunasItems = (rf.detail_pasien || []).filter(it => !!it.is_lunas);
        const rincianWrap = document.getElementById('print-slip-rincian-wrap');
        if (rincianWrap) {
            if (lunasItems.length > 0) {
                let rowsHtml = lunasItems.map((it, idx) => {
                    const actText = (it.tindakan_list || []).map(t => `${escHtml(t.nama_layanan)} ×${t.jumlah}`).join(', ') || 'Konsultasi';
                    return `
                        <tr>
                            <td class="text-center">${idx + 1}</td>
                            <td>${escHtml(formatTanggalRingkas(it.tanggal_periksa))}</td>
                            <td>${escHtml(it.nama_pasien)} (${escHtml(it.no_rm || '-')})</td>
                            <td>${actText}</td>
                            <td class="text-end">${formatRupiah(it.omset_tindakan)}</td>
                            <td class="text-end font-bold">${formatRupiah(it.nominal_fee)}</td>
                        </tr>
                    `;
                }).join('');
                rincianWrap.innerHTML = `
                    <div style="font-size:8.5pt; font-weight:800; margin-bottom:6px; color:#1E293B;">Rincian Pasien Lunas yang Masuk Perhitungan Fee:</div>
                    <table class="table-formal-print">
                        <thead>
                            <tr>
                                <th class="text-center" style="width:28px;">No</th>
                                <th style="width:75px;">Tanggal</th>
                                <th>Pasien</th>
                                <th>Tindakan</th>
                                <th class="text-end" style="width:95px;">Omset</th>
                                <th class="text-end" style="width:95px;">Fee</th>
                            </tr>
                        </thead>
                        <tbody>${rowsHtml}</tbody>
                    </table>
                `;
            } else {
                rincianWrap.innerHTML = '';
            }
        }

        const rekapEl = document.getElementById('print-rekap-area');
        const slipEl = document.getElementById('print-slip-sheet');
        if (rekapEl) rekapEl.classList.remove('print-active');
        if (slipEl) slipEl.classList.add('print-active');

        const restorePrintMode = () => {
            if (slipEl) slipEl.classList.remove('print-active');
            if (rekapEl) rekapEl.classList.add('print-active');
        };
        window.addEventListener('afterprint', restorePrintMode, { once: true });
        window.print();
        setTimeout(restorePrintMode, 1500);
    }

    // Tutup modal dengan tombol Escape (bersihkan listener saat pindah halaman SPA)
    if (window._dentaraFeeEscHandler) {
        document.removeEventListener('keydown', window._dentaraFeeEscHandler);
    }
    window._dentaraFeeEscHandler = function(e) {
        if (e.key === 'Escape') {
            tutupModalRincian();
            tutupModalSlip();
            tutupModalKunci();
        }
    };
    document.addEventListener('keydown', window._dentaraFeeEscHandler);
    if (window.DENTARA && typeof DENTARA.onLeave === 'function') {
        DENTARA.onLeave(function() {
            if (window._dentaraFeeEscHandler) {
                document.removeEventListener('keydown', window._dentaraFeeEscHandler);
                window._dentaraFeeEscHandler = null;
            }
            document.body.style.overflow = '';
        });
    }
    </script>
    <?php
}, 'fee_sharing');
