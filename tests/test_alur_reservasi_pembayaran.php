<?php
/**
 * DENTARA - Pengujian Alur Sistem End-to-End (Fase 5.2)
 * Alur: Reservasi Online -> Check-In Resepsionis -> Tracker/TV -> Pemeriksaan Dokter -> Farmasi -> Kasir/Pembayaran
 * PIC: Issa (Vincenzhea Chrissa Siwy)
 * File: tests/test_alur_reservasi_pembayaran.php
 */

$rootDir = dirname(__DIR__);

$flowStages = [
    '1. Reservasi Online' => [
        'booking.php',
        'booking_sukses.php',
        'includes/process/booking_process.php',
        'api/cek_kuota.php',
    ],
    '2. Resepsionis & Check-In QR' => [
        'resepsionis/konfirmasi_reservasi.php',
        'resepsionis/checkin.php',
        'resepsionis/walkin.php',
        'resepsionis/dashboard_antrian.php',
        'resepsionis/prioritas_antrian.php',
        'resepsionis/data_pasien.php',
        'api/verifikasi_kode.php',
        'api/antrian_status.php',
    ],
    '3. Live Queue Tracker & TV Monitor' => [
        'tracker.php',
        'api/antrian_tracker.php',
        'tv/monitor.php',
        'assets/css/tv.css',
    ],
    '4. Pemeriksaan Dokter (EMR)' => [
        'dokter/panel_antrian.php',
        'dokter/pemeriksaan.php',
        'dokter/riwayat_pasien.php',
        'dokter/cetak_rekam.php',
        'api/icd10_search.php',
        'api/obat_search.php',
        'api/odontogram_simpan.php',
    ],
    '5. Farmasi & Inventaris Obat' => [
        'apoteker/antrean_resep.php',
        'apoteker/detail_resep.php',
        'apoteker/stok_obat.php',
        'apoteker/stok_supply.php',
        'apoteker/alert_stok.php',
        'apoteker/stock_opname.php',
        'api/resep_antrian.php',
    ],
    '6. Kasir & Pembayaran' => [
        'kasir/dashboard_tagihan.php',
        'kasir/detail_tagihan.php',
        'kasir/kuitansi.php',
        'kasir/rekap_shift.php',
    ],
];

$requiredTables = [
    'pasien',
    'reservasi',
    'antrian',
    'rekam_medis',
    'resep',
    'resep_detail',
    'obat',
    'tagihan',
    'tagihan_detail',
    'pembayaran',
];

$missingFiles = [];
$checkedFiles = 0;

echo "=== [FASE 5.2] VERIFIKASI ALUR RESERVASI SAMPAI PEMBAYARAN ===\n\n";

foreach ($flowStages as $stageName => $files) {
    echo "[{$stageName}]\n";
    foreach ($files as $relativePath) {
        $checkedFiles++;
        $fullPath = $rootDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        if (is_file($fullPath)) {
            echo "  [OK] {$relativePath}\n";
        } else {
            echo "  [MISSING] {$relativePath}\n";
            $missingFiles[] = $relativePath;
        }
    }
    echo "\n";
}

echo "Total file alur diperiksa: {$checkedFiles}, Hilang: " . count($missingFiles) . "\n";

$dbConnectPath = $rootDir . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'db_connect.php';
if (is_file($dbConnectPath)) {
    require_once $dbConnectPath;
    echo "\n[Database Check]\n";
    foreach ($requiredTables as $table) {
        $stmt = $pdo->prepare('SHOW TABLES LIKE ?');
        $stmt->execute([$table]);
        $exists = (bool)$stmt->fetchColumn();
        if ($exists) {
            $count = (int)$pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
            echo "  [OK] Tabel `{$table}` ({$count} baris)\n";
        } else {
            echo "  [MISSING] Tabel `{$table}` tidak ditemukan\n";
        }
    }
}

if (!empty($missingFiles)) {
    exit(1);
}

echo "\n=== VERIFIKASI ALUR SELESAI ===\n";
