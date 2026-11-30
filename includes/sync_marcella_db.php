<?php
/**
 * DENTARA - Synchronize Data from Marcella's Repository into Active DB
 * File: includes/sync_marcella_db.php
 */

require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/helpers.php';

echo "=== MEMULAI SINKRONISASI DATABASE DARI REPO MARCELLA KE DENTARA ===\n\n";

$changes = [];

// -------------------------------------------------------------
// 1. SINKRONISASI LAYANAN (TREATMENTS)
// -------------------------------------------------------------
$new_treatments = [
    [
        'nama_layanan'   => 'Penambalan Glass Ionomer Cement (GIC)',
        'kategori'       => 'Konservasi',
        'deskripsi'      => 'Restorasi tambalan GIC pelepasan fluor untuk karies servikal leher gigi atau gigi anak.',
        'estimasi_menit' => 30,
        'tarif_awal'     => 200000.00,
        'gambar'         => 'assets/img/layanan_gic.jpg',
        'status'         => 'aktif'
    ],
    [
        'nama_layanan'   => 'Obturasi Saluran Akar (Pengisian Saluran Akar)',
        'kategori'       => 'Konservasi',
        'deskripsi'      => 'Pengisian permanen saluran akar gigi steril dengan guttapercha dan sealer endodontik.',
        'estimasi_menit' => 45,
        'tarif_awal'     => 300000.00,
        'gambar'         => 'assets/img/layanan_obturasi.jpg',
        'status'         => 'aktif'
    ],
    [
        'nama_layanan'   => 'Pencabutan Gigi Permanen dengan Penyulit / Sisa Akar',
        'kategori'       => 'Bedah',
        'deskripsi'      => 'Ekstraksi gigi tetap dengan pemisahan akar (separasi) atau pengangkatan sisa akar fraktur.',
        'estimasi_menit' => 45,
        'tarif_awal'     => 400000.00,
        'gambar'         => 'assets/img/layanan_cabut_penyulit.jpg',
        'status'         => 'aktif'
    ],
    [
        'nama_layanan'   => 'Bleaching Gigi In-Office (Pemutihan Gigi Profesional)',
        'kategori'       => 'Konservasi',
        'deskripsi'      => 'Pemutihan gigi estetik menggunakan cold light lamp dan hidrogen peroksida 2 rahang.',
        'estimasi_menit' => 60,
        'tarif_awal'     => 1800000.00,
        'gambar'         => 'assets/img/layanan_bleaching.jpg',
        'status'         => 'aktif'
    ]
];

$stmt_check_lay = $pdo->prepare("SELECT id_layanan FROM layanan WHERE nama_layanan = ? LIMIT 1");
$stmt_ins_lay   = $pdo->prepare("
    INSERT INTO layanan (nama_layanan, kategori, deskripsi, estimasi_menit, tarif_awal, gambar, status)
    VALUES (?, ?, ?, ?, ?, ?, ?)
");

foreach ($new_treatments as $nt) {
    $stmt_check_lay->execute([$nt['nama_layanan']]);
    if (!$stmt_check_lay->fetch()) {
        $stmt_ins_lay->execute([
            $nt['nama_layanan'], $nt['kategori'], $nt['deskripsi'],
            $nt['estimasi_menit'], $nt['tarif_awal'], $nt['gambar'], $nt['status']
        ]);
        $msg = "[+] Menambahkan Layanan Baru: {$nt['nama_layanan']} (Tarif: Rp " . number_format($nt['tarif_awal'], 0, ',', '.') . ")";
        echo "$msg\n";
        $changes[] = $msg;
    }
}

// -------------------------------------------------------------
// 2. SINKRONISASI OBAT & DENTAL SUPPLY
// -------------------------------------------------------------
$new_medicines = [
    [
        'nama_obat'     => 'Ciprofloxacin 500mg Kaplet',
        'kategori'      => 'Antibiotik',
        'satuan'        => 'strip (10 tab)',
        'harga_beli'    => 12000.00,
        'harga_jual'    => 22000.00,
        'stok'          => 80,
        'stok_minimum'  => 15,
        'exp_date'      => '2027-05-15'
    ],
    [
        'nama_obat'     => 'Pehacain Ampul (Lidocaine 2% + Adrenaline)',
        'kategori'      => 'Lainnya',
        'satuan'        => 'ampul',
        'harga_beli'    => 8000.00,
        'harga_jual'    => 16000.00,
        'stok'          => 100,
        'stok_minimum'  => 30,
        'exp_date'      => '2027-10-15'
    ]
];

$stmt_check_obt = $pdo->prepare("SELECT id_obat FROM obat WHERE nama_obat = ? LIMIT 1");
$stmt_ins_obt   = $pdo->prepare("
    INSERT INTO obat (nama_obat, kategori, satuan, harga_beli, harga_jual, stok, stok_minimum, exp_date)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
");

foreach ($new_medicines as $nm) {
    $stmt_check_obt->execute([$nm['nama_obat']]);
    if (!$stmt_check_obt->fetch()) {
        $stmt_ins_obt->execute([
            $nm['nama_obat'], $nm['kategori'], $nm['satuan'],
            $nm['harga_beli'], $nm['harga_jual'], $nm['stok'], $nm['stok_minimum'], $nm['exp_date']
        ]);
        $msg = "[+] Menambahkan Obat Baru: {$nm['nama_obat']} (Kategori: {$nm['kategori']})";
        echo "$msg\n";
        $changes[] = $msg;
    }
}

// Dental supply: Kasa Steril 16x16
$stmt_check_sup = $pdo->prepare("SELECT id_supply FROM dental_supply WHERE nama_barang LIKE ? LIMIT 1");
$stmt_check_sup->execute(['%Kasa Steril%']);
if (!$stmt_check_sup->fetch()) {
    $stmt_ins_sup = $pdo->prepare("
        INSERT INTO dental_supply (nama_barang, satuan, stok, stok_minimum, exp_date)
        VALUES (?, ?, ?, ?, ?)
    ");
    $stmt_ins_sup->execute(['Kasa Steril 16x16 cm', 'pack', 75, 20, '2029-01-01']);
    $msg = "[+] Menambahkan Dental Supply: Kasa Steril 16x16 cm";
    echo "$msg\n";
    $changes[] = $msg;
}

// -------------------------------------------------------------
// 3. SINKRONISASI FAQ (FREQUENTLY ASKED QUESTIONS)
// -------------------------------------------------------------
$new_faqs = [
    [
        'pertanyaan' => 'Bagaimana cara mendaftar konsultasi di DENTARA?',
        'jawaban'    => 'Anda dapat mendaftar langsung secara online melalui menu Pendaftaran Online pada website DENTARA, atau langsung datang ke klinik (walk-in). Khusus reservasi online, Anda dapat memilih dokter dan estimasi waktu yang diinginkan.',
        'urutan'     => 1
    ],
    [
        'pertanyaan' => 'Apakah saya bisa memantau nomor antrean dari rumah?',
        'jawaban'    => 'Ya! DENTARA menyediakan fitur Live Queue Tracker yang memperbarui status antrean secara real-time. Anda cukup memasukkan nomor reservasi atau melihat display antrean hari ini.',
        'urutan'     => 2
    ],
    [
        'pertanyaan' => 'Apakah tindakan pencabutan gigi terasa sakit?',
        'jawaban'    => 'Tim dokter gigi kami menggunakan anestesi lokal berkualitas tinggi dengan teknik penyuntikan terkini yang meminimalkan rasa tidak nyaman selama prosedur berlangsung.',
        'urutan'     => 3
    ],
    [
        'pertanyaan' => 'Metode pembayaran apa saja yang diterima di DENTARA?',
        'jawaban'    => 'Kami menerima pembayaran tunai (cash), kartu debit semua bank, QRIS (GoPay, OVO, ShopeePay, BCA, dll.), dan transfer bank.',
        'urutan'     => 4
    ],
    [
        'pertanyaan' => 'Berapa kali sebaiknya saya melakukan pembersihan karang gigi (scaling)?',
        'jawaban'    => 'Persatuan Dokter Gigi menyarankan pembersihan karang gigi secara teratur setiap 6 bulan sekali untuk mencegah radang gusi, bau mulut, dan gigi goyang.',
        'urutan'     => 5
    ]
];

$stmt_check_faq = $pdo->prepare("SELECT id_faq FROM faq WHERE pertanyaan = ? LIMIT 1");
$stmt_ins_faq   = $pdo->prepare("INSERT INTO faq (pertanyaan, jawaban, urutan) VALUES (?, ?, ?)");

foreach ($new_faqs as $nf) {
    $stmt_check_faq->execute([$nf['pertanyaan']]);
    if (!$stmt_check_faq->fetch()) {
        $stmt_ins_faq->execute([$nf['pertanyaan'], $nf['jawaban'], $nf['urutan']]);
        $msg = "[+] Menambahkan FAQ Baru: \"{$nf['pertanyaan']}\"";
        echo "$msg\n";
        $changes[] = $msg;
    }
}

// -------------------------------------------------------------
// 4. SINKRONISASI PROMO BANNER
// -------------------------------------------------------------
$new_promos = [
    [
        'judul'          => 'Promo Scaling Sehat Akhir Tahun: Diskon 20%',
        'deskripsi'      => 'Dapatkan pembersihan karang gigi lengkap (Rahang Atas & Bawah) dengan potongan 20% khusus reservasi online di website DENTARA!',
        'gambar'         => 'assets/img/promo_scaling.jpg',
        'status'         => 'aktif',
        'tanggal_mulai'  => date('Y-11-01'),
        'tanggal_selesai'=> date('Y-12-31')
    ],
    [
        'judul'          => 'Paket Senyum Cerah (Bleaching Gigi In-Office)',
        'deskripsi'      => 'Gigi putih berkilau natural dalam 1 kali kunjungan dengan teknologi cold light aman & nyaman.',
        'gambar'         => 'assets/img/promo_bleaching.jpg',
        'status'         => 'aktif',
        'tanggal_mulai'  => date('Y-11-15'),
        'tanggal_selesai'=> date('Y-12-31')
    ],
    [
        'judul'          => 'Pemeriksaan Gigi Rutin & Konsultasi Gratis Hari Sabtu',
        'deskripsi'      => 'Bebas biaya konsultasi setiap hari Sabtu bersama tim dokter gigi DENTARA. Kuota terbatas 10 pasien per sesi.',
        'gambar'         => 'assets/img/promo_sabtu.jpg',
        'status'         => 'aktif',
        'tanggal_mulai'  => date('Y-11-01'),
        'tanggal_selesai'=> date('Y-12-31')
    ]
];

$stmt_check_prm = $pdo->prepare("SELECT id_promo FROM promo_banner WHERE judul = ? LIMIT 1");
$stmt_ins_prm   = $pdo->prepare("
    INSERT INTO promo_banner (judul, deskripsi, gambar, status, tanggal_mulai, tanggal_selesai)
    VALUES (?, ?, ?, ?, ?, ?)
");

foreach ($new_promos as $np) {
    $stmt_check_prm->execute([$np['judul']]);
    if (!$stmt_check_prm->fetch()) {
        $stmt_ins_prm->execute([
            $np['judul'], $np['deskripsi'], $np['gambar'],
            $np['status'], $np['tanggal_mulai'], $np['tanggal_selesai']
        ]);
        $msg = "[+] Menambahkan Banner Promo Baru: \"{$np['judul']}\"";
        echo "$msg\n";
        $changes[] = $msg;
    }
}

// Catat ke log aktivitas
if (!empty($changes)) {
    try {
        catat_log($pdo, 'Sync Repo Marcella', 'Berhasil menyinkronkan ' . count($changes) . ' data master dari repository upstream.');
    } catch (Exception $e) {}
}

echo "\n=== SINKRONISASI SELESAI DENGAN SUKSES! TOTAL PERUBAHAN: " . count($changes) . " ITEM ===\n";

