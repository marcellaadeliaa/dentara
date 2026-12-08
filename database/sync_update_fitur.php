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
    2 => ['S', 'R2', 'Ruang 2 (Dokter Gigi)'],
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
        [2, 'Senin',  'R2', 'Ruang 2 (Dokter Gigi)'],
        [2, 'Selasa', 'R1', 'Ruang 1 (Dokter Gigi)'],
        [2, 'Kamis',  'R1', 'Ruang 1 (Dokter Gigi)'],
        [2, 'Sabtu',  'R2', 'Ruang 2 (Dokter Gigi)'],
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

// 8. Standarisasi dokter umum -> "Dokter Gigi" (standar Indonesia, bukan "Spesialis Umum")
$colSpecType = (string)$pdo->query("
    SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dokter' AND COLUMN_NAME = 'spesialisasi'
")->fetchColumn();
if ($colSpecType !== '' && stripos($colSpecType, "'Umum'") !== false) {
    $pdo->exec("
        ALTER TABLE `dokter`
        MODIFY COLUMN `spesialisasi` ENUM('Dokter Gigi','Umum','Konservasi','Ortodonti','Bedah Mulut','Pedodonti','Periodonti')
        COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Dokter Gigi'
    ");
    $pdo->exec("UPDATE `dokter` SET `spesialisasi` = 'Dokter Gigi' WHERE `spesialisasi` = 'Umum'");
    $pdo->exec("
        ALTER TABLE `dokter`
        MODIFY COLUMN `spesialisasi` ENUM('Dokter Gigi','Konservasi','Ortodonti','Bedah Mulut','Pedodonti','Periodonti')
        COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Dokter Gigi'
    ");
    $applied++;
    echo "[+] Standarisasi enum dokter.spesialisasi: 'Umum' -> 'Dokter Gigi'\n";
}

// Perbarui penamaan ruang dan bio dokter gigi non-spesialis dari "Umum" -> "Dokter Gigi"
$updDokRuang = $pdo->exec("UPDATE `dokter` SET `ruangan_default` = 'Ruang 2 (Dokter Gigi)' WHERE `ruangan_default` = 'Ruang 2 (Umum)'");
$updDokBio = $pdo->exec("UPDATE `dokter` SET `bio` = REPLACE(`bio`, 'Dokter Gigi Umum', 'Dokter Gigi') WHERE `bio` LIKE '%Dokter Gigi Umum%'");
$updJdw1 = $pdo->exec("UPDATE `jadwal_praktik_dokter` SET `nama_ruangan` = 'Ruang 2 (Dokter Gigi)' WHERE `nama_ruangan` = 'Ruang 2 (Umum)'");
$updJdw2 = $pdo->exec("UPDATE `jadwal_praktik_dokter` SET `nama_ruangan` = 'Ruang 1 (Dokter Gigi)' WHERE `nama_ruangan` = 'Ruang 1 (Tindakan Umum)'");
$updAnt1 = $pdo->exec("UPDATE `antrian` SET `nama_ruangan` = 'Ruang 2 (Dokter Gigi)' WHERE `nama_ruangan` = 'Ruang 2 (Umum)'");
$updAnt2 = $pdo->exec("UPDATE `antrian` SET `nama_ruangan` = 'Ruang 1 (Dokter Gigi)' WHERE `nama_ruangan` = 'Ruang 1 (Tindakan Umum)'");
if (($updDokRuang + $updDokBio + $updJdw1 + $updJdw2 + $updAnt1 + $updAnt2) > 0) {
    $applied++;
    echo "[+] Perbarui label ruang & bio dokter umum menjadi 'Dokter Gigi'\n";
}

if (db_has_table($pdo, 'doctors') && db_has_column($pdo, 'doctors', 'specialization')) {
    $updLegacyDoc = $pdo->exec("UPDATE `doctors` SET `specialization` = 'Dokter Gigi' WHERE `specialization` = 'Dokter Gigi Umum'");
    if ($updLegacyDoc > 0) {
        $applied++;
        echo "[+] Perbarui tabel doctors.specialization: 'Dokter Gigi Umum' -> 'Dokter Gigi'\n";
    }
}

// 9. Bersihkan dummy user ekstra (kembali ke akun bawaan) & Seeder Dummy Flow Lengkap Semua Role & 3 Dokter
$extraUsernames = [
    'admin_sinta', 'admin_bagas',
    'resepsionis_dina', 'resepsionis_rafi',
    'apoteker_nadia', 'apoteker_ilham',
    'kasir_lia', 'kasir_galih',
    'drg_dimas', 'drg_reza', 'drg_laras', 'drg_fajar', 'drg_sarah',
];
$phExtraU = implode(',', array_fill(0, count($extraUsernames), '?'));
$stmtDelUsers = $pdo->prepare("DELETE FROM pengguna WHERE username IN ({$phExtraU})");
$stmtDelUsers->execute($extraUsernames);
if ($stmtDelUsers->rowCount() > 0) {
    $applied += $stmtDelUsers->rowCount();
    echo "[-] Hapus {$stmtDelUsers->rowCount()} akun staff ekstra (kembali ke user bawaan)\n";
}

$extraPatientEmails = ['dewi.lestari@example.com', 'kevin.wijaya@example.com'];
$extraNoRms = ['RM-2026-0007', 'RM-2026-0008', 'RM-2026-0009'];
$stmtDelPas = $pdo->prepare("DELETE FROM pasien WHERE no_rm IN (?, ?, ?)");
$stmtDelPas->execute($extraNoRms);
$stmtDelAkun = $pdo->prepare("DELETE FROM akun_pasien WHERE email IN (?, ?)");
$stmtDelAkun->execute($extraPatientEmails);
if (($stmtDelPas->rowCount() + $stmtDelAkun->rowCount()) > 0) {
    $applied += $stmtDelPas->rowCount() + $stmtDelAkun->rowCount();
    echo "[-] Hapus akun & profil pasien ekstra (kembali ke pasien bawaan)\n";
}

// =========================================================================
// 10. SEEDER DUMMY FLOW LENGKAP (PASIEN -> RESEPSIONIS -> 3 DOKTER -> APOTEKER -> KASIR -> ADMIN)
// =========================================================================
$today = date('Y-m-d');
$periodeNow = date('Y-m');
$tomorrow = date('Y-m-d', strtotime('+1 day'));
$in2Days = date('Y-m-d', strtotime('+2 days'));

// Pastikan shift kasir #6 (Cindy Claudia, id_pengguna=7) aktif hari ini
$pdo->prepare("
    UPDATE shift_kasir
    SET waktu_buka = CONCAT(?, ' 08:00:00'), status = 'buka'
    WHERE id_shift = 6 AND id_kasir = 7
")->execute([$today]);

$stmtFindRes = $pdo->prepare("SELECT id_reservasi FROM reservasi WHERE kode_booking = ? LIMIT 1");
$stmtInsRes = $pdo->prepare("
    INSERT INTO reservasi (kode_booking, id_pasien, nama_tamu, no_hp_tamu, id_dokter, id_layanan, tanggal, jam, keluhan, status, sumber, created_at)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
");
$stmtInsAnt = $pdo->prepare("
    INSERT INTO antrian (id_reservasi, id_dokter, tanggal, nomor_antrian, kode_antrian, kode_ruangan, nama_ruangan, prioritas, alasan_prioritas, status, waktu_checkin, waktu_panggil, waktu_mulai, waktu_selesai)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
");
$stmtInsRm = $pdo->prepare("
    INSERT INTO rekam_medis (id_antrian, id_pasien, id_dokter, tanggal_periksa, subjektif, objektif, asesmen, plan, catatan_khusus, created_at)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
");
$stmtInsDiag = $pdo->prepare("INSERT INTO rekam_diagnosis (id_rekam, kode_icd10) VALUES (?, ?)");
$stmtInsTind = $pdo->prepare("INSERT INTO rekam_tindakan (id_rekam, id_layanan, nomor_gigi, jumlah, tarif_saat_itu) VALUES (?, ?, ?, ?, ?)");
$stmtInsOdo  = $pdo->prepare("INSERT INTO odontogram (id_pasien, id_rekam, nomor_gigi, permukaan, kondisi) VALUES (?, ?, ?, ?, ?)");
$stmtInsTp   = $pdo->prepare("INSERT INTO treatment_plan (id_pasien, id_rekam, id_dokter, rencana, tanggal_kontrol_berikut, status) VALUES (?, ?, ?, ?, ?, 'direncanakan')");
$stmtInsRx   = $pdo->prepare("INSERT INTO resep (id_rekam, status, catatan_apoteker, created_at, updated_at) VALUES (?, ?, ?, ?, ?)");
$stmtInsRxD  = $pdo->prepare("INSERT INTO resep_detail (id_resep, id_obat, jumlah, dosis, aturan_pakai, lama_hari, catatan) VALUES (?, ?, ?, ?, ?, ?, ?)");
$stmtInsTag  = $pdo->prepare("
    INSERT INTO tagihan (id_antrian, id_pasien, biaya_konsultasi, biaya_tindakan, biaya_obat, biaya_admin, total_biaya, ditanggung_asuransi, ditanggung_pasien, status, created_at)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
");
$stmtInsTagD = $pdo->prepare("INSERT INTO tagihan_detail (id_tagihan, jenis, deskripsi, qty, harga, subtotal) VALUES (?, ?, ?, ?, ?, ?)");
$stmtInsPay  = $pdo->prepare("
    INSERT INTO pembayaran (id_tagihan, id_kasir, jumlah_dibayar, metode, tanggal_bayar, no_kuitansi, id_shift)
    VALUES (?, ?, ?, ?, ?, ?, ?)
");
$stmtInsNotif = $pdo->prepare("INSERT INTO pesan_notifikasi (id_pasien, judul, isi, status, tanggal_kirim) VALUES (?, ?, ?, 'belum_dibaca', ?)");

$rekamMapByKode = [];

// 10A. Alur End-to-End Lengkap untuk SEMUA 3 Dokter (Selesai Penuh, Di Apoteker/Kasir, Dipanggil, & Menunggu)
$flowScenarios = [
    // =====================================================================
    // DOKTER 1: drg. Budi Santoso, Sp.KG (Spesialis Konservasi - Ruang 1 / R1B)
    // =====================================================================
    [
        'kode' => 'FLW101', 'id_pasien' => 1, 'id_dokter' => 1, 'id_layanan' => 5,
        'tanggal' => $today, 'jam' => '09:00:00', 'sumber' => 'online', 'res_status' => 'selesai',
        'keluhan' => 'Gigi geraham kiri atas sering ngilu saat minum panas dan berdenyut di malam hari.',
        'antrian' => [1, 'R1B-001', 'R1', 'Ruang 1 (Konservasi)', 0, null, 'selesai', "{$today} 08:45:00", "{$today} 08:55:00", "{$today} 09:00:00", "{$today} 09:40:00"],
        'emr' => [
            'subjektif' => 'Pasien mengeluh nyeri berdenyut spontan pada gigi geraham kiri atas terutama saat malam hari dan minum hangat.',
            'objektif' => 'Gigi 26 karies profunda perforasi pulpa, tes perkusi (+), sondasi (+), mukosa sekitar normal.',
            'asesmen' => 'Pulpitis ireversibel simtomatik gigi 26 (K04.0)',
            'plan' => 'Open access, ekstirpasi pulpa, preparasi saluran akar tahap 1, dressing medikamen intrakanal + tumpatan sementara.',
            'catatan' => 'Kontrol tahap 2 dijadwalkan 7 hari lagi untuk obturasi saluran akar.',
            'waktu' => "{$today} 09:40:00",
            'icd10' => ['K04.0'],
            'tindakan' => [[5, '26', 1, 850000.00, 'Perawatan Saluran Akar (PSA) (Gigi #26)']],
            'odontogram' => [['26', 'oklusal', 'saluran_akar']],
            'plan_next' => ['Kontrol PSA tahap 2 & obturasi permanen saluran akar gigi 26', date('Y-m-d', strtotime('+7 days'))],
        ],
        'resep' => [
            'status' => 'selesai',
            'catatan' => 'Obat telah disiapkan dan diserahkan ke pasien beserta edukasi habiskan antibiotik.',
            'waktu' => "{$today} 09:45:00",
            'items' => [
                [1, 15, '500mg', '3x1 kaplet sesudah makan', 5, 'Habiskan antibiotik sesuai anjuran', 'Amoxicillin 500mg Kaplet', 1200.00],
                [2, 10, '500mg', '3x1 tablet bila nyeri sesudah makan', 3, 'Hentikan bila nyeri sudah reda', 'Asam Mefenamat 500mg Tablet', 1000.00],
            ],
        ],
        'tagihan' => ['asuransi' => 0.00, 'status' => 'lunas', 'waktu' => "{$today} 09:40:00"],
        'pembayaran' => ['no_kuitansi' => 'KW/202612/0002', 'metode' => 'qris', 'waktu' => "{$today} 09:50:00"],
        'notif' => ['Pembayaran Lunas & Kontrol Terjadwal', 'Terima kasih Bpk. Ahmad Dahlan! Kuitansi KW/202612/0002 (drg. Budi Santoso, Sp.KG) telah lunas dan obat sudah diserahkan. Jangan lupa kontrol PSA 7 hari lagi.'],
    ],
    [
        'kode' => 'FLW102', 'id_pasien' => 5, 'id_dokter' => 1, 'id_layanan' => 4,
        'tanggal' => $today, 'jam' => '10:00:00', 'sumber' => 'online', 'res_status' => 'selesai',
        'keluhan' => 'Gigi geraham kiri bawah terasa berlubang dan ngilu bila kemasukan makanan manis.',
        'antrian' => [2, 'R1B-002', 'R1', 'Ruang 1 (Konservasi)', 0, null, 'selesai', "{$today} 09:50:00", "{$today} 10:00:00", "{$today} 10:03:00", "{$today} 10:35:00"],
        'emr' => [
            'subjektif' => 'Pasien mengeluh gigi geraham kiri bawah berlubang dan ngilu ringan saat makan manis.',
            'objektif' => 'Gigi 36 karies dentin oklusal, sondasi (+), perkusi (-), vitalitas (+). TD 130/85 mmHg.',
            'asesmen' => 'Karies dentin gigi 36 (K02.1)',
            'plan' => 'Preparasi kavitas kelas I dan restorasi resin komposit nano-hybrid shade A2.',
            'catatan' => 'PERHATIAN: Pasien alergi Amoxicillin & Novalgin, riwayat hipertensi terkontrol.',
            'waktu' => "{$today} 10:35:00",
            'icd10' => ['K02.1'],
            'tindakan' => [[4, '36', 1, 350000.00, 'Penambalan Gigi Komposit Estetik (Gigi #36)']],
            'odontogram' => [['36', 'oklusal', 'tambalan']],
            'plan_next' => ['Evaluasi oklusi tambalan komposit gigi 36', date('Y-m-d', strtotime('+14 days'))],
        ],
        'resep' => [
            'status' => 'antrean',
            'catatan' => null,
            'waktu' => "{$today} 10:35:00",
            'items' => [
                [4, 9, '300mg', '3x1 kapsul sesudah makan', 3, 'Alternatif non-penisilin (alergi Amoxicillin)', 'Clindamycin 300mg Kapsul', 2800.00],
                [3, 10, '500mg', '3x1 tablet bila nyeri', 3, 'Aman untuk riwayat hipertensi', 'Paracetamol 500mg Tablet', 750.00],
            ],
        ],
        'tagihan' => ['asuransi' => 0.00, 'status' => 'belum_bayar', 'waktu' => "{$today} 10:35:00"],
        'pembayaran' => null,
        'notif' => ['Resep Sedang Diproses & Tagihan Siap', 'Pemeriksaan Bpk. Dedi Mulyadi bersama drg. Budi Santoso, Sp.KG selesai. Silakan menunggu panggilan apotek dan selesaikan pembayaran di kasir.'],
    ],
    [
        'kode' => 'FLW103', 'id_pasien' => 3, 'id_dokter' => 1, 'id_layanan' => 4,
        'tanggal' => $today, 'jam' => '11:00:00', 'sumber' => 'online', 'res_status' => 'check_in',
        'keluhan' => 'Tambalan lama pada gigi geraham kanan atas terasa mengganjal dan sedikit ngilu.',
        'antrian' => [3, 'R1B-003', 'R1', 'Ruang 1 (Konservasi)', 0, null, 'dipanggil', "{$today} 10:45:00", "{$today} 11:00:00", null, null],
        'emr' => null, 'resep' => null, 'tagihan' => null, 'pembayaran' => null, 'notif' => null,
    ],
    [
        'kode' => 'FLW104', 'id_pasien' => 1, 'id_dokter' => 1, 'id_layanan' => 3,
        'tanggal' => $today, 'jam' => '11:20:00', 'sumber' => 'walkin', 'res_status' => 'check_in',
        'keluhan' => 'Konsultasi pembuatan mahkota zirconia untuk gigi depan atas.',
        'antrian' => [4, 'R1B-004', 'R1', 'Ruang 1 (Konservasi)', 0, null, 'menunggu', "{$today} 11:05:00", null, null, null],
        'emr' => null, 'resep' => null, 'tagihan' => null, 'pembayaran' => null, 'notif' => null,
    ],

    // =====================================================================
    // DOKTER 2: drg. Siti Aminah (Dokter Gigi - Ruang 2 / R2S)
    // =====================================================================
    [
        'kode' => 'FLW201', 'id_pasien' => 3, 'id_dokter' => 2, 'id_layanan' => 1,
        'tanggal' => $today, 'jam' => '09:15:00', 'sumber' => 'online', 'res_status' => 'selesai',
        'keluhan' => 'Pembersihan karang gigi rutin 6 bulan dan tambal gigi premolar atas yang sedikit berlubang.',
        'antrian' => [1, 'R2S-001', 'R2', 'Ruang 2 (Dokter Gigi)', 0, null, 'selesai', "{$today} 09:05:00", "{$today} 09:15:00", "{$today} 09:18:00", "{$today} 09:48:00"],
        'emr' => [
            'subjektif' => 'Pasien ingin pembersihan karang gigi rutin serta mengeluhkan sedikit lubang pada gigi premolar kanan atas.',
            'objektif' => 'Kalkulus supragingiva regio anterior bawah, gingiva hiperemis ringan. Gigi 14 karies dentin mesial.',
            'asesmen' => 'Kalkulus saliva & gingivitis kronis (K03.6, K05.1) disertai karies dentin gigi 14 (K02.1)',
            'plan' => 'Scaling ultrasonik rahang atas-bawah + polishing, penambalan komposit estetik gigi 14, medikasi obat kumur & vitamin.',
            'catatan' => 'Riwayat gastritis/maag: diresepkan Vitamin C non-acidic.',
            'waktu' => "{$today} 09:48:00",
            'icd10' => ['K03.6', 'K05.1'],
            'tindakan' => [
                [1, 'Seluruh', 1, 250000.00, 'Scaling & Polishing (Pembersihan Karang Gigi)'],
                [4, '14', 1, 350000.00, 'Penambalan Gigi Komposit Estetik (Gigi #14)'],
            ],
            'odontogram' => [
                ['14', 'mesial', 'tambalan'],
                ['31', 'lingual', 'sehat'],
            ],
            'plan_next' => ['Kontrol kebersihan gusi & evaluasi tambalan komposit gigi 14', date('Y-m-d', strtotime('+14 days'))],
        ],
        'resep' => [
            'status' => 'selesai',
            'catatan' => 'Obat kumur antiseptik & Vitamin C non-acidic telah diserahkan kepada pasien.',
            'waktu' => "{$today} 09:52:00",
            'items' => [
                [9, 1, '10ml', 'Kumur 2x sehari pagi & malam selama 30 detik', 7, 'Jangan makan/minum 30 menit setelah berkumur', 'Chlorhexidine Gluconate 0.2% Gargle 150ml', 35000.00],
                [12, 10, '500mg', '1x1 tablet sesudah makan pagi', 10, 'Formula non-acidic aman untuk lambung', 'Vitamin C 500mg Non-Acidic Tablet', 1600.00],
            ],
        ],
        'tagihan' => ['asuransi' => 200000.00, 'status' => 'lunas', 'waktu' => "{$today} 09:48:00"],
        'pembayaran' => ['no_kuitansi' => 'KW/202612/0003', 'metode' => 'debit', 'waktu' => "{$today} 09:55:00"],
        'notif' => ['Pembayaran Lunas (Split-Bill Asuransi)', 'Terima kasih Ibu Rara Amelia! Kuitansi KW/202612/0003 bersama drg. Siti Aminah telah lunas dengan klaim asuransi Rp 200.000.'],
    ],
    [
        'kode' => 'FLW202', 'id_pasien' => 6, 'id_dokter' => 2, 'id_layanan' => 9,
        'tanggal' => $today, 'jam' => '10:15:00', 'sumber' => 'walkin', 'res_status' => 'selesai',
        'keluhan' => 'Gigi geraham belakang kanan bawah sisa akar dan sering terasa nyeri saat mengunyah.',
        'antrian' => [2, 'R2S-002', 'R2', 'Ruang 2 (Dokter Gigi)', 0, null, 'selesai', "{$today} 10:05:00", "{$today} 10:15:00", "{$today} 10:18:00", "{$today} 10:45:00"],
        'emr' => [
            'subjektif' => 'Pasien mengeluh sisa akar gigi belakang bawah kanan sering terasa mengganjal dan nyeri.',
            'objektif' => 'Gigi 48 sisa akar tanpa pembengkakan ekstraoral, perkusi (-), mukosa tenang.',
            'asesmen' => 'Kehilangan struktur mahkota / sisa akar gigi 48 indikasi ekstraksi (K08.1)',
            'plan' => 'Ekstraksi gigi 48 dengan anestesi lokal infiltrasi, tampon kasa steril, edukasi pasca pencabutan.',
            'catatan' => 'Riwayat maag: gunakan Paracetamol sebagai antinyeri.',
            'waktu' => "{$today} 10:45:00",
            'icd10' => ['K08.1'],
            'tindakan' => [[9, '48', 1, 300000.00, 'Pencabutan Gigi Dewasa Tanpa Komplikasi (Gigi #48)']],
            'odontogram' => [['48', 'seluruh', 'hilang']],
            'plan_next' => ['Kontrol penyembuhan soket bekas pencabutan gigi 48', date('Y-m-d', strtotime('+7 days'))],
        ],
        'resep' => [
            'status' => 'disiapkan',
            'catatan' => 'Sedang dikemas oleh apoteker beserta lembar instruksi pasca pencabutan.',
            'waktu' => "{$today} 10:46:00",
            'items' => [
                [5, 10, '500mg', '2x1 kapsul sesudah makan', 5, 'Habiskan antibiotik pasca pencabutan', 'Cefadroxil 500mg Kapsul', 2400.00],
                [3, 10, '500mg', '3x1 tablet bila nyeri sesudah makan', 3, 'Aman untuk riwayat maag', 'Paracetamol 500mg Tablet', 750.00],
            ],
        ],
        'tagihan' => ['asuransi' => 0.00, 'status' => 'belum_bayar', 'waktu' => "{$today} 10:45:00"],
        'pembayaran' => null,
        'notif' => null,
    ],
    [
        'kode' => 'FLW203', 'id_pasien' => 5, 'id_dokter' => 2, 'id_layanan' => 1,
        'tanggal' => $today, 'jam' => '11:10:00', 'sumber' => 'online', 'res_status' => 'check_in',
        'keluhan' => 'Pembersihan karang gigi rahang bawah dan konsultasi gusi bengkak ringan.',
        'antrian' => [3, 'R2S-003', 'R2', 'Ruang 2 (Dokter Gigi)', 1, 'Pasien Hipertensi / Prioritas', 'dipanggil', "{$today} 10:50:00", "{$today} 11:05:00", null, null],
        'emr' => null, 'resep' => null, 'tagihan' => null, 'pembayaran' => null, 'notif' => null,
    ],
    [
        'kode' => 'FLW204', 'id_pasien' => 3, 'id_dokter' => 2, 'id_layanan' => 3,
        'tanggal' => $today, 'jam' => '11:30:00', 'sumber' => 'online', 'res_status' => 'check_in',
        'keluhan' => 'Pemeriksaan gigi sensitif saat minum air dingin.',
        'antrian' => [4, 'R2S-004', 'R2', 'Ruang 2 (Dokter Gigi)', 0, null, 'menunggu', "{$today} 11:10:00", null, null, null],
        'emr' => null, 'resep' => null, 'tagihan' => null, 'pembayaran' => null, 'notif' => null,
    ],

    // =====================================================================
    // DOKTER 3: drg. Anita Wijaya, Sp.KGA (Spesialis Pedodonti - Ruang 3 / R3A)
    // =====================================================================
    [
        'kode' => 'FLW301', 'id_pasien' => 2, 'id_dokter' => 3, 'id_layanan' => 12,
        'tanggal' => $today, 'jam' => '09:30:00', 'sumber' => 'online', 'res_status' => 'selesai',
        'keluhan' => 'Perlindungan gigi geraham tetap anak (fissure sealant) & aplikasi fluoride.',
        'antrian' => [1, 'R3A-001', 'R3', 'Ruang 3 (Pedodonti)', 1, 'Pasien Anak-anak', 'selesai', "{$today} 09:20:00", "{$today} 09:28:00", "{$today} 09:32:00", "{$today} 10:00:00"],
        'emr' => [
            'subjektif' => 'Orang tua ingin pencegahan karies pada gigi geraham tetap pertama anak yang baru tumbuh.',
            'objektif' => 'Gigi 16 erupsi sempurna dengan pit & fissure dalam, white spot awal minimal, anak kooperatif.',
            'asesmen' => 'Karies awal enamel / pit fissure dalam gigi 16 (K02.0)',
            'plan' => 'Aplikasi fissure sealant resin flowable gigi 16 + topical fluoride varnish seluruh rahang.',
            'catatan' => 'Alergi Penisilin tercatat. Anak sangat berani, diberi poin gamifikasi Denta!',
            'waktu' => "{$today} 10:00:00",
            'icd10' => ['K02.0'],
            'tindakan' => [
                [12, '16', 1, 200000.00, 'Fissure Sealant Gigi Anak (Gigi #16)'],
                [2, 'Seluruh', 1, 150000.00, 'Topical Fluoride Application'],
            ],
            'odontogram' => [['16', 'oklusal', 'tambalan']],
            'plan_next' => ['Kontrol rutin gigi anak & evaluasi retensi fissure sealant', date('Y-m-d', strtotime('+30 days'))],
        ],
        'resep' => [
            'status' => 'selesai',
            'catatan' => 'Multivitamin anak telah diserahkan kepada orang tua pasien.',
            'waktu' => "{$today} 10:04:00",
            'items' => [
                [13, 10, '1 kaplet', '1x1 kaplet sesudah makan pagi', 10, 'Membantu pertumbuhan tulang & gigi anak', 'Caviplex Multivitamin Kaplet', 1400.00],
            ],
        ],
        'tagihan' => ['asuransi' => 0.00, 'status' => 'lunas', 'waktu' => "{$today} 10:00:00"],
        'pembayaran' => ['no_kuitansi' => 'KW/202612/0004', 'metode' => 'tunai', 'waktu' => "{$today} 10:08:00"],
        'notif' => ['Hebat, Kenzo Selesai Periksa & Lunas!', 'Kuitansi KW/202612/0004 bersama drg. Anita Wijaya, Sp.KGA telah lunas. Kenzo berhak menukar poin di menu Kartu Denta!'],
    ],
    [
        'kode' => 'FLW302', 'id_pasien' => 4, 'id_dokter' => 3, 'id_layanan' => 11,
        'tanggal' => $today, 'jam' => '10:20:00', 'sumber' => 'online', 'res_status' => 'selesai',
        'keluhan' => 'Gigi susu depan atas goyang karena gigi tetap sudah mulai tumbuh di belakangnya.',
        'antrian' => [2, 'R3A-002', 'R3', 'Ruang 3 (Pedodonti)', 1, 'Pasien Balita Pedodonti', 'selesai', "{$today} 10:10:00", "{$today} 10:20:00", "{$today} 10:24:00", "{$today} 10:42:00"],
        'emr' => [
            'subjektif' => 'Ibu pasien melaporkan gigi susu depan atas kiri goyang derajat 3 dan mengganggu saat makan.',
            'objektif' => 'Gigi 61 persistensi goyang derajat 3, resorpsi akar hampir sempurna, benih gigi 21 tampak erupsi.',
            'asesmen' => 'Persistensi gigi sulung 61 (K00.0)',
            'plan' => 'Ekstraksi gigi 61 dengan anestesi topikal gel rasa stroberi tanpa suntik.',
            'catatan' => 'Pasien anak kooperatif tanpa menangis.',
            'waktu' => "{$today} 10:42:00",
            'icd10' => ['K00.0'],
            'tindakan' => [[11, '61', 1, 150000.00, 'Pencabutan Gigi Susu Anak (Ekstraksi Sulung) (Gigi #61)']],
            'odontogram' => [['61', 'seluruh', 'hilang']],
            'plan_next' => ['Kontrol pertumbuhan gigi seri tetap anak', date('Y-m-d', strtotime('+21 days'))],
        ],
        'resep' => [
            'status' => 'antrean',
            'catatan' => null,
            'waktu' => "{$today} 10:42:00",
            'items' => [
                [10, 1, 'Oles tipis', 'Oleskan 3x sehari pada gusi bila terasa perih', 5, 'Oral gel aman untuk anak-anak', 'Aloclair Plus Oral Gel 8ml', 90000.00],
            ],
        ],
        'tagihan' => ['asuransi' => 0.00, 'status' => 'belum_bayar', 'waktu' => "{$today} 10:42:00"],
        'pembayaran' => null,
        'notif' => null,
    ],
    [
        'kode' => 'FLW303', 'id_pasien' => 2, 'id_dokter' => 3, 'id_layanan' => 2,
        'tanggal' => $today, 'jam' => '11:15:00', 'sumber' => 'online', 'res_status' => 'check_in',
        'keluhan' => 'Kontrol pertumbuhan gigi tetap depan dan pembersihan plak anak.',
        'antrian' => [3, 'R3A-003', 'R3', 'Ruang 3 (Pedodonti)', 1, 'Pasien Anak-anak', 'dipanggil', "{$today} 10:55:00", "{$today} 11:08:00", null, null],
        'emr' => null, 'resep' => null, 'tagihan' => null, 'pembayaran' => null, 'notif' => null,
    ],
    [
        'kode' => 'FLW304', 'id_pasien' => 4, 'id_dokter' => 3, 'id_layanan' => 12,
        'tanggal' => $today, 'jam' => '11:40:00', 'sumber' => 'online', 'res_status' => 'check_in',
        'keluhan' => 'Pemeriksaan gigi susu geraham bawah kanan & konsultasi sikat gigi.',
        'antrian' => [4, 'R3A-004', 'R3', 'Ruang 3 (Pedodonti)', 0, null, 'menunggu', "{$today} 11:15:00", null, null, null],
        'emr' => null, 'resep' => null, 'tagihan' => null, 'pembayaran' => null, 'notif' => null,
    ],
];

foreach ($flowScenarios as $sc) {
    $stmtFindRes->execute([$sc['kode']]);
    if ($stmtFindRes->fetchColumn()) {
        continue;
    }

    $createdAt = $sc['antrian'][7] ?? "{$sc['tanggal']} {$sc['jam']}";
    $stmtInsRes->execute([
        $sc['kode'], $sc['id_pasien'], null, null, $sc['id_dokter'], $sc['id_layanan'],
        $sc['tanggal'], $sc['jam'], $sc['keluhan'], $sc['res_status'], $sc['sumber'], $createdAt
    ]);
    $idRes = (int)$pdo->lastInsertId();

    [$noAnt, $kodeAnt, $kr, $nr, $prio, $alasanPrio, $antSt, $wCheck, $wCall, $wMulai, $wSelesai] = $sc['antrian'];
    $stmtInsAnt->execute([
        $idRes, $sc['id_dokter'], $sc['tanggal'], $noAnt, $kodeAnt, $kr, $nr,
        $prio, $alasanPrio, $antSt, $wCheck, $wCall, $wMulai, $wSelesai
    ]);
    $idAnt = (int)$pdo->lastInsertId();

    $biayaTindakan = 0.00;
    $biayaObat = 0.00;
    $idRekam = null;

    if (!empty($sc['emr'])) {
        $emr = $sc['emr'];
        $stmtInsRm->execute([
            $idAnt, $sc['id_pasien'], $sc['id_dokter'], $sc['tanggal'],
            $emr['subjektif'], $emr['objektif'], $emr['asesmen'], $emr['plan'], $emr['catatan'], $emr['waktu']
        ]);
        $idRekam = (int)$pdo->lastInsertId();
        $rekamMapByKode[$sc['kode']] = $idRekam;

        foreach ($emr['icd10'] as $kdIcd) {
            $stmtInsDiag->execute([$idRekam, $kdIcd]);
        }
        foreach ($emr['tindakan'] as [$idLay, $noGigi, $qty, $tarif, $_desc]) {
            $stmtInsTind->execute([$idRekam, $idLay, $noGigi, $qty, $tarif]);
            $biayaTindakan += ($qty * $tarif);
        }
        foreach ($emr['odontogram'] as [$gigi, $perm, $kond]) {
            $stmtInsOdo->execute([$sc['id_pasien'], $idRekam, $gigi, $perm, $kond]);
        }
        if (!empty($emr['plan_next'])) {
            $stmtInsTp->execute([$sc['id_pasien'], $idRekam, $sc['id_dokter'], $emr['plan_next'][0], $emr['plan_next'][1]]);
        }
    }

    if (!empty($sc['resep']) && $idRekam) {
        $rx = $sc['resep'];
        $stmtInsRx->execute([$idRekam, $rx['status'], $rx['catatan'], $rx['waktu'], $rx['waktu']]);
        $idResep = (int)$pdo->lastInsertId();
        foreach ($rx['items'] as [$idObat, $qty, $dosis, $aturan, $lama, $catObat, $_namaObat, $hargaJual]) {
            $stmtInsRxD->execute([$idResep, $idObat, $qty, $dosis, $aturan, $lama, $catObat]);
            $biayaObat += ($qty * $hargaJual);
        }
    }

    if (!empty($sc['tagihan'])) {
        $tg = $sc['tagihan'];
        $biayaKonsul = 50000.00;
        $biayaAdmin  = 15000.00;
        $totalBiaya  = $biayaKonsul + $biayaTindakan + $biayaObat + $biayaAdmin;
        $asuransi    = (float)$tg['asuransi'];
        $ditanggung  = max(0.00, $totalBiaya - $asuransi);

        $stmtInsTag->execute([
            $idAnt, $sc['id_pasien'], $biayaKonsul, $biayaTindakan, $biayaObat, $biayaAdmin,
            $totalBiaya, $asuransi, $ditanggung, $tg['status'], $tg['waktu']
        ]);
        $idTag = (int)$pdo->lastInsertId();

        $stmtInsTagD->execute([$idTag, 'konsultasi', 'Biaya Konsultasi & Dental Check-Up', 1, $biayaKonsul, $biayaKonsul]);
        if (!empty($sc['emr']['tindakan'])) {
            foreach ($sc['emr']['tindakan'] as [$_idLay, $_noGigi, $qty, $tarif, $desc]) {
                $stmtInsTagD->execute([$idTag, 'tindakan', $desc, $qty, $tarif, $qty * $tarif]);
            }
        }
        if (!empty($sc['resep']['items'])) {
            foreach ($sc['resep']['items'] as [$_idObat, $qty, $_d, $_a, $_l, $_c, $namaObat, $hargaJual]) {
                $stmtInsTagD->execute([$idTag, 'obat', $namaObat, $qty, $hargaJual, $qty * $hargaJual]);
            }
        }
        $stmtInsTagD->execute([$idTag, 'admin', 'Biaya Administrasi & Sterilisasi Alat', 1, $biayaAdmin, $biayaAdmin]);

        if (!empty($sc['pembayaran'])) {
            $pay = $sc['pembayaran'];
            $stmtChkKw = $pdo->prepare("SELECT id_pembayaran FROM pembayaran WHERE no_kuitansi = ? LIMIT 1");
            $stmtChkKw->execute([$pay['no_kuitansi']]);
            if (!$stmtChkKw->fetchColumn()) {
                $stmtInsPay->execute([$idTag, 7, $ditanggung, $pay['metode'], $pay['waktu'], $pay['no_kuitansi'], 6]);
            }
        }
    }

    if (!empty($sc['notif'])) {
        $stmtInsNotif->execute([$sc['id_pasien'], $sc['notif'][0], $sc['notif'][1], "{$today} 10:15:00"]);
    }

    $applied++;
    echo "[+] Tambah alur dummy {$sc['kode']} (Dokter #{$sc['id_dokter']}, {$kodeAnt}, status: {$antSt})\n";
}

// 10B. Booking Siap Check-In QR Hari Ini (CHK101, CHK201, CHK301) & Booking Menunggu Konfirmasi (REQ101, REQ201, REQ301)
$extraBookings = [
    ['CHK101', 1, null, null, 1, 5, $today,    '13:30:00', 'Kontrol lanjutan perawatan saluran akar', 'dikonfirmasi', 'online'],
    ['CHK201', 6, null, null, 2, 1, $today,    '15:30:00', 'Pembersihan karang gigi rutin semester ini', 'dikonfirmasi', 'online'],
    ['CHK301', 4, null, null, 3, 2, $today,    '15:00:00', 'Aplikasi topical fluoride berkala untuk anak', 'dikonfirmasi', 'online'],
    ['REQ101', 5, null, null, 1, 6, $in2Days,  '10:00:00', 'Konsultasi pemasangan mahkota zirconia geraham bawah', 'menunggu', 'online'],
    ['REQ201', null, 'Ibu Nadia Kusuma', '081399887766', 2, 1, $tomorrow, '10:30:00', 'Pasien baru ingin scaling & pemeriksaan menyeluruh', 'menunggu', 'online'],
    ['REQ301', 2, null, null, 3, 11, $tomorrow, '16:00:00', 'Gigi susu geraham bawah mulai goyang saat makan', 'menunggu', 'online'],
];
foreach ($extraBookings as [$kode, $idPas, $namaTamu, $hpTamu, $idDok, $idLay, $tgl, $jam, $keluhan, $st, $sumber]) {
    $stmtFindRes->execute([$kode]);
    if (!$stmtFindRes->fetchColumn()) {
        $stmtInsRes->execute([$kode, $idPas, $namaTamu, $hpTamu, $idDok, $idLay, $tgl, $jam, $keluhan, $st, $sumber, "{$today} 08:30:00"]);
        $applied++;
        echo "[+] Tambah booking dummy {$kode} (Dokter #{$idDok}, status: {$st})\n";
    }
}

// 10C. Dummy Stock Opname untuk Apoteker (riwayat audit stok fisik vs sistem)
$stmtChkOpname = $pdo->prepare("SELECT id_opname FROM stock_opname WHERE catatan LIKE '%Audit rutin stok obat%' LIMIT 1");
$stmtChkOpname->execute();
if (!$stmtChkOpname->fetchColumn()) {
    $pdo->prepare("INSERT INTO stock_opname (id_pengguna, tanggal, catatan, created_at) VALUES (6, ?, 'Audit rutin stok obat & BMHP shift pagi (seluruh item sesuai fisik).', ?)")
        ->execute([$today, "{$today} 08:20:00"]);
    $idOpname = (int)$pdo->lastInsertId();
    $stmtInsOpD = $pdo->prepare("INSERT INTO stock_opname_detail (id_opname, jenis, id_item, stok_sistem, stok_fisik, selisih, keterangan) VALUES (?, ?, ?, ?, ?, ?, ?)");
    $stmtInsOpD->execute([$idOpname, 'obat', 1, 450, 450, 0, 'sesuai']);
    $stmtInsOpD->execute([$idOpname, 'obat', 3, 1200, 1200, 0, 'sesuai']);
    $stmtInsOpD->execute([$idOpname, 'supply', 1, 30, 30, 0, 'sesuai']);
    $applied++;
    echo "[+] Tambah riwayat Stock Opname dummy Apoteker (#{$idOpname})\n";
}

// 10D. Dummy Komplain / Catatan Transparansi Fee Dokter <-> Admin
$stmtChkKomp = $pdo->prepare("SELECT COUNT(*) FROM fee_komplain WHERE periode_bulan = ?");
$stmtChkKomp->execute([$periodeNow]);
if ((int)$stmtChkKomp->fetchColumn() === 0) {
    // Cari id_rekam terbaru milik drg_siti & drg_budi di periode ini
    $rmSiti = $rekamMapByKode['FLW201'] ?? (int)$pdo->query("SELECT id_rekam FROM rekam_medis WHERE id_dokter = 2 ORDER BY id_rekam DESC LIMIT 1")->fetchColumn();
    $rmBudi = $rekamMapByKode['FLW101'] ?? (int)$pdo->query("SELECT id_rekam FROM rekam_medis WHERE id_dokter = 1 ORDER BY id_rekam DESC LIMIT 1")->fetchColumn();

    $stmtInsKomp = $pdo->prepare("
        INSERT INTO fee_komplain (id_dokter, periode_bulan, id_rekam, pesan, status, balasan_admin, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ");
    $stmtInsKomp->execute([
        2, $periodeNow, $rmSiti ?: null,
        'Mohon konfirmasi apakah tindakan Penambalan Komposit Gigi #14 (Ibu Rara Amelia, split-bill asuransi) sudah terhitung penuh dalam omset fee periode ini.',
        'menunggu', null, "{$today} 10:25:00"
    ]);
    $stmtInsKomp->execute([
        1, $periodeNow, $rmBudi ?: null,
        'Konfirmasi nominal jasa tindakan PSA Gigi #26 (Bpk. Ahmad Dahlan) apakah sudah masuk rekap Desember.',
        'ditanggapi',
        'Sudah diverifikasi bagian keuangan: tindakan PSA Rp 850.000 (kuitansi KW/202612/0002) telah masuk otomatis pada perhitungan fee 45%.',
        "{$today} 10:15:00"
    ]);
    $applied += 2;
    echo "[+] Tambah 2 catatan transparansi fee_komplain (menunggu & ditanggapi)\n";
}

// Perbarui total_sistem shift aktif kasir #6 agar akurat dengan seluruh pembayaran di shift #6
$totShift6 = (float)$pdo->query("SELECT COALESCE(SUM(jumlah_dibayar), 0) FROM pembayaran WHERE id_shift = 6")->fetchColumn();
$pdo->prepare("UPDATE shift_kasir SET total_sistem = ?, total_fisik = ?, selisih = 0.00 WHERE id_shift = 6")
    ->execute([$totShift6, $totShift6]);

// 11. Tabel Event Klinik & Log Blast Email/Notifikasi
$hasEventTbl = db_has_table($pdo, 'event_klinik');
$hasBlastTbl = db_has_table($pdo, 'event_blast_log');
ensure_event_tables($pdo);
if (!$hasEventTbl || !$hasBlastTbl) {
    $applied++;
    echo "[+] Buat tabel event_klinik & event_blast_log\n";
}
if ((int)$pdo->query("SELECT COUNT(*) FROM event_klinik WHERE status = 'selesai'")->fetchColumn() === 0) {
    $pdo->prepare("
        INSERT INTO event_klinik
            (judul, kategori, deskripsi, tanggal_event, jam_mulai, jam_selesai, lokasi, kuota, gambar, cta_label, cta_url, status)
        VALUES
            (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, 'selesai')
    ")->execute([
        'Seminar Kesehatan Gusi & Senyum Sehat Keluarga',
        'Seminar & Edukasi',
        'Sesi edukasi interaktif bersama dokter gigi DENTARA mengenai pencegahan radang gusi, perawatan kesehatan mulut keluarga, serta konsultasi tanya-jawab langsung.',
        date('Y-m-d', strtotime('-10 days')),
        '09:00:00',
        '12:00:00',
        'Ruang Edukasi DENTARA Dago',
        45,
        'assets/img/artikel/artikel-saluran-akar.jpg',
        'Daftar Event'
    ]);
    $applied++;
    echo "[+] Tambah 1 contoh Event Selesai (arsip)\n";
}

// 12. Tabel Rating Kunjungan & Keluhan Dokter (Privat Admin)
$hasRatingTbl  = db_has_table($pdo, 'rating_kunjungan');
$hasKeluhanTbl = db_has_table($pdo, 'keluhan_dokter');
ensure_rating_keluhan_tables($pdo);
if (!$hasRatingTbl || !$hasKeluhanTbl) {
    $applied++;
    echo "[+] Buat tabel rating_kunjungan & keluhan_dokter\n";
}

echo "\n=== SINKRONISASI SELESAI (Total perubahan diterapkan: {$applied}) ===\n";
