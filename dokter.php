<?php
/**
 * DENTARA - Direktori Dokter & Jadwal Praktik Live
 * File: dokter.php
 */

require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/db_connect.php';
require_once __DIR__ . '/includes/layout_public.php';

render_public_layout('Direktori Dokter & Jadwal Praktik', function() {
    global $pdo;

    $spesialisasi = trim($_GET['spesialisasi'] ?? '');
    $search = trim($_GET['q'] ?? '');

    $sql = "
        SELECT d.*, p.nama_lengkap, p.email, p.no_hp 
        FROM dokter d 
        JOIN pengguna p ON d.id_pengguna = p.id_pengguna 
        WHERE p.status = 'aktif'
    ";
    $params = [];

    if ($spesialisasi) {
        $sql .= " AND d.spesialisasi = ?";
        $params[] = $spesialisasi;
    }
    if ($search) {
        $sql .= " AND (p.nama_lengkap LIKE ? OR d.bio LIKE ?)";
        $params[] = "%{$search}%";
        $params[] = "%{$search}%";
    }
    $sql .= " ORDER BY d.id_dokter ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $dokter_list = $stmt->fetchAll();

    // Bulk load cuti aktif & jadwal praktik seluruh dokter sekaligus (hindari N+1 query)
    $cuti_by_dokter = [];
    $jadwal_by_dokter = [];
    if (!empty($dokter_list)) {
        $doc_ids = array_map(fn($d) => (int)$d['id_dokter'], $dokter_list);
        $placeholders = implode(',', array_fill(0, count($doc_ids), '?'));
        $today = date('Y-m-d');

        $stmt_cuti = $pdo->prepare("
            SELECT * FROM cuti_dokter
            WHERE id_dokter IN ({$placeholders}) AND status = 'aktif' AND ? BETWEEN tanggal_mulai AND tanggal_selesai
        ");
        $stmt_cuti->execute([...$doc_ids, $today]);
        foreach ($stmt_cuti->fetchAll() as $c) {
            $cuti_by_dokter[(int)$c['id_dokter']] = $c;
        }

        $stmt_j = $pdo->prepare("
            SELECT * FROM jadwal_praktik_dokter
            WHERE id_dokter IN ({$placeholders}) AND status = 'aktif'
            ORDER BY FIELD(hari, 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'), jam_mulai ASC
        ");
        $stmt_j->execute($doc_ids);
        foreach ($stmt_j->fetchAll() as $j) {
            $jadwal_by_dokter[(int)$j['id_dokter']][] = $j;
        }

        ensure_rating_keluhan_tables($pdo);
        $rating_by_dokter = [];
        $stmt_rt = $pdo->prepare("
            SELECT id_dokter, ROUND(AVG(rating), 1) AS avg_rating, COUNT(*) AS total_ulasan
            FROM rating_kunjungan
            WHERE id_dokter IN ({$placeholders})
            GROUP BY id_dokter
        ");
        $stmt_rt->execute($doc_ids);
        foreach ($stmt_rt->fetchAll() as $rt) {
            $rating_by_dokter[(int)$rt['id_dokter']] = $rt;
        }
    } else {
        $rating_by_dokter = [];
    }

    $spesialisasi_options = ['Semua', 'Dokter Gigi', 'Konservasi', 'Ortodonti', 'Bedah Mulut', 'Pedodonti', 'Periodonti'];
?>
<div class="container" style="padding-top:110px; padding-bottom:60px;">
    <div class="text-center mb-6">
        <span class="badge badge-mint mb-2">DOKTER GIGI TERPERCAYA</span>
        <h1 style="font-size:clamp(26px, 4vw, 40px); margin-bottom:8px;">Tim Dokter Gigi & Jadwal Praktik</h1>
        <p class="text-muted" style="max-width:600px; margin:0 auto;">
            Temukan dokter gigi yang tepat sesuai kebutuhan perawatan Anda dan cek kepastian jadwal praktiknya secara langsung.
        </p>
    </div>

    <!-- Filter & Search Bar -->
    <div class="card p-4 mb-6">
        <div class="d-flex align-items-center justify-content-between flex-wrap gap-4">
            <div class="d-flex flex-wrap gap-2">
                <?php foreach ($spesialisasi_options as $sp): 
                    $isActive = ($sp === 'Semua' && !$spesialisasi) || ($sp === $spesialisasi);
                    $url = ($sp === 'Semua') ? base_url('dokter.php') : base_url('dokter.php?spesialisasi=' . urlencode($sp));
                ?>
                <a href="<?= $url ?>" class="btn <?= $isActive ? 'btn-primary' : 'btn-secondary' ?> btn-sm">
                    <?= $sp ?>
                </a>
                <?php endforeach; ?>
            </div>

            <form action="<?= base_url('dokter.php') ?>" method="GET" class="d-flex gap-2" style="max-width:320px; width:100%;">
                <?php if ($spesialisasi): ?>
                    <input type="hidden" name="spesialisasi" value="<?= e($spesialisasi) ?>">
                <?php endif; ?>
                <div class="input-icon-group flex-1">
                    <i class="bx bx-search"></i>
                    <input type="text" name="q" value="<?= e($search) ?>" class="form-control" placeholder="Cari nama dokter...">
                </div>
                <button type="submit" class="btn btn-primary btn-sm"><i class="bx bx-search"></i></button>
            </form>
        </div>
    </div>

    <!-- Doctors Cards with Live Schedules -->
    <div class="grid grid-cols-1 gap-6">
        <?php foreach ($dokter_list as $doc): 
            $doc_id = (int)$doc['id_dokter'];
            $cuti_aktif = $cuti_by_dokter[$doc_id] ?? null;
            $jadwal = $jadwal_by_dokter[$doc_id] ?? [];
            $rat_dok = $rating_by_dokter[$doc_id] ?? null;
        ?>
        <div class="card p-6 card-hover">
            <div class="d-flex flex-column flex-md-row gap-6 align-items-start">
                <!-- Doctor Avatar -->
                <div style="width:110px; height:110px; border-radius:50%; background:var(--grad-mint-blue); color:#fff; display:flex; align-items:center; justify-content:center; font-size:48px; flex-shrink:0; box-shadow:var(--shadow-md);">
                    <i class="bx bxs-user"></i>
                </div>

                <!-- Doctor Details -->
                <div class="flex-1">
                    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
                        <h2 style="font-size:22px; margin:0;"><?= e($doc['nama_lengkap']) ?></h2>
                        <span class="badge badge-purple" style="font-size:13px;"><?= e(format_spesialisasi_dokter($doc['spesialisasi'])) ?></span>
                    </div>
                    <div class="text-muted mb-3 d-flex flex-wrap gap-3" style="font-size:13px;">
                        <span><i class="bx bx-certification text-primary"></i> No. STR: <?= e($doc['no_str']) ?></span>
                        <span><i class="bx bx-door-open text-primary"></i> Ruang Default: <?= e($doc['ruangan_default'] ?: 'Ruang 1') ?></span>
                        <?php if (!empty($doc['kode_dokter'])): ?>
                            <span><i class="bx bx-hash text-primary"></i> Kode Dokter: <strong><?= e($doc['kode_dokter']) ?></strong></span>
                        <?php endif; ?>
                        <?php if (!empty($rat_dok) && (int)$rat_dok['total_ulasan'] > 0): ?>
                            <span><i class="bx bxs-star" style="color:#F59E0B;"></i> <strong><?= number_format((float)$rat_dok['avg_rating'], 1) ?></strong>/5 (<?= (int)$rat_dok['total_ulasan'] ?> ulasan)</span>
                        <?php endif; ?>
                    </div>
                    <p class="text-muted" style="font-size:14px; line-height:1.6; margin-bottom:16px;">
                        <?= e($doc['bio']) ?>
                    </p>

                    <!-- Cuti Alert Banner if Active -->
                    <?php if ($cuti_aktif): ?>
                    <div class="alert alert-warning mb-3">
                        <i class="bx bx-calendar-exclamation" style="font-size:22px;"></i>
                        <div>
                            <strong>Sedang Cuti:</strong> <?= e($cuti_aktif['alasan']) ?> 
                            (<?= tanggal_indo($cuti_aktif['tanggal_mulai']) ?> s/d <?= tanggal_indo($cuti_aktif['tanggal_selesai']) ?>).
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Schedule Pills / Badges -->
                    <h4 style="font-size:13px; text-transform:uppercase; letter-spacing:0.5px; color:var(--text-muted); margin-bottom:8px;">Jadwal Praktik Mingguan</h4>
                    <div class="d-flex flex-wrap gap-2 mb-4">
                        <?php if (empty($jadwal)): ?>
                            <span class="text-muted" style="font-size:13px;">Belum ada jadwal praktik aktif.</span>
                        <?php else: ?>
                            <?php foreach ($jadwal as $j): 
                                $isCuti = $cuti_aktif ? true : false;
                                $kode_r_j = strtoupper(trim((string)($j['kode_ruangan'] ?: ($doc['kode_ruangan_default'] ?? 'R1'))));
                                $nama_r_j = trim((string)($j['nama_ruangan'] ?: ($doc['ruangan_default'] ?? 'Ruang 1')));
                                $prefix_j = $kode_r_j . strtoupper(trim((string)($doc['kode_dokter'] ?? '')));
                            ?>
                            <div class="p-2" style="background:var(--surface-subtle); border-radius:var(--radius-sm); border:1px solid var(--border-color); font-size:12px; <?= $isCuti ? 'text-decoration:line-through; opacity:0.6;' : '' ?>">
                                <strong><?= $j['hari'] ?>:</strong> <?= substr($j['jam_mulai'], 0, 5) ?> - <?= substr($j['jam_selesai'], 0, 5) ?> WIB 
                                <span class="text-muted">(Kuota: <?= $j['kuota_per_hari'] ?>)</span>
                                <div class="text-muted" style="font-size:11px; margin-top:2px;">
                                    <i class="bx bx-door-open text-primary"></i> <?= e($nama_r_j) ?> &bull; Antrean: <strong><?= e($prefix_j) ?>-xxx</strong>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>

                    <a href="<?= base_url('booking.php?dokter=' . $doc['id_dokter']) ?>" class="btn btn-primary btn-md">
                        <i class="bx bx-calendar-plus"></i> Booking Janji dengan <?= e($doc['nama_lengkap']) ?>
                    </a>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
</div>
<?php
}, 'dokter');

