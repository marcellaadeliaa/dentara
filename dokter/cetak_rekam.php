<?php
/**
 * DENTARA - Cetak Lembar Rekam Medis Resmi (Print CSS) & Data Table Rekam Medis
 * File: dokter/cetak_rekam.php
 */

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/auth.php';

require_role(['dokter', 'admin', 'resepsionis']);

$id_rekam = (int)($_GET['id_rekam'] ?? 0);
$id_antrian = (int)($_GET['id_antrian'] ?? 0);

// ====================================================================
// BAGIAN 1: JIKA DIBUKA TANPA ID (DARI MENU NAVIGASI DOKTER)
// TAMPILKAN DATA TABLE REKAM MEDIS DENGAN PAGINATION & PENCARIAN
// ====================================================================
if (!$id_rekam && !$id_antrian) {
    require_once __DIR__ . '/../includes/layout_staff.php';

    render_staff_layout('Cetak Resume Medis Pasien', function() {
        global $pdo;

        $today = date('Y-m-d');
        $search = trim($_GET['q'] ?? '');
        $tanggal_req = trim($_GET['tanggal'] ?? $today);
        $show_all_dates = ($tanggal_req === 'all' || $tanggal_req === '');
        $tanggal = (!$show_all_dates && preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal_req)) ? $tanggal_req : ($show_all_dates ? '' : $today);
        $is_today = ($tanggal === $today);
        $page = max(1, (int)($_GET['page'] ?? 1));
        $per_page = in_array((int)($_GET['per_page'] ?? 0), [3, 5, 10, 20]) ? (int)$_GET['per_page'] : 5;

        // Hitung total berkas rekam medis untuk pagination
        $count_sql = "
            SELECT COUNT(*)
            FROM rekam_medis rm
            JOIN pasien p ON rm.id_pasien = p.id_pasien
            JOIN dokter d ON rm.id_dokter = d.id_dokter
            JOIN pengguna u ON d.id_pengguna = u.id_pengguna
            WHERE 1=1
        ";
        $params = [];

        if ($tanggal !== '') {
            $count_sql .= " AND DATE(rm.tanggal_periksa) = ?";
            $params[] = $tanggal;
        }

        if ($search) {
            $count_sql .= " AND (p.nama_pasien LIKE ? OR p.no_rm LIKE ? OR rm.asesmen LIKE ? OR u.nama_lengkap LIKE ?)";
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
        }

        $stmt_count = $pdo->prepare($count_sql);
        $stmt_count->execute($params);
        $total_rows = (int)$stmt_count->fetchColumn();

        $total_pages = max(1, (int)ceil($total_rows / $per_page));
        if ($page > $total_pages) {
            $page = $total_pages;
        }
        $offset = ($page - 1) * $per_page;

        // Query data terpaginasi
        $sql = "
            SELECT rm.*, p.nama_pasien, p.no_rm, p.nik, p.tgl_lahir, p.jenis_kelamin, p.alergi_obat,
                   u.nama_lengkap as nama_dokter, d.spesialisasi
            FROM rekam_medis rm
            JOIN pasien p ON rm.id_pasien = p.id_pasien
            JOIN dokter d ON rm.id_dokter = d.id_dokter
            JOIN pengguna u ON d.id_pengguna = u.id_pengguna
            WHERE 1=1
        ";

        if ($tanggal !== '') {
            $sql .= " AND DATE(rm.tanggal_periksa) = ?";
        }

        if ($search) {
            $sql .= " AND (p.nama_pasien LIKE ? OR p.no_rm LIKE ? OR rm.asesmen LIKE ? OR u.nama_lengkap LIKE ?)";
        }
        $sql .= " ORDER BY rm.tanggal_periksa DESC, rm.id_rekam DESC LIMIT {$per_page} OFFSET {$offset}";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rekams = $stmt->fetchAll();
        ?>
        <div class="fade-in">
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-4 mb-4">
                <div>
                    <h1 style="font-size:var(--text-2xl); margin-bottom:4px;">Cetak Resume Rekam Medis</h1>
                    <p class="text-muted" style="margin:0;">
                        <?= $tanggal !== '' ? 'Berkas rekam medis ' . ($is_today ? 'hari ini' : 'tanggal') . ' (' . tanggal_indo($tanggal, true) . ').' : 'Pilih berkas rekam medis pasien di bawah ini untuk mencetak lembar resume medis resmi klinik.' ?>
                    </p>
                </div>
                <span class="badge badge-mint" style="font-size:14px; padding:6px 14px;">
                    Total <?= $is_today ? 'Hari Ini' : ($tanggal !== '' ? date('d/m/Y', strtotime($tanggal)) : 'Semua') ?>: <?= $total_rows ?> Berkas
                </span>
            </div>

            <!-- Search Box & Filter -->
            <div class="card p-3 mb-4">
                <form action="<?= base_url('dokter/cetak_rekam.php') ?>" method="GET" class="d-flex align-items-center flex-wrap gap-2">
                    <input type="hidden" name="per_page" value="<?= $per_page ?>">
                    <div class="input-icon-group flex-1" style="min-width:220px;">
                        <i class="bx bx-search"></i>
                        <input type="text" name="q" value="<?= e($search) ?>" class="form-control" placeholder="Cari Nama Pasien, No RM, Diagnosa, atau Dokter...">
                    </div>
                    <input type="date" name="tanggal" value="<?= e($tanggal) ?>" class="form-control" style="width:165px;" title="Filter Tanggal Periksa">
                    <button type="submit" class="btn btn-primary btn-sm"><i class="bx bx-search"></i> Cari Data</button>
                    <?php if (!$show_all_dates): ?>
                        <a href="<?= base_url('dokter/cetak_rekam.php?per_page=' . $per_page . '&tanggal=all' . ($search ? '&q=' . urlencode($search) : '')) ?>" class="btn btn-secondary btn-sm">Semua Tanggal</a>
                    <?php endif; ?>
                    <?php if (!$is_today || $search): ?>
                        <a href="<?= base_url('dokter/cetak_rekam.php?per_page=' . $per_page) ?>" class="btn btn-ghost btn-sm">Hari Ini</a>
                    <?php endif; ?>
                </form>
            </div>

            <!-- Tabel Data Rekam Medis -->
            <div class="table-wrapper">
                <table class="table-custom">
                    <thead>
                        <tr>
                            <th>ID & Tanggal Periksa</th>
                            <th>No. RM & Nama Pasien</th>
                            <th>Dokter Pemeriksa</th>
                            <th>Diagnosa Asesmen</th>
                            <th class="text-center">Aksi Cetak</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($rekams)): ?>
                        <tr>
                            <td colspan="5" class="text-center p-5 text-muted">
                                Belum ada berkas rekam medis yang dapat dicetak.
                            </td>
                        </tr>
                        <?php else: ?>
                            <?php foreach ($rekams as $r): ?>
                            <tr>
                                <td>
                                    <strong>#<?= $r['id_rekam'] ?></strong> - <?= tanggal_indo($r['tanggal_periksa']) ?>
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
                                    <strong><?= e($r['nama_dokter']) ?></strong>
                                    <div style="font-size:12px; color:var(--text-muted);"><?= e(format_spesialisasi_dokter($r['spesialisasi'])) ?></div>
                                </td>
                                <td>
                                    <strong><?= e($r['asesmen']) ?></strong>
                                    <div style="font-size:12px; color:var(--text-muted); margin-top:2px; max-width:260px;">
                                        Plan: <?= substr(e($r['plan'] ?: '-'), 0, 60) ?>
                                    </div>
                                </td>
                                <td class="text-center">
                                    <a href="<?= base_url('dokter/cetak_rekam.php?id_rekam=' . $r['id_rekam']) ?>" target="_blank" class="btn btn-primary btn-sm no-spa">
                                        <i class="bx bx-printer"></i> Cetak Lembar EMR
                                    </a>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- Kontrol Pagination -->
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mt-4 p-3 card" style="background:#FFFFFF; border:1px solid #E2E8F0; border-radius:10px;">
                <div class="text-muted" style="font-size:13px;">
                    <?php if ($total_rows > 0): ?>
                        Menampilkan <strong><?= $offset + 1 ?></strong> - <strong><?= min($offset + $per_page, $total_rows) ?></strong> dari <strong><?= $total_rows ?></strong> berkas rekam medis
                    <?php else: ?>
                        Menampilkan 0 data
                    <?php endif; ?>
                </div>

                <div class="d-flex align-items-center gap-3">
                    <!-- Dropdown Baris per Halaman -->
                    <form method="GET" action="<?= base_url('dokter/cetak_rekam.php') ?>" class="d-flex align-items-center gap-2">
                        <input type="hidden" name="tanggal" value="<?= e($show_all_dates ? 'all' : $tanggal) ?>">
                        <?php if ($search): ?>
                            <input type="hidden" name="q" value="<?= e($search) ?>">
                        <?php endif; ?>
                        <span style="font-size:12px; color:#64748B;">Per halaman:</span>
                        <select name="per_page" onchange="this.form.submit()" class="form-select" style="font-size:12px; padding:4px 8px; border-radius:6px; border:1px solid #CBD5E1; cursor:pointer;">
                            <option value="3" <?= $per_page === 3 ? 'selected' : '' ?>>3</option>
                            <option value="5" <?= $per_page === 5 ? 'selected' : '' ?>>5</option>
                            <option value="10" <?= $per_page === 10 ? 'selected' : '' ?>>10</option>
                            <option value="20" <?= $per_page === 20 ? 'selected' : '' ?>>20</option>
                        </select>
                    </form>

                    <!-- Tombol Navigasi Halaman -->
                    <nav aria-label="Navigasi Halaman">
                        <ul class="d-flex gap-1" style="list-style:none; margin:0; padding:0;">
                            <!-- Tombol Sebelumnya -->
                            <li>
                                <?php if ($page > 1): ?>
                                    <a href="<?= base_url('dokter/cetak_rekam.php?' . http_build_query(array_merge($_GET, ['page' => $page - 1, 'per_page' => $per_page]))) ?>" class="btn btn-secondary btn-sm" style="padding:6px 12px; border-radius:6px; font-size:12px; text-decoration:none;">
                                        <i class="bx bx-chevron-left"></i> Sebelumnya
                                    </a>
                                <?php else: ?>
                                    <span class="btn btn-secondary btn-sm" style="padding:6px 12px; border-radius:6px; font-size:12px; opacity:0.5; pointer-events:none;">
                                        <i class="bx bx-chevron-left"></i> Sebelumnya
                                    </span>
                                <?php endif; ?>
                            </li>

                            <!-- Nomor Halaman -->
                            <?php for ($p = 1; $p <= $total_pages; $p++): ?>
                                <li>
                                    <a href="<?= base_url('dokter/cetak_rekam.php?' . http_build_query(array_merge($_GET, ['page' => $p, 'per_page' => $per_page]))) ?>" 
                                       style="display:inline-flex; align-items:center; justify-content:center; min-width:32px; height:32px; padding:0 8px; border-radius:6px; font-size:12px; font-weight:<?= $p === $page ? '700' : '500' ?>; text-decoration:none; background:<?= $p === $page ? '#0F766E' : '#FFFFFF' ?>; color:<?= $p === $page ? '#FFFFFF' : '#1E293B' ?>; border:1px solid <?= $p === $page ? '#0F766E' : '#CBD5E1' ?>;">
                                        <?= $p ?>
                                    </a>
                                </li>
                            <?php endfor; ?>

                            <!-- Tombol Berikutnya -->
                            <li>
                                <?php if ($page < $total_pages): ?>
                                    <a href="<?= base_url('dokter/cetak_rekam.php?' . http_build_query(array_merge($_GET, ['page' => $page + 1, 'per_page' => $per_page]))) ?>" class="btn btn-secondary btn-sm" style="padding:6px 12px; border-radius:6px; font-size:12px; text-decoration:none;">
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
        </div>
        <?php
    }, 'cetak_rekam');
    exit;
}

// ====================================================================
// BAGIAN 2: JIKA ID REKAM MEDIS DIBERIKAN
// TAMPILKAN LEMBAR CETAK DOKUMEN RESMI (A4 RESUME MEDIS ESTETIK)
// ====================================================================

global $pdo;

// Query rekam medis lengkap
$sql = "
    SELECT rm.*, 
           p.*, 
           w.nama_wali, w.hubungan as hubungan_wali, w.kontak as kontak_wali,
           u.nama_lengkap as nama_dokter, d.spesialisasi, d.no_str
    FROM rekam_medis rm
    JOIN pasien p ON rm.id_pasien = p.id_pasien
    LEFT JOIN wali_pasien w ON p.id_pasien = w.id_pasien
    JOIN dokter d ON rm.id_dokter = d.id_dokter
    JOIN pengguna u ON d.id_pengguna = u.id_pengguna
    WHERE " . ($id_rekam ? "rm.id_rekam = ?" : "rm.id_antrian = ?");

$stmt = $pdo->prepare($sql);
$stmt->execute([$id_rekam ?: $id_antrian]);
$rm = $stmt->fetch();

if (!$rm) {
    set_flash('danger', 'Tidak Ditemukan', 'Data berkas rekam medis yang dicari tidak ditemukan.');
    header('Location: ' . base_url('dokter/cetak_rekam.php'));
    exit;
}

$id_rm = (int)$rm['id_rekam'];

// ICD-10 Diagnosa
$stmt_diag = $pdo->prepare("SELECT rd.*, icd.nama_penyakit FROM rekam_diagnosis rd JOIN icd10 icd ON rd.kode_icd10 = icd.kode WHERE rd.id_rekam = ?");
$stmt_diag->execute([$id_rm]);
$diagnoses = $stmt_diag->fetchAll();

// Tindakan
$stmt_act = $pdo->prepare("SELECT rt.*, l.nama_layanan FROM rekam_tindakan rt JOIN layanan l ON rt.id_layanan = l.id_layanan WHERE rt.id_rekam = ?");
$stmt_act->execute([$id_rm]);
$tindakans = $stmt_act->fetchAll();

// Resep
$stmt_rx = $pdo->prepare("
    SELECT rxd.*, o.nama_obat, o.satuan 
    FROM resep r 
    JOIN resep_detail rxd ON r.id_resep = rxd.id_resep 
    JOIN obat o ON rxd.id_obat = o.id_obat 
    WHERE r.id_rekam = ?
");
$stmt_rx->execute([$id_rm]);
$reseps = $stmt_rx->fetchAll();

// Odontogram
$stmt_od = $pdo->prepare("SELECT * FROM odontogram WHERE id_rekam = ? OR id_pasien = ? ORDER BY nomor_gigi ASC");
$stmt_od->execute([$id_rm, $rm['id_pasien']]);
$odontos = $stmt_od->fetchAll();

// Treatment Plan / Rencana Kunjungan Lanjutan
$stmt_tp = $pdo->prepare("SELECT * FROM treatment_plan WHERE id_rekam = ? LIMIT 1");
$stmt_tp->execute([$id_rm]);
$treatment_plan = $stmt_tp->fetch();

// Info Klinik
$stmt_k = $pdo->query("SELECT * FROM pengaturan_klinik LIMIT 1");
$klinik = $stmt_k->fetch();
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Resume Medis - <?= e($rm['no_rm']) ?> - <?= e($rm['nama_pasien']) ?></title>
    <link rel="icon" type="image/svg+xml" href="<?= base_url('assets/img/favicon.svg') ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=Fredoka:wght@600;700&family=JetBrains+Mono:wght@500;600&display=swap" rel="stylesheet">
    <link href="https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">
    <style>
        :root {
            --primary: #0F766E;
            --primary-dark: #115E59;
            --primary-light: #F0FDFA;
            --accent: #2BB5A0;
            --text-main: #0F172A;
            --text-muted: #64748B;
            --border: #E2E8F0;
            --border-dark: #CBD5E1;
            --bg-card: #F8FAFC;
        }

        * {
            box-sizing: border-box;
            -webkit-print-color-adjust: exact !important;
            print-color-adjust: exact !important;
        }

        body {
            font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
            background: #525659;
            color: var(--text-main);
            margin: 0;
            padding: 20px 10px;
            font-size: 11px;
            line-height: 1.4;
        }

        /* Screen Toolbar Controls */
        .screen-toolbar {
            max-width: 820px;
            margin: 0 auto 16px auto;
            display: flex;
            justify-content: space-between;
            align-items: center;
            background: #1E293B;
            color: #FFFFFF;
            padding: 10px 18px;
            border-radius: 10px;
            box-shadow: 0 4px 14px rgba(0,0,0,0.25);
        }

        .screen-toolbar .btn-print {
            background: #2BB5A0;
            color: #FFFFFF;
            border: none;
            padding: 8px 18px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            transition: all 0.2s;
        }

        .screen-toolbar .btn-print:hover {
            background: #229382;
            transform: translateY(-1px);
        }

        .screen-toolbar .btn-back {
            background: #334155;
            color: #E2E8F0;
            border: none;
            padding: 8px 16px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }

        .screen-toolbar .btn-back:hover {
            background: #475569;
            color: #FFFFFF;
        }

        /* Paper Sheet Container (A4 Proportions) */
        .doc-sheet {
            max-width: 820px;
            margin: 0 auto;
            background: #FFFFFF;
            padding: 26px 32px;
            border-radius: 4px;
            box-shadow: 0 8px 30px rgba(0,0,0,0.3);
            position: relative;
        }

        /* Header Kop Surat */
        .clinic-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            border-bottom: 2.5px solid var(--primary);
            padding-bottom: 10px;
            margin-bottom: 12px;
        }

        .clinic-brand {
            display: flex;
            align-items: center;
            gap: 14px;
        }

        .clinic-titles h1 {
            font-family: 'Fredoka', sans-serif;
            font-size: 20px;
            font-weight: 700;
            color: var(--primary);
            letter-spacing: 0.5px;
            margin: 0 0 2px 0;
            line-height: 1.1;
        }

        .clinic-titles .tagline {
            font-size: 10px;
            font-weight: 700;
            color: #0284C7;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            margin: 0 0 3px 0;
        }

        .clinic-titles p {
            font-size: 9.5px;
            color: var(--text-muted);
            margin: 1px 0;
            line-height: 1.35;
        }

        .doc-badge {
            text-align: right;
            background: #F0FDFA;
            border: 1px solid #99F6E4;
            padding: 8px 12px;
            border-radius: 8px;
            min-width: 210px;
        }

        .doc-badge .title {
            font-family: 'Fredoka', sans-serif;
            font-size: 12.5px;
            font-weight: 700;
            color: var(--primary-dark);
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .doc-badge .rm-number {
            font-family: 'JetBrains Mono', monospace;
            font-size: 15px;
            font-weight: 700;
            color: var(--primary);
            margin: 2px 0;
        }

        .doc-badge .reg-meta {
            font-size: 9px;
            color: var(--text-muted);
        }

        /* 2-Column Info Grid */
        .info-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px;
            margin-bottom: 10px;
        }

        .info-card {
            border: 1px solid var(--border);
            border-radius: 6px;
            background: var(--bg-card);
            padding: 8px 12px;
        }

        .info-card-title {
            font-family: 'Fredoka', sans-serif;
            font-size: 10.5px;
            font-weight: 700;
            color: var(--primary);
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-bottom: 6px;
            border-bottom: 1px dashed var(--border-dark);
            padding-bottom: 3px;
            display: flex;
            align-items: center;
            gap: 5px;
        }

        .info-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 10px;
        }

        .info-table td {
            padding: 2px 0;
            vertical-align: top;
        }

        .info-table td.label {
            width: 32%;
            color: var(--text-muted);
            font-weight: 500;
        }

        .info-table td.value {
            color: var(--text-main);
            font-weight: 600;
        }

        .badge-allergy {
            background: #FEE2E2;
            color: #DC2626;
            border: 1px solid #FECACA;
            padding: 2px 6px;
            border-radius: 4px;
            font-size: 9.5px;
            font-weight: 700;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            margin-top: 3px;
        }

        /* Section Headings */
        .section-header {
            font-family: 'Fredoka', sans-serif;
            font-size: 11px;
            font-weight: 700;
            color: var(--primary-dark);
            background: #F0FDFA;
            border-left: 3.5px solid var(--primary);
            padding: 3.5px 8px;
            margin: 8px 0 6px 0;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            border-radius: 0 4px 4px 0;
            display: flex;
            align-items: center;
            gap: 6px;
        }

        /* SOAP 2x2 Grid */
        .soap-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 6px;
            margin-bottom: 8px;
        }

        .soap-cell {
            border: 1px solid var(--border);
            border-radius: 6px;
            background: #FFFFFF;
            padding: 6px 10px;
            font-size: 10px;
            line-height: 1.45;
        }

        .soap-tag {
            font-size: 9px;
            font-weight: 800;
            padding: 1px 6px;
            border-radius: 4px;
            margin-right: 4px;
            display: inline-block;
            text-transform: uppercase;
        }

        .tag-s { background: #E0F2FE; color: #0369A1; }
        .tag-o { background: #FEF3C7; color: #B45309; }
        .tag-a { background: #FCE7F3; color: #BE185D; }
        .tag-p { background: #DCFCE7; color: #15803D; }

        /* Data Tables */
        .table-data {
            width: 100%;
            border-collapse: collapse;
            font-size: 10px;
            margin-bottom: 8px;
        }

        .table-data th {
            background: #F1F5F9;
            color: #334155;
            font-weight: 700;
            text-align: left;
            padding: 4px 8px;
            border: 1px solid var(--border-dark);
            font-size: 9.5px;
            text-transform: uppercase;
        }

        .table-data td {
            padding: 4px 8px;
            border: 1px solid var(--border);
            color: var(--text-main);
            vertical-align: middle;
        }

        .table-data tr:nth-child(even) td {
            background: #F8FAFC;
        }

        .code-icd {
            font-family: 'JetBrains Mono', monospace;
            font-weight: 700;
            font-size: 10px;
            background: #EDE9FE;
            color: #6D28D9;
            padding: 1px 6px;
            border-radius: 4px;
            display: inline-block;
        }

        .badge-tooth {
            font-family: 'JetBrains Mono', monospace;
            font-weight: 700;
            font-size: 10px;
            background: #FEF3C7;
            color: #B45309;
            padding: 1px 6px;
            border-radius: 4px;
            display: inline-block;
        }

        /* Footer & Signature Row */
        .footer-section {
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
            margin-top: 10px;
            padding-top: 8px;
            border-top: 1px dashed var(--border-dark);
            page-break-inside: avoid;
        }

        .footer-legal {
            font-size: 8.5px;
            color: var(--text-muted);
            line-height: 1.4;
            max-width: 440px;
        }

        .footer-legal p {
            margin: 2px 0;
        }

        .sig-container {
            text-align: center;
            width: 210px;
            font-size: 9.5px;
        }

        .sig-date {
            margin-bottom: 2px;
            color: var(--text-main);
        }

        .sig-title {
            color: var(--text-muted);
            font-size: 9px;
            margin-bottom: 4px;
        }

        .sig-space {
            height: 44px;
            display: flex;
            align-items: center;
            justify-content: center;
            position: relative;
        }

        .verified-stamp {
            border: 1.5px dashed var(--primary);
            color: var(--primary);
            font-size: 8.5px;
            font-weight: 700;
            padding: 3px 8px;
            border-radius: 4px;
            letter-spacing: 0.5px;
            text-transform: uppercase;
            transform: rotate(-2deg);
            background: #F0FDFA;
            opacity: 0.85;
        }

        .sig-name {
            font-weight: 700;
            font-size: 10.5px;
            color: var(--text-main);
            border-bottom: 1px solid #0F172A;
            padding-bottom: 2px;
            display: inline-block;
            margin-bottom: 2px;
        }

        .sig-str {
            font-size: 8.5px;
            color: var(--text-muted);
            font-family: 'JetBrains Mono', monospace;
        }

        /* Print Media Stylesheet */
        @media print {
            @page {
                size: A4 portrait;
                margin: 8mm 10mm 8mm 10mm;
            }

            body {
                background: #FFFFFF !important;
                padding: 0 !important;
                font-size: 10px !important;
            }

            .screen-toolbar {
                display: none !important;
            }

            .doc-sheet {
                max-width: 100% !important;
                box-shadow: none !important;
                border: none !important;
                padding: 0 !important;
                margin: 0 !important;
            }
        }
    </style>
</head>
<body>

    <!-- On-Screen Control Toolbar -->
    <div class="screen-toolbar no-print">
        <div style="display:flex; align-items:center; gap:10px;">
            <i class="bx bxs-file-pdf" style="font-size:22px; color:#2BB5A0;"></i>
            <div>
                <strong style="font-size:13px; letter-spacing:0.3px;">Lembar Resume Rekam Medis (EMR)</strong>
                <div style="font-size:11px; color:#94A3B8;">Pratinjau Resmi Siap Cetak / Simpan PDF (1 Halaman A4)</div>
            </div>
        </div>
        <div style="display:flex; gap:8px;">
            <button onclick="window.print()" class="btn-print">
                <i class="bx bx-printer"></i> Cetak / Simpan PDF
            </button>
            <button onclick="window.close()" class="btn-back" style="padding:8px 14px;">
                <i class="bx bx-x"></i> Tutup
            </button>
        </div>
    </div>

    <!-- Official A4 Document Sheet -->
    <div class="doc-sheet">
        
        <!-- Kop Surat Klinik Resmi -->
        <div class="clinic-header">
            <div class="clinic-brand">
                <?= render_logo('md', false) ?>
                <div class="clinic-titles">
                    <h1><?= e($klinik['nama_klinik'] ?? 'DENTARA DENTAL CARE & CLINIC') ?></h1>
                    <div class="tagline">Sistem Informasi Manajemen Pelayanan Kesehatan Gigi Terpadu</div>
                    <p><i class="bx bx-map-pin" style="color:var(--primary);"></i> <?= e($klinik['alamat'] ?? 'Jl. Ir. H. Juanda No. 128, Dago, Bandung, Jawa Barat 40135') ?></p>
                    <p><i class="bx bx-phone" style="color:var(--primary);"></i> Telp: <?= e($klinik['telepon'] ?? '022-87654321') ?> &bull; WhatsApp: <?= e($klinik['whatsapp'] ?? '0812-3456-7890') ?> &bull; Email: <?= e($klinik['email'] ?? 'info@dentara.id') ?></p>
                </div>
            </div>
            <div class="doc-badge">
                <div class="title">Resume Medis Pasien</div>
                <div class="rm-number"><?= e($rm['no_rm']) ?></div>
                <div class="reg-meta">ID Berkas: <strong>#<?= $id_rm ?></strong> &bull; Tgl: <?= date('d/m/Y') ?></div>
            </div>
        </div>

        <!-- 2 Kolom Identitas Pasien & Informasi Kunjungan -->
        <div class="info-grid">
            <!-- Kolom 1: Data Identitas Pasien -->
            <div class="info-card">
                <div class="info-card-title">
                    <i class="bx bx-user-circle"></i> Data Identitas Pasien
                </div>
                <table class="info-table">
                    <tr>
                        <td class="label">Nama Pasien</td>
                        <td class="value">: <?= e($rm['nama_pasien']) ?></td>
                    </tr>
                    <tr>
                        <td class="label">No. Rekam Medis</td>
                        <td class="value">: <?= e($rm['no_rm']) ?></td>
                    </tr>
                    <tr>
                        <td class="label">NIK</td>
                        <td class="value">: <?= e($rm['nik']) ?></td>
                    </tr>
                    <tr>
                        <td class="label">Tgl. Lahir / Usia</td>
                        <td class="value">: <?= tanggal_indo($rm['tgl_lahir']) ?> (<?= hitung_usia($rm['tgl_lahir']) ?> - <?= e($rm['jenis_kelamin']) ?>)</td>
                    </tr>
                    <tr>
                        <td class="label">Gol. Darah / Alamat</td>
                        <td class="value">: <?= e($rm['gol_darah'] ?: '-') ?> &bull; <?= e($rm['alamat']) ?></td>
                    </tr>
                    <?php if ($rm['nama_wali']): ?>
                    <tr>
                        <td class="label">Wali / Keluarga</td>
                        <td class="value">: <?= e($rm['nama_wali']) ?> (<?= e($rm['hubungan_wali']) ?> - <?= e($rm['kontak_wali']) ?>)</td>
                    </tr>
                    <?php endif; ?>
                </table>
                <?php if ($rm['alergi_obat']): ?>
                    <div class="badge-allergy">
                        <i class="bx bxs-error-circle"></i> Riwayat Alergi: <?= e($rm['alergi_obat']) ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Kolom 2: Informasi Kunjungan & Pemeriksa -->
            <div class="info-card">
                <div class="info-card-title">
                    <i class="bx bx-clinic"></i> Informasi Kunjungan & Pemeriksa
                </div>
                <table class="info-table">
                    <tr>
                        <td class="label">Tgl & Jam Periksa</td>
                        <td class="value">: <?= tanggal_indo($rm['tanggal_periksa'], true) ?>, <?= waktu_indo($rm['created_at']) ?></td>
                    </tr>
                    <tr>
                        <td class="label">Dokter Pemeriksa</td>
                        <td class="value">: <?= e($rm['nama_dokter']) ?></td>
                    </tr>
                    <tr>
                        <td class="label">Bidang / Spesialisasi</td>
                        <td class="value">: <?= e(format_spesialisasi_dokter($rm['spesialisasi'])) ?></td>
                    </tr>
                    <tr>
                        <td class="label">No. STR Dokter</td>
                        <td class="value">: <?= e($rm['no_str']) ?></td>
                    </tr>
                    <tr>
                        <td class="label">Status Pasien</td>
                        <td class="value">: Rawat Jalan / Poli Gigi</td>
                    </tr>
                    <?php if ($rm['kondisi_medis']): ?>
                    <tr>
                        <td class="label">Kondisi Medis</td>
                        <td class="value" style="color:#D97706;">: <?= e($rm['kondisi_medis']) ?></td>
                    </tr>
                    <?php endif; ?>
                </table>
            </div>
        </div>

        <!-- I. Catatan Medis SOAP (2x2 Grid) -->
        <div class="section-header">
            <i class="bx bx-notepad"></i> I. Catatan Klinis SOAP
        </div>
        <div class="soap-grid">
            <div class="soap-cell">
                <span class="soap-tag tag-s">S &bull; Subjektif</span>
                <div><?= e($rm['subjektif']) ?></div>
            </div>
            <div class="soap-cell">
                <span class="soap-tag tag-o">O &bull; Objektif</span>
                <div><?= e($rm['objektif']) ?></div>
            </div>
            <div class="soap-cell">
                <span class="soap-tag tag-a">A &bull; Asesmen</span>
                <div><strong><?= e($rm['asesmen']) ?></strong></div>
            </div>
            <div class="soap-cell">
                <span class="soap-tag tag-p">P &bull; Planning</span>
                <div><?= e($rm['plan']) ?></div>
            </div>
        </div>

        <!-- II. Klasifikasi Penyakit ICD-10 & Tindakan Medis (Bisa Bersanding atau Stack) -->
        <?php if (!empty($diagnoses)): ?>
        <div class="section-header">
            <i class="bx bx-bookmarks"></i> II. Klasifikasi Diagnosa Penyakit (ICD-10 Gigi)
        </div>
        <table class="table-data">
            <thead>
                <tr>
                    <th style="width: 110px;">Kode ICD-10</th>
                    <th>Nama Diagnosa Penyakit & Deskripsi Klinis</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($diagnoses as $dg): ?>
                <tr>
                    <td><span class="code-icd"><?= e($dg['kode_icd10']) ?></span></td>
                    <td><strong><?= e($dg['nama_penyakit']) ?></strong></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>

        <!-- III. Tindakan Medis yang Diberikan -->
        <?php if (!empty($tindakans)): ?>
        <div class="section-header">
            <i class="bx bx-shield-plus"></i> III. Tindakan Medis & Prosedur Dental
        </div>
        <table class="table-data">
            <thead>
                <tr>
                    <th>Nama Tindakan / Layanan Medis</th>
                    <th style="width: 110px; text-align:center;">Elemen Gigi</th>
                    <th style="width: 60px; text-align:center;">Jumlah</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($tindakans as $act): ?>
                <tr>
                    <td><strong><?= e($act['nama_layanan']) ?></strong></td>
                    <td style="text-align:center;">
                        <?= $act['nomor_gigi'] ? '<span class="badge-tooth">#' . e($act['nomor_gigi']) . '</span>' : '-' ?>
                    </td>
                    <td style="text-align:center; font-weight:700;"><?= $act['jumlah'] ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>

        <!-- IV. Terapi Resep Obat -->
        <?php if (!empty($reseps)): ?>
        <div class="section-header">
            <i class="bx bx-capsule"></i> IV. Terapi Obat &amp; Resep Farmasi
        </div>
        <table class="table-data">
            <thead>
                <tr>
                    <th>Nama Obat &amp; Sediaan</th>
                    <th style="width: 90px; text-align:center;">Jumlah</th>
                    <th style="width: 75px;">Dosis</th>
                    <th style="width: 75px; text-align:center;">Lama</th>
                    <th>Aturan Pakai &amp; Catatan</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($reseps as $rx): ?>
                <tr>
                    <td><strong><?= e($rx['nama_obat']) ?></strong></td>
                    <td style="text-align:center;"><?= $rx['jumlah'] ?> <?= e($rx['satuan']) ?></td>
                    <td><?= e($rx['dosis'] ?: '-') ?></td>
                    <td style="text-align:center;"><?= !empty($rx['lama_hari']) ? (int)$rx['lama_hari'] . ' hari' : '-' ?></td>
                    <td>
                        <strong><?= e($rx['aturan_pakai'] ?: '-') ?></strong>
                        <?php if (!empty($rx['catatan'])): ?>
                            <div style="font-size:9px; color:#92400E; margin-top:2px;">Catatan: <?= e($rx['catatan']) ?></div>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>

        <!-- V. Rencana Kunjungan Lanjutan (Jika Ada) -->
        <?php if (!empty($treatment_plan)): ?>
        <div class="section-header">
            <i class="bx bx-calendar-event"></i> V. Rencana Kunjungan Lanjutan
        </div>
        <div style="background:#F8FAFC; border:1px solid var(--border); border-radius:6px; padding:8px 10px; margin-bottom:10px; font-size:10px;">
            <div><strong>Rencana:</strong> <?= e($treatment_plan['rencana']) ?></div>
            <?php if (!empty($treatment_plan['tanggal_kontrol_berikut'])): ?>
                <div style="margin-top:3px;"><strong>Tanggal Kontrol Anjuran:</strong> <?= tanggal_indo($treatment_plan['tanggal_kontrol_berikut'], true) ?></div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <!-- Pengesahan & Tanda Tangan Dokter -->
        <div class="footer-section">
            <div class="footer-legal">
                <p><strong>Catatan Hukum Medis:</strong></p>
                <p>Dokumen ini merupakan salinan resume rekam medis elektronik resmi klinik DENTARA yang dihasilkan dari sistem EMR terakreditasi. Berkas ini bersifat rahasia dan dilindungi oleh peraturan privasi data medis pasien.</p>
                <p style="color:#94A3B8; font-size:8px;">Dicetak melalui DENTARA System &bull; <?= date('d F Y, H:i') ?> WIB</p>
            </div>
            <div class="sig-container">
                <div class="sig-date">Bandung, <?= tanggal_indo($rm['tanggal_periksa']) ?></div>
                <div class="sig-title">Dokter Gigi Pemeriksa,</div>
                <div class="sig-space">
                    <div class="verified-stamp">
                        <i class="bx bx-check-shield"></i> E-VERIFIED EMR
                    </div>
                </div>
                <div class="sig-name"><?= e($rm['nama_dokter']) ?></div>
                <div class="sig-str">STR: <?= e($rm['no_str']) ?></div>
            </div>
        </div>

    </div>

</body>
</html>
