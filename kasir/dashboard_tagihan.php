<?php
/**
 * DENTARA - Portal Kasir: Dashboard Tagihan & Pembayaran Pasien
 * File: kasir/dashboard_tagihan.php
 */

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout_staff.php';

require_role(['kasir', 'admin']);

$status_filter = trim($_GET['status'] ?? 'belum_bayar');
$is_riwayat_mode = ($status_filter === 'lunas');
$page_title = $is_riwayat_mode ? 'Riwayat Kuitansi Lunas' : 'Kasir & Tagihan Pasien';
$active_menu = $is_riwayat_mode ? 'riwayat_lunas' : 'dashboard_tagihan';

render_staff_layout($page_title, function() use ($status_filter, $is_riwayat_mode) {
    global $pdo;

    $today = date('Y-m-d');
    $q = trim($_GET['q'] ?? '');
    $metode_filter = trim($_GET['metode'] ?? '');
    $tanggal_req = trim($_GET['tanggal'] ?? $today);
    $show_all_dates = ($tanggal_req === 'all' || $tanggal_req === '');
    $tanggal = (!$show_all_dates && preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal_req)) ? $tanggal_req : ($show_all_dates ? '' : $today);
    $is_today = ($tanggal === $today);
    $page = max(1, (int)($_GET['page'] ?? 1));
    $per_page = in_array((int)($_GET['per_page'] ?? 0), [3, 5, 10, 20]) ? (int)$_GET['per_page'] : 5;

    // Cek shift kasir aktif
    $id_kasir = current_user()['id_pengguna'] ?? 0;
    $stmt_shift = $pdo->prepare("SELECT * FROM shift_kasir WHERE id_kasir = ? AND status = 'buka' ORDER BY id_shift DESC LIMIT 1");
    $stmt_shift->execute([$id_kasir]);
    $shift_aktif = $stmt_shift->fetch();

    $from_where_sql = "
        FROM tagihan t
        LEFT JOIN antrian a ON t.id_antrian = a.id_antrian
        LEFT JOIN reservasi r ON a.id_reservasi = r.id_reservasi
        LEFT JOIN pasien p ON t.id_pasien = p.id_pasien
        LEFT JOIN dokter d ON a.id_dokter = d.id_dokter
        LEFT JOIN pengguna u ON d.id_pengguna = u.id_pengguna
        LEFT JOIN pembayaran pem ON t.id_tagihan = pem.id_tagihan
        LEFT JOIN pengguna u_kas ON pem.id_kasir = u_kas.id_pengguna
        WHERE 1=1
    ";
    $params = [];

    if ($status_filter !== 'semua') {
        $from_where_sql .= " AND t.status = ?";
        $params[] = $status_filter;
    }

    if ($tanggal !== '') {
        $from_where_sql .= " AND DATE(COALESCE(pem.tanggal_bayar, t.created_at)) = ?";
        $params[] = $tanggal;
    }

    if ($is_riwayat_mode && $metode_filter !== '') {
        $from_where_sql .= " AND pem.metode = ?";
        $params[] = $metode_filter;
    }

    if ($q !== '') {
        $from_where_sql .= " AND (p.nama_pasien LIKE ? OR r.nama_tamu LIKE ? OR p.no_rm LIKE ? OR pem.no_kuitansi LIKE ?)";
        $params[] = "%$q%";
        $params[] = "%$q%";
        $params[] = "%$q%";
        $params[] = "%$q%";
    }

    // Hitung total baris & ringkasan seluruh halaman
    $stmt_summary = $pdo->prepare("
        SELECT 
            COUNT(*) as total_rows,
            COALESCE(SUM(COALESCE(pem.jumlah_dibayar, t.total_biaya)), 0) as sum_dibayar,
            COALESCE(SUM(t.ditanggung_asuransi), 0) as sum_asuransi,
            COALESCE(SUM(CASE WHEN LOWER(COALESCE(pem.metode, '')) = 'tunai' THEN COALESCE(pem.jumlah_dibayar, t.total_biaya) ELSE 0 END), 0) as sum_tunai,
            COALESCE(SUM(CASE WHEN LOWER(COALESCE(pem.metode, '')) <> 'tunai' THEN COALESCE(pem.jumlah_dibayar, t.total_biaya) ELSE 0 END), 0) as sum_nontunai
        {$from_where_sql}
    ");
    $stmt_summary->execute($params);
    $summary = $stmt_summary->fetch();
    $total_rows = (int)($summary['total_rows'] ?? 0);
    $total_pages = max(1, (int)ceil($total_rows / $per_page));
    if ($page > $total_pages) {
        $page = $total_pages;
    }
    $offset = ($page - 1) * $per_page;

    // Query Tagihan Terpaginasi
    $sql = "
        SELECT 
            t.*,
            COALESCE(p.nama_pasien, r.nama_tamu) as nama_pasien,
            p.no_rm, p.no_hp,
            a.nomor_antrian, a.kode_antrian, a.nama_ruangan, a.status as status_antrian,
            d.id_dokter, u.nama_lengkap as nama_dokter,
            pem.id_pembayaran, pem.no_kuitansi, pem.metode as metode_bayar, pem.jumlah_dibayar, pem.tanggal_bayar,
            u_kas.nama_lengkap as nama_kasir
        {$from_where_sql}
        ORDER BY CASE t.status WHEN 'belum_bayar' THEN 1 ELSE 2 END, t.id_tagihan DESC
        LIMIT {$per_page} OFFSET {$offset}
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $tagihans = $stmt->fetchAll();

    // Statistik Hari Ini
    $stmt_stat = $pdo->prepare("
        SELECT 
            SUM(CASE WHEN status = 'belum_bayar' THEN 1 ELSE 0 END) as count_belum,
            SUM(CASE WHEN status = 'belum_bayar' THEN total_biaya ELSE 0 END) as total_belum,
            SUM(CASE WHEN status = 'lunas' AND DATE(created_at) = ? THEN 1 ELSE 0 END) as count_lunas_today,
            SUM(CASE WHEN status = 'lunas' AND DATE(created_at) = ? THEN total_biaya ELSE 0 END) as total_lunas_today
        FROM tagihan
    ");
    $stmt_stat->execute([$today, $today]);
    $stat = $stmt_stat->fetch();
    // Ringkasan khusus mode Riwayat Kuitansi Lunas (akurat lintas seluruh halaman)
    $riwayat_total_trx = $total_rows;
    $riwayat_total_dibayar = (float)($summary['sum_dibayar'] ?? 0);
    $riwayat_total_asuransi = (float)($summary['sum_asuransi'] ?? 0);
    $riwayat_tunai = (float)($summary['sum_tunai'] ?? 0);
    $riwayat_nontunai = (float)($summary['sum_nontunai'] ?? 0);
    ?>

    <?php if ($is_riwayat_mode): ?>
        <!-- Banner & Ringkasan Khusus Riwayat Kuitansi Lunas -->
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
            <div>
                <h2 style="font-family:var(--font-heading); margin:0; font-size:var(--text-xl);">
                    <i class="bx bxs-check-shield text-success"></i> Arsip Kuitansi & Transaksi Lunas
                </h2>
                <p class="text-muted" style="margin:0; font-size:var(--text-sm);">
                    Daftar transaksi yang telah selesai dibayar beserta nomor kuitansi resmi dan metode pelunasannya.
                </p>
            </div>
            <span class="badge badge-success" style="font-size:13px; padding:6px 14px;">
                <?= $riwayat_total_trx ?> Kuitansi Ditemukan
            </span>
        </div>

        <div class="row g-4 mb-4">
            <div class="col-12 col-md-6 col-lg-3">
                <div class="card p-3" style="background:var(--surface); border-left: 5px solid var(--success);">
                    <div style="font-size:var(--text-xs); color:var(--text-muted); font-weight:700;">TOTAL KUITANSI LUNAS</div>
                    <div style="font-size:var(--text-2xl); font-weight:800; font-family:var(--font-heading); color:var(--success);">
                        <?= $riwayat_total_trx ?> Kuitansi
                    </div>
                    <div style="font-size:var(--text-xs); color:var(--text-muted);"><?= $tanggal !== '' ? tanggal_indo($tanggal, true) : 'Semua Tanggal' ?></div>
                </div>
            </div>
            <div class="col-12 col-md-6 col-lg-3">
                <div class="card p-3" style="background:var(--surface); border-left: 5px solid var(--primary-teal);">
                    <div style="font-size:var(--text-xs); color:var(--text-muted); font-weight:700;">TOTAL KAS DITERIMA</div>
                    <div style="font-size:var(--text-2xl); font-weight:800; font-family:var(--font-heading); color:var(--primary-teal);">
                        <?= rupiah($riwayat_total_dibayar) ?>
                    </div>
                    <div style="font-size:var(--text-xs); color:var(--text-muted);">Pembayaran langsung pasien</div>
                </div>
            </div>
            <div class="col-12 col-md-6 col-lg-3">
                <div class="card p-3" style="background:var(--surface); border-left: 5px solid var(--accent-blue);">
                    <div style="font-size:var(--text-xs); color:var(--text-muted); font-weight:700;">TUNAI VS NON-TUNAI</div>
                    <div style="font-size:var(--text-base); font-weight:800; font-family:var(--font-heading); margin-top:4px;">
                        Tunai: <?= rupiah($riwayat_tunai) ?>
                    </div>
                    <div style="font-size:var(--text-xs); color:var(--text-muted);">Non-Tunai: <?= rupiah($riwayat_nontunai) ?></div>
                </div>
            </div>
            <div class="col-12 col-md-6 col-lg-3">
                <div class="card p-3" style="background:var(--surface); border-left: 5px solid var(--secondary);">
                    <div style="font-size:var(--text-xs); color:var(--text-muted); font-weight:700;">KLAIM ASURANSI</div>
                    <div style="font-size:var(--text-2xl); font-weight:800; font-family:var(--font-heading); color:var(--secondary);">
                        <?= rupiah($riwayat_total_asuransi) ?>
                    </div>
                    <div style="font-size:var(--text-xs); color:var(--text-muted);">Potongan ditanggung asuransi</div>
                </div>
            </div>
        </div>
    <?php else: ?>
        <!-- Warning jika belum buka shift -->
        <?php if (!$shift_aktif): ?>
            <div class="card p-3 mb-4 alert alert-warning d-flex justify-content-between align-items-center flex-wrap gap-2">
                <div class="d-flex align-items-center gap-3">
                    <i class="bx bxs-error-circle" style="font-size:32px;"></i>
                    <div>
                        <h4 style="margin:0; font-family:var(--font-heading);">Shift Kasir Belum Dibuka!</h4>
                        <p style="margin:0; font-size:var(--text-sm);">Anda belum membuka kas awal shift hari ini. Silakan buka shift kasir terlebih dahulu untuk mencatat transaksi.</p>
                    </div>
                </div>
                <a href="<?= base_url('kasir/rekap_shift.php') ?>" class="btn btn-primary btn-sm">
                    <i class="bx bx-door-open"></i> Buka Shift Sekarang
                </a>
            </div>
        <?php endif; ?>

        <!-- Summary Metrics Tagihan Pasien -->
        <div class="row g-4 mb-4">
            <div class="col-12 col-md-6 col-lg-3">
                <div class="card p-3" style="background:var(--surface); border-left: 5px solid var(--accent-orange);">
                    <div style="font-size:var(--text-xs); color:var(--text-muted); font-weight:700;">BELUM DIBAYAR</div>
                    <div style="font-size:var(--text-2xl); font-weight:800; font-family:var(--font-heading); color:var(--accent-orange);">
                        <?= (int)($stat['count_belum'] ?? 0) ?> Tagihan
                    </div>
                    <div style="font-size:var(--text-xs); color:var(--text-muted);"><?= rupiah($stat['total_belum'] ?? 0) ?></div>
                </div>
            </div>
            <div class="col-12 col-md-6 col-lg-3">
                <div class="card p-3" style="background:var(--surface); border-left: 5px solid var(--success);">
                    <div style="font-size:var(--text-xs); color:var(--text-muted); font-weight:700;">LUNAS HARI INI</div>
                    <div style="font-size:var(--text-2xl); font-weight:800; font-family:var(--font-heading); color:var(--success);">
                        <?= (int)($stat['count_lunas_today'] ?? 0) ?> Transaksi
                    </div>
                    <div style="font-size:var(--text-xs); color:var(--text-muted);"><?= rupiah($stat['total_lunas_today'] ?? 0) ?></div>
                </div>
            </div>
            <div class="col-12 col-md-6 col-lg-3">
                <div class="card p-3" style="background:var(--surface); border-left: 5px solid var(--primary-teal);">
                    <div style="font-size:var(--text-xs); color:var(--text-muted); font-weight:700;">STATUS SHIFT ANDA</div>
                    <div style="font-size:var(--text-xl); font-weight:800; font-family:var(--font-heading); color:var(--primary-teal);">
                        <?= $shift_aktif ? 'Shift Aktif' : 'Shift Tertutup' ?>
                    </div>
                    <div style="font-size:var(--text-xs); color:var(--text-muted);">
                        <?= $shift_aktif ? 'Buka sejak ' . waktu_indo($shift_aktif['waktu_buka']) : '-' ?>
                    </div>
                </div>
            </div>
            <div class="col-12 col-md-6 col-lg-3">
                <div class="card p-3" style="background:var(--surface); border-left: 5px solid var(--accent-blue);">
                    <div style="font-size:var(--text-xs); color:var(--text-muted); font-weight:700;">KAS AWAL SHIFT</div>
                    <div style="font-size:var(--text-2xl); font-weight:800; font-family:var(--font-heading);">
                        <?= $shift_aktif ? rupiah($shift_aktif['kas_awal']) : 'Rp 0' ?>
                    </div>
                    <div style="font-size:var(--text-xs); color:var(--text-muted);">Modal kembalian</div>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <!-- Filter & Search Bar -->
    <div class="card p-3 mb-4" style="background:var(--surface);">
        <form method="GET" class="d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <?php if ($is_riwayat_mode): ?>
                    <input type="hidden" name="status" value="lunas">
                <?php endif; ?>
                <input type="hidden" name="per_page" value="<?= $per_page ?>">
                <input type="text" name="q" class="form-control" style="max-width:250px;" placeholder="Cari nama pasien / RM / No Kuitansi..." value="<?= e($q) ?>">
                <?php if ($is_riwayat_mode): ?>
                    <select name="metode" class="form-select" style="max-width:170px;">
                        <option value="">Semua Metode</option>
                        <option value="tunai" <?= $metode_filter === 'tunai' ? 'selected' : '' ?>>Tunai</option>
                        <option value="qris" <?= $metode_filter === 'qris' ? 'selected' : '' ?>>QRIS</option>
                        <option value="debit" <?= $metode_filter === 'debit' ? 'selected' : '' ?>>Kartu Debit</option>
                        <option value="kartu_kredit" <?= $metode_filter === 'kartu_kredit' ? 'selected' : '' ?>>Kartu Kredit</option>
                        <option value="transfer" <?= $metode_filter === 'transfer' ? 'selected' : '' ?>>Transfer Bank</option>
                    </select>
                <?php else: ?>
                    <select name="status" class="form-select" style="max-width:170px;">
                        <option value="belum_bayar" <?= $status_filter === 'belum_bayar' ? 'selected' : '' ?>>Hanya Belum Bayar</option>
                        <option value="lunas" <?= $status_filter === 'lunas' ? 'selected' : '' ?>>Hanya Lunas</option>
                        <option value="semua" <?= $status_filter === 'semua' ? 'selected' : '' ?>>Semua Status</option>
                    </select>
                <?php endif; ?>
                <input type="date" name="tanggal" class="form-control" style="width:160px;" value="<?= e($tanggal) ?>" title="Filter Tanggal">
                <button type="submit" class="btn btn-primary btn-sm">Filter</button>
                <?php if (!$show_all_dates): ?>
                    <a href="<?= base_url('kasir/dashboard_tagihan.php?status=' . urlencode($status_filter) . '&tanggal=all' . ($q !== '' ? '&q=' . urlencode($q) : '') . ($metode_filter !== '' ? '&metode=' . urlencode($metode_filter) : '')) ?>" class="btn btn-secondary btn-sm">Semua Tanggal</a>
                <?php endif; ?>
                <?php if ($q || (!$is_riwayat_mode && $status_filter !== 'belum_bayar') || $metode_filter !== '' || !$is_today): ?>
                    <a href="<?= base_url('kasir/dashboard_tagihan.php' . ($is_riwayat_mode ? '?status=lunas' : '')) ?>" class="btn btn-ghost btn-sm">Hari Ini / Reset</a>
                <?php endif; ?>
            </div>

            <div>
                <a href="<?= base_url('kasir/rekap_shift.php') ?>" class="btn btn-secondary btn-sm">
                    <i class="bx bxs-bank"></i> Kelola Shift & Rekap Kas
                </a>
            </div>
        </form>
    </div>

    <!-- Tabel Tagihan Pasien / Riwayat Kuitansi Lunas -->
    <div class="card p-0" style="background:var(--surface); overflow:hidden;">
        <div class="table-responsive">
            <table class="table mb-0">
                <thead>
                    <?php if ($is_riwayat_mode): ?>
                    <tr>
                        <th style="width:160px;">No. Kuitansi</th>
                        <th>Pasien & No. RM</th>
                        <th>Dokter Pemeriksa</th>
                        <th class="text-center">Metode & Kasir</th>
                        <th class="text-end">Dibayar Pasien</th>
                        <th class="text-center" style="width:150px;">Cetak Kuitansi</th>
                    </tr>
                    <?php else: ?>
                    <tr>
                        <th style="width:70px;">Antrean</th>
                        <th>Pasien & No. RM</th>
                        <th>Dokter Pemeriksa</th>
                        <th class="text-end">Rincian Biaya</th>
                        <th class="text-end">Total Tagihan</th>
                        <th class="text-center">Status</th>
                        <th class="text-center" style="width:140px;">Aksi</th>
                    </tr>
                    <?php endif; ?>
                </thead>
                <tbody>
                    <?php if (empty($tagihans)): ?>
                        <tr>
                            <td colspan="<?= $is_riwayat_mode ? 6 : 7 ?>" class="text-center py-5 text-muted">
                                <?= $is_riwayat_mode ? 'Belum ada kuitansi lunas pada filter ini.' : 'Tidak ada data tagihan yang sesuai.' ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($tagihans as $t): 
                            $is_lunas = $t['status'] === 'lunas';
                        ?>
                            <?php if ($is_riwayat_mode): ?>
                            <tr>
                                <td>
                                    <span class="badge badge-mint font-bold" style="font-size:12px;">
                                        <?= e($t['no_kuitansi'] ?: ('INV-' . $t['id_tagihan'])) ?>
                                    </span>
                                    <div class="text-muted" style="font-size:11px; margin-top:3px;">
                                        <?= !empty($t['tanggal_bayar']) ? tanggal_indo(date('Y-m-d', strtotime($t['tanggal_bayar']))) . ' ' . waktu_indo($t['tanggal_bayar']) : waktu_indo($t['created_at']) ?>
                                    </div>
                                </td>
                                <td>
                                    <strong><?= e($t['nama_pasien']) ?></strong>
                                    <div class="text-muted" style="font-size:11px;">
                                        RM: <?= e($t['no_rm'] ?: 'Walk-in') ?>
                                    </div>
                                </td>
                                <td><?= e(format_nama_dokter($t['nama_dokter'] ?: 'Dokter Klinik')) ?></td>
                                <td class="text-center">
                                    <span class="badge badge-success" style="text-transform:uppercase;"><?= e($t['metode_bayar'] ?: 'TUNAI') ?></span>
                                    <div class="text-muted" style="font-size:11px; margin-top:2px;">
                                        Kasir: <?= e($t['nama_kasir'] ?: '-') ?>
                                    </div>
                                </td>
                                <td class="text-end font-bold text-success" style="font-size:var(--text-base);">
                                    <?= rupiah($t['jumlah_dibayar'] ?? $t['total_biaya']) ?>
                                    <?php if ($t['ditanggung_asuransi'] > 0): ?>
                                        <div style="font-size:11px; color:var(--text-muted); font-weight:normal;">Asuransi: <?= rupiah($t['ditanggung_asuransi']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <a href="<?= base_url('kasir/kuitansi.php?id_pembayaran=' . $t['id_pembayaran']) ?>" class="btn btn-primary btn-sm w-100">
                                        <i class="bx bx-printer"></i> Cetak Kuitansi
                                    </a>
                                </td>
                            </tr>
                            <?php else: ?>
                            <tr style="<?= !$is_lunas ? 'background:rgba(255,107,107,0.03);' : '' ?>">
                                <td class="text-center">
                                    <span class="badge badge-primary font-bold" style="font-size:var(--text-sm);">
                                        <?= !empty($t['nomor_antrian']) ? e(format_kode_antrian($t['kode_antrian'] ?? null, (int)$t['nomor_antrian'])) : '-' ?>
                                    </span>
                                    <?php if (!empty($t['nama_ruangan'])): ?>
                                        <div class="text-muted" style="font-size:11px; margin-top:2px;"><?= e($t['nama_ruangan']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <strong><?= e($t['nama_pasien']) ?></strong>
                                    <div class="text-muted" style="font-size:11px;">
                                        RM: <?= e($t['no_rm'] ?: 'Walk-in') ?> | <?= waktu_indo($t['created_at']) ?>
                                    </div>
                                </td>
                                <td>
                                    <div><?= e(format_nama_dokter($t['nama_dokter'] ?: 'Dokter Klinik')) ?></div>
                                </td>
                                <td class="text-end" style="font-size:12px;">
                                    <div>Konsul: <?= rupiah($t['biaya_konsultasi']) ?></div>
                                    <div>Tindakan: <?= rupiah($t['biaya_tindakan']) ?></div>
                                    <div>Obat: <?= rupiah($t['biaya_obat']) ?></div>
                                    <div class="text-muted">Admin: <?= rupiah($t['biaya_admin']) ?></div>
                                </td>
                                <td class="text-end font-bold" style="font-size:var(--text-base); color:<?= $is_lunas ? 'var(--text-color)' : 'var(--accent-orange)' ?>;">
                                    <?= rupiah($t['total_biaya']) ?>
                                    <?php if ($is_lunas && $t['ditanggung_asuransi'] > 0): ?>
                                        <div style="font-size:11px; color:var(--text-muted); font-weight:normal;">Asuransi: <?= rupiah($t['ditanggung_asuransi']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <?php if ($is_lunas): ?>
                                        <span class="badge badge-success">Lunas</span>
                                        <div style="font-size:10px; color:var(--text-muted); text-transform:uppercase; margin-top:2px;">
                                            <?= e($t['metode_bayar']) ?>
                                        </div>
                                    <?php else: ?>
                                        <span class="badge badge-warning">Belum Bayar</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <?php if (!$is_lunas): ?>
                                        <a href="<?= base_url('kasir/detail_tagihan.php?id_tagihan=' . $t['id_tagihan']) ?>" class="btn btn-primary btn-sm w-100">
                                            <i class="bx bx-credit-card"></i> Bayar
                                        </a>
                                    <?php else: ?>
                                        <a href="<?= base_url('kasir/kuitansi.php?id_pembayaran=' . $t['id_pembayaran']) ?>" class="btn btn-secondary btn-sm w-100">
                                            <i class="bx bx-receipt"></i> Kuitansi
                                        </a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Kontrol Pagination -->
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mt-4 p-3 card" style="background:var(--surface); border:1px solid var(--border-color); border-radius:10px;">
        <div class="text-muted" style="font-size:13px;">
            <?php if ($total_rows > 0): ?>
                Menampilkan <strong><?= $offset + 1 ?></strong> - <strong><?= min($offset + $per_page, $total_rows) ?></strong> dari <strong><?= $total_rows ?></strong> <?= $is_riwayat_mode ? 'kuitansi' : 'tagihan' ?>
            <?php else: ?>
                Menampilkan 0 data
            <?php endif; ?>
        </div>

        <div class="d-flex align-items-center gap-3 flex-wrap">
            <!-- Dropdown Baris per Halaman -->
            <form method="GET" action="<?= base_url('kasir/dashboard_tagihan.php') ?>" class="d-flex align-items-center gap-2">
                <input type="hidden" name="status" value="<?= e($status_filter) ?>">
                <input type="hidden" name="tanggal" value="<?= e($show_all_dates ? 'all' : $tanggal) ?>">
                <?php if ($q !== ''): ?>
                    <input type="hidden" name="q" value="<?= e($q) ?>">
                <?php endif; ?>
                <?php if ($is_riwayat_mode && $metode_filter !== ''): ?>
                    <input type="hidden" name="metode" value="<?= e($metode_filter) ?>">
                <?php endif; ?>
                <span style="font-size:12px; color:var(--text-muted);">Per halaman:</span>
                <select name="per_page" onchange="this.form.submit()" class="form-select" style="font-size:12px; padding:4px 8px; border-radius:6px; cursor:pointer; width:auto;">
                    <option value="3" <?= $per_page === 3 ? 'selected' : '' ?>>3</option>
                    <option value="5" <?= $per_page === 5 ? 'selected' : '' ?>>5</option>
                    <option value="10" <?= $per_page === 10 ? 'selected' : '' ?>>10</option>
                    <option value="20" <?= $per_page === 20 ? 'selected' : '' ?>>20</option>
                </select>
            </form>

            <!-- Tombol Navigasi Halaman -->
            <nav aria-label="Navigasi Halaman">
                <ul class="d-flex gap-1" style="list-style:none; margin:0; padding:0;">
                    <li>
                        <?php if ($page > 1): ?>
                            <a href="<?= base_url('kasir/dashboard_tagihan.php?' . http_build_query(array_merge($_GET, ['page' => $page - 1, 'per_page' => $per_page]))) ?>" class="btn btn-secondary btn-sm" style="padding:6px 12px; border-radius:6px; font-size:12px; text-decoration:none;">
                                <i class="bx bx-chevron-left"></i> Sebelumnya
                            </a>
                        <?php else: ?>
                            <span class="btn btn-secondary btn-sm" style="padding:6px 12px; border-radius:6px; font-size:12px; opacity:0.5; pointer-events:none;">
                                <i class="bx bx-chevron-left"></i> Sebelumnya
                            </span>
                        <?php endif; ?>
                    </li>

                    <?php for ($p = 1; $p <= $total_pages; $p++): ?>
                        <li>
                            <a href="<?= base_url('kasir/dashboard_tagihan.php?' . http_build_query(array_merge($_GET, ['page' => $p, 'per_page' => $per_page]))) ?>"
                               style="display:inline-flex; align-items:center; justify-content:center; min-width:32px; height:32px; padding:0 8px; border-radius:6px; font-size:12px; font-weight:<?= $p === $page ? '700' : '500' ?>; text-decoration:none; background:<?= $p === $page ? '#0F766E' : '#FFFFFF' ?>; color:<?= $p === $page ? '#FFFFFF' : '#1E293B' ?>; border:1px solid <?= $p === $page ? '#0F766E' : '#CBD5E1' ?>;">
                                <?= $p ?>
                            </a>
                        </li>
                    <?php endfor; ?>

                    <li>
                        <?php if ($page < $total_pages): ?>
                            <a href="<?= base_url('kasir/dashboard_tagihan.php?' . http_build_query(array_merge($_GET, ['page' => $page + 1, 'per_page' => $per_page]))) ?>" class="btn btn-secondary btn-sm" style="padding:6px 12px; border-radius:6px; font-size:12px; text-decoration:none;">
                                Berikutnya <i class="bx bx-chevron-right"></i>
                            </a>
                        <?php else: ?>
                            <span class="btn btn-secondary btn-sm" style="padding:6px 12px; border-radius:6px; font-size:12px; opacity:0.5; pointer-events:none;">
                                Berikutnya <i class="bx bx-chevron-right"></i>
                            </span>
                        <?php endif; ?>
                    </li>
                </ul>
            </nav>
        </div>
    </div>
    <?php
}, $active_menu);

