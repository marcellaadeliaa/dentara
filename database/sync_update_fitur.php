<?php
/**
 * DENTARA - Sinkronisasi Schema & Data Tambahan Terbaru (Idempoten)
 * Aman dijalankan berulang kali setelah `git pull` tanpa menghapus data lokal yang sudah ada.
 * Jalankan via CLI: php database/sync_update_fitur.php
 */

require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/helpers.php';

function db_has_table(PDO $pdo, string $table): bool {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
    ");
    $stmt->execute([$table]);
    return (int)$stmt->fetchColumn() > 0;
}

function db_has_column(PDO $pdo, string $table, string $column): bool {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?
    ");
    $stmt->execute([$table, $column]);
    return (int)$stmt->fetchColumn() > 0;
}

function db_has_constraint(PDO $pdo, string $table, string $constraint): bool {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?
    ");
    $stmt->execute([$table, $constraint]);
    return (int)$stmt->fetchColumn() > 0;
}

function db_has_index(PDO $pdo, string $table, string $indexName): bool {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?
    ");
    $stmt->execute([$table, $indexName]);
    return (int)$stmt->fetchColumn() > 0;
}

echo "=== [DENTARA] Sinkronisasi Update Database Terbaru ===\n";
$applied = 0;

// 1. Kolom kode dokter & ruang default pada tabel dokter
$dokterColsChanged = false;
if (!db_has_column($pdo, 'dokter', 'kode_dokter')) {
    $pdo->exec("ALTER TABLE `dokter` ADD COLUMN `kode_dokter` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' AFTER `id_pengguna`");
    $dokterColsChanged = true;
    $applied++;
    echo "[+] Tambah kolom dokter.kode_dokter\n";
}
if (!db_has_column($pdo, 'dokter', 'kode_ruangan_default')) {
    $pdo->exec("ALTER TABLE `dokter` ADD COLUMN `kode_ruangan_default` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'R1' AFTER `kode_dokter`");
    $dokterColsChanged = true;
    $applied++;
    echo "[+] Tambah kolom dokter.kode_ruangan_default\n";
}
if (!db_has_column($pdo, 'dokter', 'ruangan_default')) {
    $pdo->exec("ALTER TABLE `dokter` ADD COLUMN `ruangan_default` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Ruang 1' AFTER `kode_ruangan_default`");
    $dokterColsChanged = true;
    $applied++;
    echo "[+] Tambah kolom dokter.ruangan_default\n";
}

$defaultDocs = [
    1 => ['B', 'R1', 'Ruang 1 (Konservasi)'],
    2 => ['S', 'R2', 'Ruang 2 (Umum)'],
    3 => ['A', 'R3', 'Ruang 3 (Pedodonti)'],
];
$docs = $pdo->query("
    SELECT d.id_dokter, d.kode_dokter, u.nama_lengkap
    FROM dokter d
    JOIN pengguna u ON d.id_pengguna = u.id_pengguna
    ORDER BY d.id_dokter ASC
")->fetchAll();
foreach ($docs as $d) {
    $idDoc = (int)$d['id_dokter'];
    if (trim((string)$d['kode_dokter']) !== '') {
        continue;
    }
    if (isset($defaultDocs[$idDoc])) {
        [$kd, $kr, $nr] = $defaultDocs[$idDoc];
        $pdo->prepare("UPDATE dokter SET kode_dokter = ?, kode_ruangan_default = ?, ruangan_default = ? WHERE id_dokter = ?")
            ->execute([$kd, $kr, $nr, $idDoc]);
    } else {
        $kd = suggest_kode_dokter($pdo, (string)$d['nama_lengkap'], $idDoc);
        $pdo->prepare("UPDATE dokter SET kode_dokter = ? WHERE id_dokter = ?")->execute([$kd, $idDoc]);
    }
    $applied++;
    echo "[+] Isi kode_dokter untuk dokter #{$idDoc}\n";
}

// 2. Kolom ruangan per hari pada jadwal_praktik_dokter
$jadwalBaru = false;
if (!db_has_column($pdo, 'jadwal_praktik_dokter', 'kode_ruangan')) {
    $pdo->exec("ALTER TABLE `jadwal_praktik_dokter` ADD COLUMN `kode_ruangan` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'R1' AFTER `hari`");
    $jadwalBaru = true;
    $applied++;
    echo "[+] Tambah kolom jadwal_praktik_dokter.kode_ruangan\n";
}
if (!db_has_column($pdo, 'jadwal_praktik_dokter', 'nama_ruangan')) {
    $pdo->exec("ALTER TABLE `jadwal_praktik_dokter` ADD COLUMN `nama_ruangan` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Ruang 1' AFTER `kode_ruangan`");
    $jadwalBaru = true;
    $applied++;
    echo "[+] Tambah kolom jadwal_praktik_dokter.nama_ruangan\n";
}
if ($jadwalBaru) {
    $seedRooms = [
        [1, 'Senin',  'R1', 'Ruang 1 (Konservasi)'],
        [1, 'Rabu',   'R1', 'Ruang 1 (Konservasi)'],
        [1, 'Jumat',  'R1', 'Ruang 1 (Konservasi)'],
        [2, 'Senin',  'R2', 'Ruang 2 (Umum)'],
        [2, 'Selasa', 'R1', 'Ruang 1 (Tindakan Umum)'],
        [2, 'Kamis',  'R1', 'Ruang 1 (Tindakan Umum)'],
        [2, 'Sabtu',  'R2', 'Ruang 2 (Umum)'],
        [3, 'Selasa', 'R3', 'Ruang 3 (Pedodonti)'],
        [3, 'Rabu',   'R3', 'Ruang 3 (Pedodonti)'],
        [3, 'Sabtu',  'R3', 'Ruang 3 (Pedodonti)'],
    ];
    $stmtRoom = $pdo->prepare("UPDATE jadwal_praktik_dokter SET kode_ruangan = ?, nama_ruangan = ? WHERE id_dokter = ? AND hari = ?");
    foreach ($seedRooms as [$idD, $hari, $kr, $nr]) {
        $stmtRoom->execute([$kr, $nr, $idD, $hari]);
    }
    echo "[+] Isi pembagian ruangan default jadwal praktik dokter\n";
}

// 3. Kolom snapshot kode & ruangan pada antrian
if (!db_has_column($pdo, 'antrian', 'kode_antrian')) {
    $pdo->exec("ALTER TABLE `antrian` ADD COLUMN `kode_antrian` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `nomor_antrian`");
    $applied++;
    echo "[+] Tambah kolom antrian.kode_antrian\n";
}
if (!db_has_column($pdo, 'antrian', 'kode_ruangan')) {
    $pdo->exec("ALTER TABLE `antrian` ADD COLUMN `kode_ruangan` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `kode_antrian`");
    $applied++;
    echo "[+] Tambah kolom antrian.kode_ruangan\n";
}
if (!db_has_column($pdo, 'antrian', 'nama_ruangan')) {
    $pdo->exec("ALTER TABLE `antrian` ADD COLUMN `nama_ruangan` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `kode_ruangan`");
    $applied++;
    echo "[+] Tambah kolom antrian.nama_ruangan\n";
}

$emptyAnt = $pdo->query("
    SELECT a.id_antrian, a.id_dokter, a.tanggal, a.nomor_antrian, r.jam
    FROM antrian a
    LEFT JOIN reservasi r ON a.id_reservasi = r.id_reservasi
    WHERE a.kode_antrian IS NULL OR a.kode_antrian = ''
")->fetchAll();
if (!empty($emptyAnt)) {
    $stmtBf = $pdo->prepare("UPDATE antrian SET kode_antrian = ?, kode_ruangan = ?, nama_ruangan = ? WHERE id_antrian = ?");
    foreach ($emptyAnt as $row) {
        $info = resolve_info_ruang_dokter($pdo, (int)$row['id_dokter'], $row['tanggal'], $row['jam'] ?? null);
        $kode = format_kode_antrian(null, (int)$row['nomor_antrian'], $info['prefix']);
        $stmtBf->execute([$kode, $info['kode_ruangan'], $info['nama_ruangan'], (int)$row['id_antrian']]);
    }
    $applied++;
    echo "[+] Backfill " . count($emptyAnt) . " baris antrian lama\n";
}

// 4. Kolom lama_hari & catatan pada resep_detail
if (!db_has_column($pdo, 'resep_detail', 'lama_hari')) {
    $pdo->exec("ALTER TABLE `resep_detail` ADD COLUMN `lama_hari` int DEFAULT NULL AFTER `aturan_pakai`");
    $applied++;
    echo "[+] Tambah kolom resep_detail.lama_hari\n";
}
if (!db_has_column($pdo, 'resep_detail', 'catatan')) {
    $pdo->exec("ALTER TABLE `resep_detail` ADD COLUMN `catatan` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `lama_hari`");
    $applied++;
    echo "[+] Tambah kolom resep_detail.catatan\n";
}

// 5. Dukungan follow-up booking & tanggal opsional di treatment_plan
if (!db_has_column($pdo, 'treatment_plan', 'id_reservasi')) {
    $pdo->exec("ALTER TABLE `treatment_plan` ADD COLUMN `id_reservasi` int DEFAULT NULL AFTER `id_dokter`");
    $applied++;
    echo "[+] Tambah kolom treatment_plan.id_reservasi\n";
}
if (!db_has_index($pdo, 'treatment_plan', 'idx_tp_reservasi')) {
    $pdo->exec("ALTER TABLE `treatment_plan` ADD KEY `idx_tp_reservasi` (`id_reservasi`)");
    $applied++;
}
if (!db_has_constraint($pdo, 'treatment_plan', 'fk_tp_reservasi')) {
    $pdo->exec("ALTER TABLE `treatment_plan` ADD CONSTRAINT `fk_tp_reservasi` FOREIGN KEY (`id_reservasi`) REFERENCES `reservasi` (`id_reservasi`) ON DELETE SET NULL");
    $applied++;
}
$pdo->exec("ALTER TABLE `treatment_plan` MODIFY COLUMN `tanggal_kontrol_berikut` date DEFAULT NULL");

// 6. Tabel baru fee_komplain (transparansi fee dokter)
if (!db_has_table($pdo, 'fee_komplain')) {
    $pdo->exec("
        CREATE TABLE `fee_komplain` (
          `id_komplain` int NOT NULL AUTO_INCREMENT,
          `id_dokter` int NOT NULL,
          `periode_bulan` varchar(7) COLLATE utf8mb4_unicode_ci NOT NULL,
          `id_rekam` int DEFAULT NULL,
          `pesan` text COLLATE utf8mb4_unicode_ci NOT NULL,
          `status` enum('menunggu','ditanggapi') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'menunggu',
          `balasan_admin` text COLLATE utf8mb4_unicode_ci,
          `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
          `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (`id_komplain`),
          KEY `idx_fk_komplain_dokter` (`id_dokter`,`periode_bulan`),
          KEY `fk_komplain_rekam` (`id_rekam`),
          CONSTRAINT `fk_komplain_dokter` FOREIGN KEY (`id_dokter`) REFERENCES `dokter` (`id_dokter`) ON DELETE CASCADE,
          CONSTRAINT `fk_komplain_rekam` FOREIGN KEY (`id_rekam`) REFERENCES `rekam_medis` (`id_rekam`) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $applied++;
    echo "[+] Buat tabel fee_komplain\n";
}

// 7. Konversi satuan obat Strip/Botol (30 tab) ke satuan terkecil tablet/kaplet/kapsul (idempoten)
$obats = $pdo->query("SELECT id_obat, nama_obat, satuan, harga_beli, harga_jual, stok, stok_minimum FROM obat")->fetchAll();
$stmtUpdObat = $pdo->prepare("
    UPDATE obat SET satuan = ?, harga_beli = ?, harga_jual = ?, stok = ?, stok_minimum = ? WHERE id_obat = ?
");
foreach ($obats as $o) {
    if (preg_match('/\((\d+)\s*(tablet|kaplet|kapsul|tab)/i', (string)$o['satuan'], $m)) {
        $mult = max(1, (int)$m[1]);
        $unit = strtolower($m[2]) === 'tab' ? 'Tablet' : ucfirst(strtolower($m[2]));
        $stmtUpdObat->execute([
            $unit,
            round(((float)$o['harga_beli']) / $mult, 2),
            round(((float)$o['harga_jual']) / $mult, 2),
            (int)$o['stok'] * $mult,
            (int)$o['stok_minimum'] * $mult,
            (int)$o['id_obat']
        ]);
        $applied++;
        echo "[+] Konversi obat #{$o['id_obat']} ({$o['nama_obat']}) ke satuan {$unit}\n";
    }
}

echo "\n=== SINKRONISASI SELESAI (Total perubahan diterapkan: {$applied}) ===\n";
