<?php
/**
 * DENTARA - API Real-Time Antrean Resep Farmasi
 * File: api/resep_antrian.php
 */

header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';

// Pastikan user memiliki akses staf
if (empty($_SESSION['id_pengguna']) || !in_array($_SESSION['role'] ?? '', ['apoteker', 'admin', 'dokter'])) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Akses ditolak.']);
    exit;
}

try {
    // Ambil resep hari ini atau yang masih aktif (antrean / disiapkan)
    $today = date('Y-m-d');
    $query = "
        SELECT 
            r.id_resep, r.id_rekam, r.status, r.catatan_apoteker, r.created_at, r.updated_at,
            rm.tanggal_periksa,
            COALESCE(p.nama_pasien, res.nama_tamu) as nama_pasien,
            p.no_rm, p.alergi_obat,
            d.id_dokter, u.nama_lengkap as nama_dokter, d.spesialisasi,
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
        WHERE (r.status IN ('antrean', 'disiapkan') OR DATE(r.created_at) = ?)
        ORDER BY 
            CASE r.status 
                WHEN 'antrean' THEN 1 
                WHEN 'disiapkan' THEN 2 
                WHEN 'dikembalikan' THEN 3
                ELSE 4 
            END ASC,
            a.prioritas DESC,
            r.id_resep ASC
    ";

    $stmt = $pdo->prepare($query);
    $stmt->execute([$today]);
    $resep_list = $stmt->fetchAll();

    // Ambil detail obat untuk setiap resep
    $data = [];
    $total_antrean = 0;
    $total_disiapkan = 0;
    $total_lunas_today = 0;

    foreach ($resep_list as $row) {
        $is_lunas = (($row['status_tagihan'] ?? '') === 'lunas');
        if ($row['status'] === 'antrean') $total_antrean++;
        if ($row['status'] === 'disiapkan') $total_disiapkan++;
        if ($row['status'] === 'selesai' && $is_lunas && date('Y-m-d', strtotime($row['created_at'])) === $today) {
            $total_lunas_today++;
        }

        $stmt_items = $pdo->prepare("
            SELECT rd.*, o.nama_obat, o.satuan, o.stok
            FROM resep_detail rd
            JOIN obat o ON rd.id_obat = o.id_obat
            WHERE rd.id_resep = ?
        ");
        $stmt_items->execute([$row['id_resep']]);
        $items = $stmt_items->fetchAll();

        $ruang_rsp = resolve_info_ruang_dokter($pdo, (int)$row['id_dokter'], $row['tanggal_periksa']);
        $kode_ant_rsp = !empty($row['nomor_antrian'])
            ? format_kode_antrian($row['kode_antrian'] ?? null, (int)$row['nomor_antrian'], $ruang_rsp['prefix'])
            : '-';

        $tgl_iso = !empty($row['created_at']) ? date('Y-m-d', strtotime($row['created_at'])) : ($row['tanggal_periksa'] ?? '');
        $data[] = [
            'id_resep'             => (int)$row['id_resep'],
            'id_rekam'             => (int)$row['id_rekam'],
            'status'               => $row['status'],
            'status_tagihan'       => $row['status_tagihan'] ?? 'belum_bayar',
            'is_lunas'             => $is_lunas,
            'no_kuitansi'          => $row['no_kuitansi'] ?? '',
            'catatan'              => $row['catatan_apoteker'],
            'tanggal_iso'          => $tgl_iso,
            'tanggal'              => tanggal_indo($tgl_iso, true),
            'tanggal_periksa'      => $row['tanggal_periksa'] ?? '',
            'waktu'                => waktu_indo($row['created_at']),
            'nomor_antrian'        => $row['nomor_antrian'] ?? '-',
            'kode_antrian_display' => $kode_ant_rsp,
            'nama_ruangan'         => $row['nama_ruangan'] ?: $ruang_rsp['nama_ruangan'],
            'prioritas'       => (int)($row['prioritas'] ?? 0),
            'nama_pasien'     => $row['nama_pasien'],
            'no_rm'           => $row['no_rm'] ?? '-',
            'alergi_obat'     => $row['alergi_obat'] ?? '',
            'nama_dokter'        => $row['nama_dokter'],
            'spesialisasi'       => $row['spesialisasi'],
            'spesialisasi_label' => format_spesialisasi_dokter($row['spesialisasi']),
            'total_item'      => count($items),
            'items'           => $items
        ];
    }

    $total_lunas_all = (int)$pdo->query("
        SELECT COUNT(*)
        FROM resep r
        JOIN rekam_medis rm ON r.id_rekam = rm.id_rekam
        JOIN tagihan t ON rm.id_antrian = t.id_antrian
        WHERE t.status = 'lunas'
    ")->fetchColumn();

    echo json_encode([
        'status' => 'success',
        'timestamp' => time(),
        'counts' => [
            'total_antrean'     => $total_antrean,
            'total_disiapkan'   => $total_disiapkan,
            'total_lunas_today' => $total_lunas_today,
            'total_lunas_all'   => $total_lunas_all,
            'total_aktif'       => count($data)
        ],
        'data' => $data
    ]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'message' => 'Gagal mengambil data antrean resep: ' . $e->getMessage()
    ]);
}

