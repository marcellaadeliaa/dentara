<?php
/**
 * DENTARA - Portal Dokter: Pemeriksaan Lengkap & Rekam Medis Elektronik (EMR)
 * File: dokter/pemeriksaan.php
 */

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout_staff.php';

require_role(['dokter', 'admin']);

$user = current_user();
$is_admin = (($user['role'] ?? '') === 'admin');
$id_dokter = $is_admin ? 0 : (int)($user['id_dokter'] ?? 0);
$id_antrian = (int)($_GET['id_antrian'] ?? 0);

if (!$id_antrian) {
    // Jika tidak ada ID antrian di URL, arahkan ke antrean aktif pertama milik dokter hari ini
    if ($is_admin) {
        $stmt_def = $pdo->query("
            SELECT id_antrian FROM antrian 
            WHERE tanggal = CURRENT_DATE() 
              AND status IN ('diperiksa', 'dipanggil', 'menunggu', 'ditunda')
            ORDER BY FIELD(status, 'diperiksa', 'dipanggil', 'menunggu', 'ditunda') ASC,
                     prioritas DESC, nomor_antrian ASC 
            LIMIT 1
        ");
        $def_antrian = $stmt_def->fetchColumn();
    } else {
        $stmt_def = $pdo->prepare("
            SELECT id_antrian FROM antrian 
            WHERE id_dokter = ? AND tanggal = CURRENT_DATE() 
              AND status IN ('diperiksa', 'dipanggil', 'menunggu', 'ditunda')
            ORDER BY FIELD(status, 'diperiksa', 'dipanggil', 'menunggu', 'ditunda') ASC,
                     prioritas DESC, nomor_antrian ASC 
            LIMIT 1
        ");
        $stmt_def->execute([$id_dokter]);
        $def_antrian = $stmt_def->fetchColumn();
    }

    if ($def_antrian) {
        header('Location: ' . base_url('dokter/pemeriksaan.php?id_antrian=' . $def_antrian));
        exit;
    }

    set_flash('info', 'Belum Ada Antrean', 'Belum ada antrean pasien untuk diperiksa hari ini.');
    header('Location: ' . base_url('dokter/panel_antrian.php'));
    exit;
}

// Ambil data antrean, pasien, dan reservasi
$stmt = $pdo->prepare("
    SELECT a.*, r.kode_booking, r.keluhan, r.id_layanan as default_layanan,
           p.*, 
           w.nama_wali, w.hubungan as hubungan_wali, w.kontak as kontak_wali
    FROM antrian a
    JOIN reservasi r ON a.id_reservasi = r.id_reservasi
    JOIN pasien p ON r.id_pasien = p.id_pasien
    LEFT JOIN wali_pasien w ON p.id_pasien = w.id_pasien
    WHERE a.id_antrian = ?
");
$stmt->execute([$id_antrian]);
$antrian = $stmt->fetch();

if (!$antrian) {
    header('Location: ' . base_url('dokter/panel_antrian.php'));
    exit;
}

if (!$is_admin && $id_dokter > 0 && (int)$antrian['id_dokter'] !== $id_dokter) {
    set_flash('error', 'Akses Ditolak', 'Antrean tersebut terdaftar untuk dokter lain.');
    header('Location: ' . base_url('dokter/panel_antrian.php'));
    exit;
}

$id_dokter_rekam = $is_admin ? (int)$antrian['id_dokter'] : ($id_dokter ?: (int)$antrian['id_dokter']);
$id_pasien = (int)$antrian['id_pasien'];

// Ambil riwayat odontogram terakhir pasien ini
$stmt_odonto = $pdo->prepare("SELECT nomor_gigi, permukaan, kondisi FROM odontogram WHERE id_pasien = ?");
$stmt_odonto->execute([$id_pasien]);
$existing_odonto = [];
foreach ($stmt_odonto->fetchAll() as $row) {
    $existing_odonto[$row['nomor_gigi']][$row['permukaan']] = $row['kondisi'];
}

// Ambil master layanan untuk tindakan
$stmt_lay = $pdo->query("SELECT id_layanan, nama_layanan, kategori, tarif_awal FROM layanan WHERE status = 'aktif' ORDER BY kategori ASC, nama_layanan ASC");
$master_layanan = $stmt_lay->fetchAll();

// Ambil master obat untuk dropdown resep dokter (tampilkan semua dengan stok terkini)
$stmt_obat = $pdo->query("SELECT id_obat, nama_obat, kategori, satuan, harga_jual, stok FROM obat ORDER BY (stok > 0) DESC, nama_obat ASC");
$master_obat = $stmt_obat->fetchAll();

// Ambil pengaturan biaya konsultasi & admin klinik
$stmt_k = $pdo->query("SELECT biaya_konsultasi, biaya_admin FROM pengaturan_klinik LIMIT 1");
$klinik_cfg = $stmt_k->fetch() ?: ['biaya_konsultasi' => 50000, 'biaya_admin' => 15000];

// ====================================================================
// HANDLE POST: SELESAI PEMERIKSAAN (DB TRANSACTION MENYELURUH)
// ====================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        set_flash('error', 'Token Kedaluwarsa', 'Silakan ulangi pengiriman formulir.');
        header('Location: ' . base_url('dokter/pemeriksaan.php?id_antrian=' . $id_antrian));
        exit;
    }

    try {
        $pdo->beginTransaction();

        $subjektif = trim($_POST['subjektif'] ?? '');
        $objektif  = trim($_POST['objektif'] ?? '');
        $asesmen   = trim($_POST['asesmen'] ?? '');
        $plan      = trim($_POST['plan'] ?? '');
        $catatan   = trim($_POST['catatan_khusus'] ?? '');

        // 1. Simpan Rekam Medis Utama
        $stmt_rm = $pdo->prepare("
            INSERT INTO rekam_medis (id_antrian, id_pasien, id_dokter, tanggal_periksa, subjektif, objektif, asesmen, plan, catatan_khusus)
            VALUES (?, ?, ?, CURRENT_DATE(), ?, ?, ?, ?, ?)
        ");
        $stmt_rm->execute([$id_antrian, $id_pasien, $id_dokter_rekam, $subjektif, $objektif, $asesmen, $plan, $catatan]);
        $id_rekam = (int)$pdo->lastInsertId();

        // 2. Simpan Diagnosis ICD-10
        $icd10_codes = $_POST['icd10_codes'] ?? [];
        if (!empty($icd10_codes)) {
            $stmt_diag = $pdo->prepare("INSERT INTO rekam_diagnosis (id_rekam, kode_icd10) VALUES (?, ?)");
            foreach ($icd10_codes as $code) {
                if ($code) $stmt_diag->execute([$id_rekam, trim($code)]);
            }
        }

        // 3. Simpan Tindakan Medis & Hitung Total Tindakan
        $tindakan_ids    = $_POST['tindakan_id'] ?? [];
        $tindakan_gigis  = $_POST['tindakan_gigi'] ?? [];
        $tindakan_qtys   = $_POST['tindakan_qty'] ?? [];
        $tindakan_tarifs = $_POST['tindakan_tarif'] ?? [];

        $total_biaya_tindakan = 0;
        $items_tindakan = [];

        if (!empty($tindakan_ids)) {
            $stmt_act = $pdo->prepare("
                INSERT INTO rekam_tindakan (id_rekam, id_layanan, nomor_gigi, jumlah, tarif_saat_itu)
                VALUES (?, ?, ?, ?, ?)
            ");
            for ($i = 0; $i < count($tindakan_ids); $i++) {
                $id_lay = (int)$tindakan_ids[$i];
                if (!$id_lay) continue;

                $gigi  = trim($tindakan_gigis[$i] ?? '');
                $qty   = max(1, (int)($tindakan_qtys[$i] ?? 1));
                $tarif = (float)($tindakan_tarifs[$i] ?? 0);
                $subtotal = $qty * $tarif;
                $total_biaya_tindakan += $subtotal;

                $stmt_act->execute([$id_rekam, $id_lay, $gigi ?: null, $qty, $tarif]);

                // Simpan nama layanan untuk auto-billing
                $stmt_lay_name = $pdo->prepare("SELECT nama_layanan FROM layanan WHERE id_layanan = ?");
                $stmt_lay_name->execute([$id_lay]);
                $nama_lay = $stmt_lay_name->fetchColumn();

                $items_tindakan[] = [
                    'deskripsi' => $nama_lay . ($gigi ? " (Gigi #{$gigi})" : ''),
                    'qty'       => $qty,
                    'harga'     => $tarif,
                    'subtotal'  => $subtotal
                ];
            }
        }

        // 4. Simpan State Odontogram
        $odonto_json = $_POST['odontogram_state'] ?? '{}';
        $odonto_arr = json_decode($odonto_json, true);
        if (is_array($odonto_arr) && !empty($odonto_arr)) {
            // Hapus snapshot sebelumnya untuk pasien ini
            $stmt_del_od = $pdo->prepare("DELETE FROM odontogram WHERE id_pasien = ?");
            $stmt_del_od->execute([$id_pasien]);

            $stmt_ins_od = $pdo->prepare("
                INSERT INTO odontogram (id_pasien, id_rekam, nomor_gigi, permukaan, kondisi)
                VALUES (?, ?, ?, ?, ?)
            ");
            foreach ($odonto_arr as $toothNum => $surfaces) {
                if (!is_array($surfaces)) continue;
                foreach ($surfaces as $surfName => $cond) {
                    $stmt_ins_od->execute([$id_pasien, $id_rekam, (string)$toothNum, (string)$surfName, (string)$cond]);
                }
            }
        }

        // 5. Simpan E-Prescription (Resep Obat) dengan Validasi Stok Ketat
        $resep_obats        = $_POST['resep_obat_id'] ?? [];
        $resep_qtys         = $_POST['resep_qty'] ?? [];
        $resep_dosis        = $_POST['resep_dosis'] ?? [];
        $resep_signas       = $_POST['resep_signa'] ?? [];
        $resep_frekuensis   = $_POST['resep_frekuensi'] ?? [];
        $resep_takarans     = $_POST['resep_takaran'] ?? [];
        $resep_waktus       = $_POST['resep_waktu'] ?? [];
        $resep_waktu_custom = $_POST['resep_waktu_custom'] ?? [];
        $resep_haris        = $_POST['resep_lama_hari'] ?? [];
        $resep_catatans     = $_POST['resep_catatan'] ?? [];

        $total_biaya_obat = 0;
        $items_obat = [];
        $rx_rows = [];
        $obat_totals = [];

        for ($j = 0; $j < count($resep_obats); $j++) {
            $id_ob = (int)$resep_obats[$j];
            if (!$id_ob) continue;

            $q_rx     = max(1, (int)($resep_qtys[$j] ?? 1));
            $dosis    = trim((string)($resep_dosis[$j] ?? ''));
            $signa    = trim((string)($resep_signas[$j] ?? ''));
            $frek     = trim((string)($resep_frekuensis[$j] ?? ''));
            $takaran  = (float)($resep_takarans[$j] ?? 1);
            if ($takaran <= 0) $takaran = 1;
            $waktu    = trim((string)($resep_waktus[$j] ?? ''));
            $waktu_c  = trim((string)($resep_waktu_custom[$j] ?? ''));
            $lama_raw = trim((string)($resep_haris[$j] ?? ''));
            $lama     = ($lama_raw !== '' && (int)$lama_raw > 0) ? (int)$lama_raw : null;
            $cat_obat = trim((string)($resep_catatans[$j] ?? ''));

            $rx_rows[] = [
                'id_obat'      => $id_ob,
                'jumlah'       => $q_rx,
                'dosis'        => $dosis,
                'signa'        => $signa,
                'frekuensi'    => $frek,
                'takaran'      => $takaran,
                'waktu'        => $waktu === 'custom' ? $waktu_c : $waktu,
                'lama_hari'    => $lama,
                'catatan'      => $cat_obat !== '' ? mb_substr($cat_obat, 0, 255) : null
            ];
            $obat_totals[$id_ob] = ($obat_totals[$id_ob] ?? 0) + $q_rx;
        }

        if (!empty($rx_rows)) {
            $obat_cache = [];
            $stmt_ob_lock = $pdo->prepare("SELECT id_obat, nama_obat, satuan, harga_jual, stok FROM obat WHERE id_obat = ? FOR UPDATE");
            foreach ($obat_totals as $id_ob => $total_req) {
                $stmt_ob_lock->execute([$id_ob]);
                $ob_info = $stmt_ob_lock->fetch();
                if (!$ob_info) {
                    throw new Exception("Data obat #$id_ob tidak ditemukan.");
                }
                if ($total_req > (int)$ob_info['stok']) {
                    throw new Exception("Stok {$ob_info['nama_obat']} tidak mencukupi (tersedia {$ob_info['stok']} {$ob_info['satuan']}, diminta {$total_req} {$ob_info['satuan']}). Gunakan sisa stok yang tersedia dan tuliskan catatan untuk membeli sisanya di apotek lain.");
                }
                $obat_cache[$id_ob] = $ob_info;
            }

            $stmt_rx = $pdo->prepare("INSERT INTO resep (id_rekam, status) VALUES (?, 'antrean')");
            $stmt_rx->execute([$id_rekam]);
            $id_resep = (int)$pdo->lastInsertId();

            $stmt_rxd = $pdo->prepare("
                INSERT INTO resep_detail (id_resep, id_obat, jumlah, dosis, aturan_pakai, lama_hari, catatan)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");

            $formatTakaranLabel = static function(float $val): string {
                if (abs($val - 0.25) < 0.01) return '¼';
                if (abs($val - 0.5) < 0.01)  return '½';
                if (abs($val - 1.5) < 0.01)  return '1½';
                return rtrim(rtrim(number_format($val, 2, '.', ''), '0'), '.');
            };

            foreach ($rx_rows as $rx) {
                $ob_info   = $obat_cache[$rx['id_obat']];
                $satuan_ob = $ob_info['satuan'] ?: 'Unit';
                $is_oral   = in_array(strtolower($satuan_ob), ['tablet', 'kaplet', 'kapsul', 'sachet'], true);

                // Fallback server-side untuk dosis dari kekuatan sediaan nama obat + takaran sekali minum
                $dosis_final = $rx['dosis'];
                if ($dosis_final === '') {
                    if (preg_match('/(\d+(?:[.,]\d+)?)\s*(mg|mcg|g|gr|ml|%)/i', $ob_info['nama_obat'], $m_str)) {
                        $base_val  = (float)str_replace(',', '.', $m_str[1]);
                        $base_unit = $m_str[2];
                        if ($is_oral && in_array(strtolower($base_unit), ['mg', 'mcg', 'g', 'gr'], true) && abs($rx['takaran'] - 1.0) >= 0.01) {
                            $eff = rtrim(rtrim(number_format($base_val * $rx['takaran'], 2, '.', ''), '0'), '.');
                            $dosis_final = "{$eff}{$base_unit} (" . $formatTakaranLabel($rx['takaran']) . " {$satuan_ob})";
                        } else {
                            $dosis_final = str_replace(',', '.', $m_str[1]) . $base_unit;
                        }
                    } else {
                        $dosis_final = $is_oral ? ($formatTakaranLabel($rx['takaran']) . " {$satuan_ob}") : $satuan_ob;
                    }
                }

                // Fallback server-side untuk aturan_pakai terstruktur
                $signa_final = $rx['signa'];
                if ($signa_final === '') {
                    $frek_val  = $rx['frekuensi'];
                    $waktu_val = $rx['waktu'];
                    if (ctype_digit($frek_val) && (int)$frek_val > 0) {
                        $prefix_signa = $is_oral
                            ? "{$frek_val}x" . $formatTakaranLabel($rx['takaran']) . " {$satuan_ob}"
                            : "{$frek_val}x sehari";
                        $signa_final = $waktu_val !== '' ? "{$prefix_signa}, " . lcfirst($waktu_val) : $prefix_signa;
                    } elseif ($frek_val === 'prn') {
                        $prefix_signa = $is_oral
                            ? "Bila perlu (" . $formatTakaranLabel($rx['takaran']) . " {$satuan_ob})"
                            : "Bila perlu";
                        $signa_final = $waktu_val !== '' ? "{$prefix_signa}, " . lcfirst($waktu_val) : $prefix_signa;
                    } elseif ($waktu_val !== '') {
                        $signa_final = $waktu_val;
                    } else {
                        $signa_final = 'Sesuai anjuran dokter';
                    }
                }

                $stmt_rxd->execute([
                    $id_resep,
                    $rx['id_obat'],
                    $rx['jumlah'],
                    mb_substr($dosis_final, 0, 50),
                    mb_substr($signa_final, 0, 100),
                    $rx['lama_hari'],
                    $rx['catatan']
                ]);

                $harga_ob = (float)$ob_info['harga_jual'];
                $sub_ob   = $rx['jumlah'] * $harga_ob;
                $total_biaya_obat += $sub_ob;
                $items_obat[] = [
                    'deskripsi' => $ob_info['nama_obat'] . " ({$rx['jumlah']} {$ob_info['satuan']})",
                    'qty'       => $rx['jumlah'],
                    'harga'     => $harga_ob,
                    'subtotal'  => $sub_ob
                ];
            }
        }

        // 6. Simpan Treatment Plan (Rencana Kontrol - Opsional, bisa anjuran saja atau langsung booking)
        $rencana_kontrol   = trim($_POST['treatment_plan_rencana'] ?? '');
        $tgl_kontrol       = trim($_POST['treatment_plan_tanggal'] ?? '');
        $jam_kontrol       = trim($_POST['treatment_plan_jam'] ?? '09:00:00');
        $auto_book_kontrol = !empty($_POST['treatment_plan_auto_book']);
        $auto_booking_info = null;

        if ($auto_book_kontrol && empty($tgl_kontrol)) {
            throw new Exception('Pilih Tanggal Konsultasi Selanjutnya jika mencentang opsi "Langsung Buatkan Booking Jadwal".');
        }

        if (!empty($rencana_kontrol) || !empty($tgl_kontrol)) {
            $rencana_final = $rencana_kontrol !== '' ? $rencana_kontrol : 'Kontrol lanjutan';
            $stmt_tp = $pdo->prepare("
                INSERT INTO treatment_plan (id_pasien, id_rekam, id_dokter, rencana, tanggal_kontrol_berikut, status)
                VALUES (?, ?, ?, ?, ?, 'direncanakan')
            ");
            $stmt_tp->execute([$id_pasien, $id_rekam, $id_dokter_rekam, $rencana_final, $tgl_kontrol ?: null]);
            $id_plan_new = (int)$pdo->lastInsertId();

            if ($auto_book_kontrol && !empty($tgl_kontrol)) {
                $auto_booking_info = buat_reservasi_pasien($pdo, [
                    'id_dokter'          => $id_dokter_rekam,
                    'id_pasien'          => $id_pasien,
                    'id_layanan'         => null,
                    'tanggal'            => $tgl_kontrol,
                    'jam'                => $jam_kontrol ?: '09:00:00',
                    'keluhan'            => 'Kontrol lanjutan: ' . $rencana_final,
                    'sumber'             => 'online',
                    'id_plan'            => $id_plan_new,
                    'skip_default_notif' => true,
                ]);

                kirim_notifikasi_pasien(
                    $pdo,
                    $id_pasien,
                    'Jadwal Kontrol Lanjutan Sudah Dibooking!',
                    "Dokter Anda telah menjadwalkan kontrol lanjutan pada " . tanggal_indo($tgl_kontrol, true) . " pukul " . substr($jam_kontrol ?: '09:00:00', 0, 5) . " WIB dengan Kode Booking: {$auto_booking_info['kode_booking']}. Rencana: {$rencana_final}."
                );
            } elseif (!empty($tgl_kontrol)) {
                kirim_notifikasi_pasien(
                    $pdo,
                    $id_pasien,
                    'Pengingat Kontrol Perawatan',
                    "Dokter Anda telah merencanakan kontrol lanjutan pada tanggal " . tanggal_indo($tgl_kontrol, true) . ". Rencana: {$rencana_final}. Anda dapat langsung melakukan booking melalui Portal Pasien."
                );
            } else {
                kirim_notifikasi_pasien(
                    $pdo,
                    $id_pasien,
                    'Rencana Kontrol Perawatan',
                    "Dokter Anda mencatat rencana kontrol lanjutan: {$rencana_final}. Silakan pilih tanggal dan booking melalui Portal Pasien saat siap."
                );
            }
        }

        // 7. Selesaikan Status Antrian & Reservasi
        $stmt_upd_ant = $pdo->prepare("UPDATE antrian SET status = 'selesai', waktu_selesai = CURRENT_TIMESTAMP WHERE id_antrian = ?");
        $stmt_upd_ant->execute([$id_antrian]);

        $stmt_upd_res = $pdo->prepare("UPDATE reservasi SET status = 'selesai' WHERE id_reservasi = ?");
        $stmt_upd_res->execute([(int)$antrian['id_reservasi']]);

        $stmt_upd_tp_done = $pdo->prepare("UPDATE treatment_plan SET status = 'selesai' WHERE id_reservasi = ?");
        $stmt_upd_tp_done->execute([(int)$antrian['id_reservasi']]);

        // 8. Berikan Poin Gamifikasi ke Pasien (+50 Poin, +1 Kunjungan)
        $stmt_gp = $pdo->prepare("
            INSERT INTO gamifikasi_poin (id_pasien, total_poin, jumlah_kunjungan_selesai)
            VALUES (?, 50, 1)
            ON DUPLICATE KEY UPDATE total_poin = total_poin + 50, jumlah_kunjungan_selesai = jumlah_kunjungan_selesai + 1
        ");
        $stmt_gp->execute([$id_pasien]);

        // 9. AUTO-BILLING ENGINE: Buat Tagihan Kasir Otomatis
        $biaya_konsul = (float)($klinik_cfg['biaya_konsultasi'] ?? 50000);
        $biaya_admin  = (float)($klinik_cfg['biaya_admin'] ?? 15000);
        $grand_total  = $biaya_konsul + $total_biaya_tindakan + $total_biaya_obat + $biaya_admin;

        $stmt_tag = $pdo->prepare("
            INSERT INTO tagihan (id_antrian, id_pasien, biaya_konsultasi, biaya_tindakan, biaya_obat, biaya_admin, total_biaya, ditanggung_asuransi, ditanggung_pasien, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, 0.00, ?, 'belum_bayar')
        ");
        $stmt_tag->execute([$id_antrian, $id_pasien, $biaya_konsul, $total_biaya_tindakan, $total_biaya_obat, $biaya_admin, $grand_total, $grand_total]);
        $id_tagihan = (int)$pdo->lastInsertId();

        // Rincian Tagihan Detail
        $stmt_td = $pdo->prepare("
            INSERT INTO tagihan_detail (id_tagihan, jenis, deskripsi, qty, harga, subtotal)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        // Konsultasi
        $stmt_td->execute([$id_tagihan, 'konsultasi', 'Biaya Konsultasi & Dental Check-Up', 1, $biaya_konsul, $biaya_konsul]);
        // Tindakan
        foreach ($items_tindakan as $it) {
            $stmt_td->execute([$id_tagihan, 'tindakan', $it['deskripsi'], $it['qty'], $it['harga'], $it['subtotal']]);
        }
        // Obat
        foreach ($items_obat as $io) {
            $stmt_td->execute([$id_tagihan, 'obat', $io['deskripsi'], $io['qty'], $io['harga'], $io['subtotal']]);
        }
        // Admin
        $stmt_td->execute([$id_tagihan, 'admin', 'Biaya Administrasi & Sterilisasi Alat', 1, $biaya_admin, $biaya_admin]);

        $pdo->commit();

        catat_log($pdo, 'EMR_SELESAI', "Menyelesaikan pemeriksaan pasien #{$id_pasien} ({$antrian['nama_pasien']}), EMR #{$id_rekam}, Tagihan #{$id_tagihan}");

        $pesan_sukses = "Rekam medis pasien {$antrian['nama_pasien']} berhasil disimpan dan tagihan telah diteruskan ke kasir.";
        if ($auto_booking_info) {
            $pesan_sukses .= " Jadwal kontrol berikutnya otomatis dibooking (Kode: {$auto_booking_info['kode_booking']}).";
        }
        set_flash('success', 'Pemeriksaan Selesai!', $pesan_sukses);
        header('Location: ' . base_url('dokter/panel_antrian.php'));
        exit;

    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        set_flash('error', 'Gagal Simpan EMR', $e->getMessage());
        header('Location: ' . base_url('dokter/pemeriksaan.php?id_antrian=' . $id_antrian));
        exit;
    }
}

render_staff_layout('Pemeriksaan Pasien EMR: ' . $antrian['nama_pasien'], function() use ($antrian, $existing_odonto, $master_layanan, $master_obat, $klinik_cfg, $id_dokter_rekam) {
    global $pdo;
    $klinik_cfg = $klinik_cfg ?? ['biaya_konsultasi' => 50000, 'biaya_admin' => 15000];
?>
<div class="fade-in">
    <!-- ALERT BANNER ALERGI BERKEDIP JIKA PASIEN PUNYA ALERGI / HIPERTENSI / DIABETES -->
    <?php if ($antrian['alergi_obat'] || $antrian['kondisi_medis']): ?>
    <div class="alert-flashing-danger mb-4">
        <i class="bx bxs-shield-x" style="font-size:26px;"></i>
        <div>
            <span style="font-size:15px; font-weight:800; display:block;">PERHATIAN MEDIS PENTING (ALERT SYSTEM):</span>
            <div style="font-size:14px; font-weight:600; margin-top:2px;">
                <?php if ($antrian['alergi_obat']): ?>
                    &bull; ALERGI OBAT / ANESTESI: <u style="color:#B91C1C;"><?= e($antrian['alergi_obat']) ?></u> &nbsp;&nbsp;
                <?php endif; ?>
                <?php if ($antrian['kondisi_medis']): ?>
                    &bull; KONDISI KESEHATAN: <u style="color:#B91C1C;"><?= e($antrian['kondisi_medis']) ?></u>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- HEADER PASIEN INFO -->
    <div class="card p-5 mb-5" style="border-radius:var(--radius-lg);">
        <div class="d-flex align-items-center justify-content-between flex-wrap gap-4">
            <div class="d-flex align-items-center gap-3">
                <div style="width:58px; height:58px; border-radius:50%; background:var(--grad-mint-blue); color:#fff; display:flex; align-items:center; justify-content:center; font-size:24px; font-weight:700;">
                    <?= strtoupper(substr($antrian['nama_pasien'], 0, 1)) ?>
                </div>
                <div>
                    <h2 style="font-size:20px; margin:0;"><?= e($antrian['nama_pasien']) ?></h2>
                    <div style="font-size:13px; color:var(--text-muted); margin-top:2px;">
                        No. RM: <strong><?= e($antrian['no_rm'] ?: '-') ?></strong> &bull; NIK: <?= e($antrian['nik']) ?> &bull; 
                        Usia: <strong><?= hitung_usia($antrian['tgl_lahir']) ?></strong> (<?= $antrian['jenis_kelamin'] ?>)
                    </div>
                </div>
            </div>

            <div class="text-right d-flex flex-column align-items-end gap-1">
                <div class="d-flex align-items-center gap-2">
                    <?php
                        $ruang_emr_info = resolve_info_ruang_dokter($pdo, (int)$antrian['id_dokter'], $antrian['tanggal']);
                        $kode_emr_tampil = format_kode_antrian($antrian['kode_antrian'] ?? null, (int)$antrian['nomor_antrian'], $ruang_emr_info['prefix']);
                        $ruang_emr_tampil = $antrian['nama_ruangan'] ?: $ruang_emr_info['nama_ruangan'];
                    ?>
                    <span class="badge badge-purple" style="font-size:13px;">Antrean: <?= e($kode_emr_tampil) ?> &bull; <?= e($ruang_emr_tampil) ?></span>
                    <a href="<?= base_url('dokter/panel_antrian.php') ?>" class="btn btn-secondary btn-sm" style="padding: 4px 10px; font-size:12px;">
                        <i class="bx bx-list-ul"></i> Panel Antrean
                    </a>
                </div>
                <div style="font-size:12px; color:var(--text-muted); margin-top:2px;">Kode Booking: <strong><?= e($antrian['kode_booking']) ?></strong></div>
            </div>
        </div>
    </div>

    <!-- MAIN FORM PEMERIKSAAN DOKTER -->
    <form action="<?= base_url('dokter/pemeriksaan.php?id_antrian=' . $antrian['id_antrian']) ?>" method="POST" id="form-emr-dokter">
        <?= csrf_field() ?>
        <input type="hidden" name="odontogram_state" id="odontogram-state-json" value='<?= json_encode($existing_odonto) ?>'>

        <div class="grid grid-cols-3 gap-6 align-items-start">
            <!-- Kolom Kiri: Tab EMR Form (Span 2) -->
            <div style="grid-column: span 2; display:flex; flex-direction:column; gap:20px;">
                
                <!-- SEKSI 1: SOAP FORM -->
                <div class="card p-6" style="border-radius:var(--radius-lg);">
                    <h3 style="font-size:18px; color:var(--primary); margin-bottom:16px;">
                        <i class="bx bx-notepad"></i> 1. Form SOAP Medis
                    </h3>

                    <div class="form-group mb-3">
                        <label class="form-label required font-bold">Subjektif (S) - Keluhan & Riwayat Penyakit Sekarang</label>
                        <textarea name="subjektif" class="form-control" rows="2" required placeholder="Keluhan yang dirasakan pasien..."><?= e($antrian['keluhan']) ?></textarea>
                    </div>

                    <div class="form-group mb-3">
                        <label class="form-label required font-bold">Objektif (O) - Hasil Pemeriksaan Fisik & Intraoral</label>
                        <textarea name="objektif" class="form-control" rows="2" required placeholder="Inspeksi gigi, palpasi, sondasi, tes termal, kondisi gusi..."></textarea>
                    </div>

                    <div class="form-group mb-3">
                        <label class="form-label required font-bold">Asesmen (A) - Kesimpulan Diagnosa Kerja</label>
                        <textarea name="asesmen" class="form-control" rows="2" required placeholder="Contoh: Karies dentin gigi 46, Pulpitis ireversibel, dsb..."></textarea>
                    </div>

                    <div class="form-group mb-0">
                        <label class="form-label required font-bold">Plan (P) - Rencana Terapi, Tindakan & Edukasi Hari Ini</label>
                        <textarea name="plan" class="form-control" rows="2" required placeholder="Tindakan yang dilakukan hari ini, terapi medikasi, serta instruksi pasca tindakan untuk pasien..."></textarea>
                    </div>
                </div>

                <!-- SEKSI 2: ODONTOGRAM INTERAKTIF -->
                <div class="card p-6" style="border-radius:var(--radius-lg);">
                    <h3 style="font-size:18px; color:var(--primary); margin-bottom:14px;">
                        <i class="bx bxs-smile"></i> 2. Odontogram Interaktif Pasien
                    </h3>
                    <p class="text-muted" style="font-size:13px; margin-bottom:16px;">
                        Pilih kondisi di toolbar lalu klik permukaan gigi (oklusal, mesial, distal, bukal, lingual).
                    </p>

                    <div id="interactive-odontogram-box"></div>
                </div>

                <!-- SEKSI 3: DIAGNOSIS ICD-10 GIGI -->
                <div class="card p-6" style="border-radius:var(--radius-lg);">
                    <div class="d-flex align-items-center justify-content-between mb-3">
                        <h3 style="font-size:18px; color:var(--primary); margin:0;">
                            <i class="bx bx-search-alt"></i> 3. Kode Diagnosa ICD-10
                        </h3>
                        <button type="button" class="btn btn-secondary btn-sm" onclick="tambahBarisIcd10()">
                            <i class="bx bx-plus"></i> Tambah Kode ICD-10
                        </button>
                    </div>

                    <div id="icd10-container" style="display:flex; flex-direction:column; gap:10px;">
                        <div class="d-flex gap-2 icd10-row">
                            <input type="text" name="icd10_codes[]" class="form-control icd10-autocomplete" placeholder="Ketik kode (misal: K02.1 atau K04.0)..." list="icd10-list">
                            <button type="button" class="btn btn-ghost btn-sm" onclick="this.closest('.icd10-row').remove()"><i class="bx bx-trash text-danger"></i></button>
                        </div>
                    </div>
                    <datalist id="icd10-list"></datalist>
                </div>

                <!-- SEKSI 4: TINDAKAN MEDIS (AUTO-BILLING) -->
                <div class="card p-6" style="border-radius:var(--radius-lg);">
                    <div class="d-flex align-items-center justify-content-between mb-3">
                        <h3 style="font-size:18px; color:var(--primary); margin:0;">
                            <i class="bx bxs-first-aid"></i> 4. Tindakan Medis Dilakukan
                        </h3>
                        <button type="button" class="btn btn-secondary btn-sm" onclick="tambahBarisTindakan()">
                            <i class="bx bx-plus"></i> Tambah Tindakan
                        </button>
                    </div>

                    <div id="tindakan-container" style="display:flex; flex-direction:column; gap:12px;">
                        <div class="grid grid-cols-4 gap-2 tindakan-row align-items-center">
                            <div style="grid-column: span 2;">
                                <select name="tindakan_id[]" class="form-control select-tindakan" onchange="updateTarifTindakan(this)">
                                    <option value="">-- Pilih Layanan --</option>
                                    <?php foreach ($master_layanan as $ml): ?>
                                        <option value="<?= $ml['id_layanan'] ?>" data-tarif="<?= $ml['tarif_awal'] ?>">
                                            [<?= e($ml['kategori']) ?>] <?= e($ml['nama_layanan']) ?> (<?= rupiah($ml['tarif_awal']) ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div>
                                <input type="text" name="tindakan_gigi[]" class="form-control" placeholder="Gigi (contoh: 46)">
                            </div>
                            <div class="d-flex gap-2">
                                <input type="number" name="tindakan_qty[]" value="1" min="1" class="form-control" style="width:70px;" onchange="hitungSummaryBiaya()">
                                <input type="hidden" name="tindakan_tarif[]" class="input-tarif" value="0">
                                <button type="button" class="btn btn-ghost btn-sm" onclick="this.closest('.tindakan-row').remove(); hitungSummaryBiaya();"><i class="bx bx-trash text-danger"></i></button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- SEKSI 5: E-PRESCRIPTION (STANDAR E-RESEP DOKTER INDONESIA) -->
                <style>
                    .resep-grid-signa {
                        display: grid;
                        grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) minmax(0, 1.35fr);
                        gap: 10px;
                        align-items: start;
                    }
                    .resep-grid-qty {
                        display: grid;
                        grid-template-columns: minmax(0, 1.1fr) 115px minmax(0, 1.25fr);
                        gap: 10px;
                        align-items: start;
                    }
                    .resep-note-chips {
                        display: flex;
                        flex-wrap: wrap;
                        gap: 6px;
                        margin-top: 6px;
                    }
                    .resep-note-chip {
                        border: 1px solid var(--border-color);
                        background: #FFFFFF;
                        color: var(--text-muted);
                        font-size: 11px;
                        font-weight: 600;
                        padding: 2px 9px;
                        border-radius: 999px;
                        cursor: pointer;
                        transition: all 0.15s ease;
                    }
                    .resep-note-chip:hover {
                        border-color: var(--primary);
                        color: var(--primary);
                        background: rgba(43, 181, 160, 0.08);
                    }
                    @media (max-width: 768px) {
                        .resep-grid-signa,
                        .resep-grid-qty {
                            grid-template-columns: 1fr;
                        }
                    }
                </style>
                <div class="card p-6" style="border-radius:var(--radius-lg);">
                    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
                        <div>
                            <h3 style="font-size:18px; color:var(--primary); margin:0;">
                                <i class="bx bxs-capsule"></i> 5. Resep Obat Elektronik (e-Resep)
                            </h3>
                            <div style="font-size:12px; color:var(--text-muted); margin-top:2px;">
                                Standar peresepan Indonesia (<strong>R/ Obat &amp; Sediaan</strong>, <strong>Signatura</strong>, <strong>Dosis</strong> auto-isi &amp; dapat diedit, serta <strong>Numero</strong> otomatis).
                            </div>
                        </div>
                        <button type="button" class="btn btn-secondary btn-sm" onclick="tambahBarisResep()">
                            <i class="bx bx-plus"></i> Tambah Obat
                        </button>
                    </div>

                    <div id="resep-container" style="display:flex; flex-direction:column; gap:14px;">
                        <div class="resep-row p-3" style="border:1px solid var(--border-color); border-radius:var(--radius-md); background:var(--surface-subtle);">
                            <input type="hidden" name="resep_signa[]" class="input-signa" value="">
                            <input type="hidden" name="resep_takaran[]" class="input-resep-takaran" value="1">

                            <!-- Baris 1: R/ Pilih Obat Full Width -->
                            <div class="d-flex gap-2 align-items-start mb-3">
                                <div style="flex:1; min-width:0;">
                                    <label class="form-label" style="font-size:12px; margin-bottom:4px;"><strong>R/</strong> Nama Obat, Kekuatan &amp; Sediaan (Tersedia di Apotek)</label>
                                    <select name="resep_obat_id[]" class="form-select select-obat" onchange="onSelectObat(this)">
                                        <option value="">-- Pilih Obat --</option>
                                        <?php foreach ($master_obat as $mo): 
                                            $habis = ((int)$mo['stok'] <= 0);
                                        ?>
                                            <option value="<?= (int)$mo['id_obat'] ?>"
                                                    data-stok="<?= (int)$mo['stok'] ?>"
                                                    data-satuan="<?= e($mo['satuan']) ?>"
                                                    data-kategori="<?= e($mo['kategori']) ?>"
                                                    data-harga="<?= (float)$mo['harga_jual'] ?>"
                                                    data-nama="<?= e($mo['nama_obat']) ?>"
                                                    <?= $habis ? 'disabled' : '' ?>>
                                                <?= e($mo['nama_obat']) ?> — <?= $habis ? 'STOK HABIS (0 ' . e($mo['satuan']) . ')' : 'Stok: ' . (int)$mo['stok'] . ' ' . e($mo['satuan']) . ' (' . rupiah($mo['harga_jual']) . '/' . e($mo['satuan']) . ')' ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <div class="obat-stok-info text-muted" style="font-size:11.5px; margin-top:4px;">Pilih obat untuk melihat kategori, kekuatan sediaan &amp; sisa stok apotek.</div>
                                </div>
                                <div style="padding-top:22px;">
                                    <button type="button" class="btn btn-ghost btn-sm" onclick="hapusBarisResep(this)" title="Hapus Baris Obat">
                                        <i class="bx bx-trash text-danger" style="font-size:18px;"></i>
                                    </button>
                                </div>
                            </div>

                            <!-- Baris 2: Signatura Terstruktur (Frekuensi | Sekali Pakai | Waktu / Cara Pakai) -->
                            <div class="resep-grid-signa mb-2">
                                <div>
                                    <label class="form-label" style="font-size:12px; margin-bottom:4px;">Frekuensi (Signa)</label>
                                    <select name="resep_frekuensi[]" class="form-select select-frekuensi" onchange="onResepFormulaChange(this)">
                                        <option value="">-- Pilih --</option>
                                        <option value="1">1x sehari (1 dd)</option>
                                        <option value="2">2x sehari (2 dd)</option>
                                        <option value="3">3x sehari (3 dd)</option>
                                        <option value="4">4x sehari (4 dd)</option>
                                        <option value="prn">Bila perlu (p.r.n.)</option>
                                        <option value="custom">Aturan khusus</option>
                                    </select>
                                </div>

                                <div class="takaran-col">
                                    <label class="form-label" style="font-size:12px; margin-bottom:4px;">Sekali Pakai</label>
                                    <div class="d-flex align-items-center gap-1">
                                        <select class="form-select select-takaran" onchange="onTakaranChange(this)">
                                            <option value="0.5">&frac12;</option>
                                            <option value="1" selected>1</option>
                                            <option value="1.5">1&frac12;</option>
                                            <option value="2">2</option>
                                            <option value="3">3</option>
                                        </select>
                                        <span class="badge badge-secondary obat-takaran-unit" style="white-space:nowrap; font-size:11px;">Unit</span>
                                    </div>
                                </div>

                                <div>
                                    <label class="form-label" style="font-size:12px; margin-bottom:4px;">Waktu / Cara Pakai</label>
                                    <select name="resep_waktu[]" class="form-select select-waktu" onchange="onResepFormulaChange(this)">
                                        <option value="">-- Keterangan --</option>
                                        <option value="Sesudah makan">Sesudah makan (p.c.)</option>
                                        <option value="Sebelum makan">Sebelum makan (a.c.)</option>
                                        <option value="Bersama makan">Bersama makan (d.c.)</option>
                                        <option value="Bila nyeri / demam">Bila nyeri / demam (p.r.n.)</option>
                                        <option value="Sebelum tidur">Sebelum tidur (h.s.)</option>
                                        <option value="Kumur setelah sikat gigi (jangan ditelan)">Kumur — jangan ditelan (u.e.)</option>
                                        <option value="Oles tipis pada area luka">Oles tipis pada luka (u.e.)</option>
                                        <option value="custom">Lainnya (ketik manual)...</option>
                                    </select>
                                </div>
                            </div>

                            <!-- Baris 3: Dosis per Pakai (Auto-Fill & Editable) | Lama (Hari) | Jumlah Obat (Numero) -->
                            <div class="resep-grid-qty mb-2">
                                <div>
                                    <label class="form-label" style="font-size:12px; margin-bottom:4px;">Dosis per Pakai <span class="text-muted" style="font-weight:400;">(Auto / Edit)</span></label>
                                    <input type="text" name="resep_dosis[]" class="form-control input-resep-dosis" placeholder="Otomatis dari obat" oninput="onDosisManualChange(this)">
                                    <div class="dosis-efektif-hint text-muted" style="font-size:10.5px; margin-top:3px; min-height:14px;"></div>
                                </div>

                                <div>
                                    <label class="form-label" style="font-size:12px; margin-bottom:4px;">Lama (Hari)</label>
                                    <input type="number" name="resep_lama_hari[]" min="1" max="90" class="form-control input-lama-hari" placeholder="cth: 5" oninput="onResepFormulaChange(this)">
                                </div>

                                <div>
                                    <label class="form-label" style="font-size:12px; margin-bottom:4px;">Jumlah Obat (No.)</label>
                                    <div class="d-flex align-items-center gap-2 flex-wrap">
                                        <input type="number" name="resep_qty[]" value="1" min="1" class="form-control input-resep-qty" style="width:84px;" oninput="onQtyChange(this)">
                                        <span class="badge badge-secondary obat-unit-label" style="white-space:nowrap; font-size:11.5px;">Unit</span>
                                    </div>
                                    <div class="qty-calc-hint text-muted" style="font-size:10.5px; margin-top:3px; min-height:14px;"></div>
                                </div>
                            </div>

                            <!-- Input Aturan Khusus (Muncul hanya jika pilih Aturan khusus / Lainnya) -->
                            <div class="resep-custom-waktu-wrap mb-2" style="display:none;">
                                <label class="form-label" style="font-size:12px; margin-bottom:4px;">Aturan Pakai Khusus</label>
                                <input type="text" name="resep_waktu_custom[]" class="form-control input-waktu-custom" placeholder="cth: Diminum 1 jam sebelum tindakan, atau 2x sehari pagi &amp; malam" oninput="syncResepSummary(this.closest('.resep-row'))">
                            </div>

                            <!-- Pratinjau Etiket Farmasi Standar Indonesia -->
                            <div class="resep-etiket-preview mb-2" style="display:none; font-size:12px; padding:8px 10px; border-radius:var(--radius-sm); background:rgba(43,181,160,0.08); border:1px dashed rgba(43,181,160,0.45); color:var(--text-main);">
                                <i class="bx bx-purchase-tag-alt text-primary"></i>
                                <strong>Etiket Farmasi:</strong> <span class="resep-etiket-text"></span>
                            </div>

                            <div>
                                <label class="form-label" style="font-size:12px; margin-bottom:4px;">Instruksi / Catatan Farmasi (Opsional)</label>
                                <input type="text" name="resep_catatan[]" class="form-control input-resep-catatan" placeholder="cth: Harus dihabiskan (antibiotik), diminum bila nyeri, atau beli sisa di apotek luar...">
                                <div class="resep-note-chips">
                                    <button type="button" class="resep-note-chip" onclick="appendCatatanObat(this, 'Harus dihabiskan sesuai anjuran dokter')">+ Habiskan antibiotik</button>
                                    <button type="button" class="resep-note-chip" onclick="appendCatatanObat(this, 'Diminum bila nyeri, hentikan jika nyeri reda')">+ Diminum bila nyeri</button>
                                    <button type="button" class="resep-note-chip" onclick="appendCatatanObat(this, 'Obat luar, tidak untuk ditelan')">+ Obat luar</button>
                                </div>
                            </div>

                            <div class="resep-stock-alert alert alert-danger mt-2 mb-0 p-2" style="display:none; font-size:12px;">
                                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                                    <span class="resep-stock-msg font-bold"></span>
                                    <button type="button" class="btn btn-warning btn-sm" onclick="gunakanSisaStok(this)">
                                        <i class="bx bx-edit-alt"></i> Ambil Sisa Stok &amp; Tambah Catatan Beli Luar
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- SEKSI 6: TREATMENT PLAN & KONTROL BERIKUTNYA (OPSIONAL) -->
                <div class="card p-6" style="border-radius:var(--radius-lg);">
                    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
                        <h3 style="font-size:18px; color:var(--primary); margin:0;">
                            <i class="bx bx-calendar-event"></i> 6. Jadwal Konsultasi / Kunjungan Lanjutan
                        </h3>
                        <span class="badge badge-secondary">Opsional</span>
                    </div>
                    <p class="text-muted" style="font-size:12.5px; margin-bottom:14px;">
                        Bagian ini <strong>tidak wajib diisi</strong>. Jika diisi, rencana kontrol tampil di Portal Pasien — dokter dapat langsung membuatkan booking sekarang <em>atau</em> membiarkan pasien memilih jadwal &amp; booking sendiri.
                    </p>
                    <div class="grid grid-cols-2 gap-4 mb-3">
                        <div class="form-group mb-0">
                            <label class="form-label font-bold">Rencana Kunjungan Berikutnya <span class="text-muted" style="font-weight:400;">(Opsional)</span></label>
                            <textarea name="treatment_plan_rencana" class="form-control" rows="2" placeholder="Contoh: Kontrol PSA saluran akar tahap 2, preparasi mahkota..."></textarea>
                        </div>
                        <div class="form-group mb-0">
                            <label class="form-label font-bold">Tanggal Konsultasi Selanjutnya <span class="text-muted" style="font-weight:400;">(Opsional)</span></label>
                            <input type="date" name="treatment_plan_tanggal" id="tp-tanggal" class="form-control" min="<?= date('Y-m-d') ?>" onchange="cekJadwalKontrolDokter()">
                            <span style="font-size:11px; color:var(--text-muted); margin-top:4px; display:block;">
                                Jika dikosongkan, pasien tetap bisa menentukan tanggal &amp; booking sendiri dari Portal Pasien.
                            </span>
                        </div>
                    </div>

                    <div id="tp-booking-options" class="p-3 rounded" style="background:var(--surface-subtle); border:1px solid var(--border-color);">
                        <div class="d-flex align-items-center justify-content-between flex-wrap gap-3">
                            <label class="d-flex align-items-center gap-2 mb-0" style="cursor:pointer; font-size:13.5px; font-weight:700;">
                                <input type="checkbox" name="treatment_plan_auto_book" id="tp-auto-book" value="1" onchange="toggleAutoBookKontrol()">
                                <span>Langsung buatkan booking jadwal kontrol untuk pasien (ditentukan dokter)</span>
                            </label>

                            <div id="tp-jam-wrapper" style="display:none; align-items:center; gap:8px;">
                                <label class="form-label mb-0" style="font-size:12px;">Estimasi Jam:</label>
                                <select name="treatment_plan_jam" id="tp-jam" class="form-select form-select-sm" style="width:130px;">
                                    <option value="09:00:00">09:00 WIB</option>
                                    <option value="10:00:00">10:00 WIB</option>
                                    <option value="11:00:00">11:00 WIB</option>
                                    <option value="15:00:00">15:00 WIB</option>
                                    <option value="16:00:00">16:00 WIB</option>
                                    <option value="17:00:00">17:00 WIB</option>
                                    <option value="19:00:00">19:00 WIB</option>
                                </select>
                            </div>
                        </div>
                        <div id="tp-kuota-info" style="font-size:12px; margin-top:8px; display:none;"></div>
                    </div>
                </div>
            </div>

            <!-- Kolom Kanan: Summary Sticky Panel (Span 1) -->
            <div style="position:sticky; top:90px;">
                <div class="card p-5" style="border-radius:var(--radius-lg); box-shadow:var(--shadow-md); border:1px solid var(--border-color);">
                    <h3 style="font-size:18px; margin-bottom:14px; border-bottom:1px solid var(--border-color); padding-bottom:10px;">
                        <i class="bx bx-receipt text-primary"></i> Ringkasan Pemeriksaan
                    </h3>

                    <div style="display:flex; flex-direction:column; gap:8px; font-size:14px;" class="mb-4">
                        <div class="d-flex justify-content-between">
                            <span class="text-muted">Biaya Konsultasi:</span>
                            <strong><?= rupiah($klinik_cfg['biaya_konsultasi'] ?? 50000) ?></strong>
                        </div>
                        <div class="d-flex justify-content-between">
                            <span class="text-muted">Estimasi Tindakan:</span>
                            <strong id="summary-tindakan">Rp 0</strong>
                        </div>
                        <div class="d-flex justify-content-between">
                            <span class="text-muted">Estimasi Obat:</span>
                            <strong id="summary-obat">Rp 0</strong>
                        </div>
                        <div class="d-flex justify-content-between">
                            <span class="text-muted">Biaya Administrasi:</span>
                            <strong><?= rupiah($klinik_cfg['biaya_admin'] ?? 15000) ?></strong>
                        </div>
                        <div class="d-flex justify-content-between border-top pt-2 mt-1" style="font-size:15px;">
                            <span class="font-bold">Total Estimasi:</span>
                            <strong class="text-primary" id="summary-total"><?= rupiah((float)($klinik_cfg['biaya_konsultasi'] ?? 50000) + (float)($klinik_cfg['biaya_admin'] ?? 15000)) ?></strong>
                        </div>
                    </div>

                    <div class="alert alert-info mb-4" style="font-size:12px; line-height:1.5;">
                        <i class="bx bx-shield-check"></i>
                        Resep obat akan otomatis dikirimkan ke portal Apoteker untuk diverifikasi stok dan disiapkan.
                    </div>

                    <button type="submit" class="btn btn-primary btn-lg w-100" id="btn-selesai-emr">
                        <i class="bx bx-check-double"></i> Selesaikan Pemeriksaan
                    </button>
                    <a href="<?= base_url('dokter/panel_antrian.php') ?>" class="btn btn-ghost btn-sm w-100 mt-2">
                        Batal & Kembali ke Antrean
                    </a>
                </div>
            </div>
        </div>
    </form>
</div>

<script src="<?= base_url('assets/js/odontogram.js') ?>"></script>
<script>
var MASTER_OBAT = <?= json_encode($master_obat) ?>;
var BIAYA_DASAR_KLINIK = <?= (float)($klinik_cfg['biaya_konsultasi'] ?? 50000) + (float)($klinik_cfg['biaya_admin'] ?? 15000) ?>;
var ID_DOKTER_REKAM = <?= (int)$id_dokter_rekam ?>;
var tpJadwalValid = true;

function toggleAutoBookKontrol() {
    const chk = document.getElementById('tp-auto-book');
    const jamWrap = document.getElementById('tp-jam-wrapper');
    if (!chk || !jamWrap) return;
    jamWrap.style.display = chk.checked ? 'flex' : 'none';
    cekJadwalKontrolDokter();
}

async function cekJadwalKontrolDokter() {
    const tglEl = document.getElementById('tp-tanggal');
    const chk = document.getElementById('tp-auto-book');
    const infoBox = document.getElementById('tp-kuota-info');
    if (!tglEl || !infoBox) return;

    const tgl = tglEl.value;
    if (!tgl) {
        tpJadwalValid = !(chk && chk.checked);
        if (chk && chk.checked) {
            infoBox.style.display = 'block';
            infoBox.className = 'text-warning font-bold';
            infoBox.innerHTML = '<i class="bx bx-info-circle"></i> Pilih tanggal konsultasi terlebih dahulu untuk auto-booking.';
        } else {
            infoBox.style.display = 'none';
        }
        return;
    }

    infoBox.style.display = 'block';
    infoBox.className = 'text-muted';
    infoBox.innerHTML = '<i class="bx bx-loader-alt bx-spin"></i> Memeriksa jadwal praktik &amp; sisa kuota dokter...';

    try {
        const res = await fetch(`<?= base_url('api/cek_kuota.php') ?>?dokter=${ID_DOKTER_REKAM}&tanggal=${encodeURIComponent(tgl)}`);
        const data = await res.json();
        if (data.status) {
            tpJadwalValid = true;
            infoBox.className = 'text-success';
            infoBox.innerHTML = `<i class="bx bx-check-circle"></i> Jadwal tersedia (${data.hari}, ${data.jam_mulai}–${data.jam_selesai} WIB &bull; Sisa kuota ${data.sisa}/${data.kuota_total}).`;
        } else {
            tpJadwalValid = !(chk && chk.checked);
            infoBox.className = (chk && chk.checked) ? 'text-danger font-bold' : 'text-warning';
            infoBox.innerHTML = `<i class="bx bx-error-circle"></i> ${escapeHtml(data.message)}` +
                ((chk && chk.checked) ? ' (Hapus centang auto-booking atau pilih tanggal lain).' : ' (Tetap bisa disimpan sebagai anjuran agar pasien memilih tanggal lain).');
        }
    } catch (e) {
        tpJadwalValid = true;
        infoBox.style.display = 'none';
    }
}

function initPemeriksaanPage() {
    // Inisialisasi Odontogram
    if (window.Odontogram && document.getElementById('interactive-odontogram-box')) {
        Odontogram.init('interactive-odontogram-box', <?= json_encode($existing_odonto) ?>);
    }

    // Load ICD-10 datalist
    fetch('<?= base_url('api/icd10_search.php') ?>')
        .then(r => r.json())
        .then(res => {
            if (res.status) {
                const dl = document.getElementById('icd10-list');
                if (!dl) return;
                dl.innerHTML = '';
                res.data.forEach(d => {
                    const opt = document.createElement('option');
                    opt.value = d.kode;
                    opt.textContent = `${d.kode} - ${d.nama_penyakit}`;
                    dl.appendChild(opt);
                });
            }
        });

    const formEmr = document.getElementById('form-emr-dokter');
    if (formEmr) {
        formEmr.addEventListener('submit', function(e) {
            const check = validasiSemuaStok();
            if (!check.valid) {
                e.preventDefault();
                Swal.fire({
                    icon: 'warning',
                    title: check.title,
                    html: check.message,
                    confirmButtonColor: '#2BB5A0',
                    confirmButtonText: 'Periksa Resep'
                });
                return false;
            }
            const chkAuto = document.getElementById('tp-auto-book');
            const tglVal = document.getElementById('tp-tanggal')?.value || '';
            if (chkAuto && chkAuto.checked && (!tglVal || !tpJadwalValid)) {
                e.preventDefault();
                Swal.fire({
                    icon: 'warning',
                    title: 'Jadwal Kontrol Belum Valid',
                    text: !tglVal
                        ? 'Pilih tanggal konsultasi terlebih dahulu jika mencentang auto-booking.'
                        : 'Tanggal kontrol yang dipilih tidak tersedia di jadwal dokter. Pilih tanggal lain atau hapus centang auto-booking agar pasien bisa memilih tanggal sendiri.',
                    confirmButtonColor: '#2BB5A0'
                });
                return false;
            }
        });
    }

    hitungSummaryBiaya();
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initPemeriksaanPage, { once: true });
} else {
    initPemeriksaanPage();
}

function tambahBarisIcd10() {
    const container = document.getElementById('icd10-container');
    const div = document.createElement('div');
    div.className = 'd-flex gap-2 icd10-row';
    div.innerHTML = `
        <input type="text" name="icd10_codes[]" class="form-control icd10-autocomplete" placeholder="Ketik kode (misal: K02.1)..." list="icd10-list">
        <button type="button" class="btn btn-ghost btn-sm" onclick="this.closest('.icd10-row').remove()"><i class="bx bx-trash text-danger"></i></button>
    `;
    container.appendChild(div);
}

function tambahBarisTindakan() {
    const container = document.getElementById('tindakan-container');
    const div = document.createElement('div');
    div.className = 'grid grid-cols-4 gap-2 tindakan-row align-items-center';
    div.innerHTML = `
        <div style="grid-column: span 2;">
            <select name="tindakan_id[]" class="form-control select-tindakan" onchange="updateTarifTindakan(this)">
                <option value="">-- Pilih Layanan --</option>
                <?php foreach ($master_layanan as $ml): ?>
                    <option value="<?= $ml['id_layanan'] ?>" data-tarif="<?= $ml['tarif_awal'] ?>">
                        [<?= e($ml['kategori']) ?>] <?= e($ml['nama_layanan']) ?> (<?= rupiah($ml['tarif_awal']) ?>)
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <input type="text" name="tindakan_gigi[]" class="form-control" placeholder="Gigi (contoh: 46)">
        </div>
        <div class="d-flex gap-2">
            <input type="number" name="tindakan_qty[]" value="1" min="1" class="form-control" style="width:70px;" onchange="hitungSummaryBiaya()">
            <input type="hidden" name="tindakan_tarif[]" class="input-tarif" value="0">
            <button type="button" class="btn btn-ghost btn-sm" onclick="this.closest('.tindakan-row').remove(); hitungSummaryBiaya();"><i class="bx bx-trash text-danger"></i></button>
        </div>
    `;
    container.appendChild(div);
}

function updateTarifTindakan(selectEl) {
    const row = selectEl.closest('.tindakan-row');
    const opt = selectEl.options[selectEl.selectedIndex];
    const tarif = opt.dataset.tarif || 0;
    row.querySelector('.input-tarif').value = tarif;
    hitungSummaryBiaya();
}

function hitungSummaryBiaya() {
    let totalTindakan = 0;
    document.querySelectorAll('.tindakan-row').forEach(row => {
        const tarif = parseFloat(row.querySelector('.input-tarif').value) || 0;
        const qty = parseInt(row.querySelector('input[name="tindakan_qty[]"]').value) || 1;
        totalTindakan += (tarif * qty);
    });

    let totalObat = 0;
    document.querySelectorAll('.resep-row').forEach(row => {
        const sel = row.querySelector('.select-obat');
        if (!sel || !sel.value) return;
        const opt = sel.options[sel.selectedIndex];
        const harga = parseFloat(opt.dataset.harga || '0') || 0;
        const qty = parseInt(row.querySelector('.input-resep-qty').value) || 0;
        totalObat += (harga * qty);
    });

    const elTindakan = document.getElementById('summary-tindakan');
    const elObat = document.getElementById('summary-obat');
    const elTotal = document.getElementById('summary-total');

    if (elTindakan) elTindakan.textContent = 'Rp ' + totalTindakan.toLocaleString('id-ID');
    if (elObat) elObat.textContent = 'Rp ' + totalObat.toLocaleString('id-ID');
    if (elTotal) elTotal.textContent = 'Rp ' + (BIAYA_DASAR_KLINIK + totalTindakan + totalObat).toLocaleString('id-ID');
}

function escapeHtml(str) {
    return String(str ?? '').replace(/[&<>"']/g, s => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[s]));
}

function buildObatOptionsHtml() {
    let html = '<option value="">-- Pilih Obat --</option>';
    MASTER_OBAT.forEach(o => {
        const stok = parseInt(o.stok, 10) || 0;
        const harga = parseFloat(o.harga_jual) || 0;
        const habis = stok <= 0;
        const info = habis
            ? `STOK HABIS (0 ${escapeHtml(o.satuan)})`
            : `Stok: ${stok} ${escapeHtml(o.satuan)} (Rp ${harga.toLocaleString('id-ID')}/${escapeHtml(o.satuan)})`;
        html += `<option value="${o.id_obat}" data-stok="${stok}" data-satuan="${escapeHtml(o.satuan)}" data-kategori="${escapeHtml(o.kategori || '')}" data-harga="${harga}" data-nama="${escapeHtml(o.nama_obat)}" ${habis ? 'disabled' : ''}>${escapeHtml(o.nama_obat)} — ${info}</option>`;
    });
    return html;
}

function parseStrengthFromName(namaObat) {
    const m = String(namaObat || '').match(/(\d+(?:[.,]\d+)?)\s*(mg|mcg|g|gr|ml|%)/i);
    if (!m) return null;
    const rawNum = m[1].replace(',', '.');
    return {
        raw: rawNum + m[2],
        value: parseFloat(rawNum),
        unit: m[2]
    };
}

function isCountableOralUnit(satuan) {
    return ['tablet', 'kaplet', 'kapsul', 'sachet'].includes(String(satuan || '').trim().toLowerCase());
}

function formatTakaranLabel(val) {
    const n = parseFloat(val);
    if (Math.abs(n - 0.25) < 0.01) return '¼';
    if (Math.abs(n - 0.5) < 0.01) return '½';
    if (Math.abs(n - 1.5) < 0.01) return '1½';
    return String(parseFloat(n.toFixed(2)));
}

function formatNumClean(val) {
    return String(parseFloat(Number(val).toFixed(2)));
}

function tambahBarisResep() {
    const container = document.getElementById('resep-container');
    const div = document.createElement('div');
    div.className = 'resep-row p-3';
    div.style.cssText = 'border:1px solid var(--border-color); border-radius:var(--radius-md); background:var(--surface-subtle);';
    div.innerHTML = `
        <input type="hidden" name="resep_signa[]" class="input-signa" value="">
        <input type="hidden" name="resep_takaran[]" class="input-resep-takaran" value="1">
        <div class="d-flex gap-2 align-items-start mb-3">
            <div style="flex:1; min-width:0;">
                <label class="form-label" style="font-size:12px; margin-bottom:4px;"><strong>R/</strong> Nama Obat, Kekuatan &amp; Sediaan (Tersedia di Apotek)</label>
                <select name="resep_obat_id[]" class="form-select select-obat" onchange="onSelectObat(this)">
                    ${buildObatOptionsHtml()}
                </select>
                <div class="obat-stok-info text-muted" style="font-size:11.5px; margin-top:4px;">Pilih obat untuk melihat kategori, kekuatan sediaan &amp; sisa stok apotek.</div>
            </div>
            <div style="padding-top:22px;">
                <button type="button" class="btn btn-ghost btn-sm" onclick="hapusBarisResep(this)" title="Hapus Baris Obat">
                    <i class="bx bx-trash text-danger" style="font-size:18px;"></i>
                </button>
            </div>
        </div>
        <div class="resep-grid-signa mb-2">
            <div>
                <label class="form-label" style="font-size:12px; margin-bottom:4px;">Frekuensi (Signa)</label>
                <select name="resep_frekuensi[]" class="form-select select-frekuensi" onchange="onResepFormulaChange(this)">
                    <option value="">-- Pilih --</option>
                    <option value="1">1x sehari (1 dd)</option>
                    <option value="2">2x sehari (2 dd)</option>
                    <option value="3">3x sehari (3 dd)</option>
                    <option value="4">4x sehari (4 dd)</option>
                    <option value="prn">Bila perlu (p.r.n.)</option>
                    <option value="custom">Aturan khusus</option>
                </select>
            </div>
            <div class="takaran-col">
                <label class="form-label" style="font-size:12px; margin-bottom:4px;">Sekali Pakai</label>
                <div class="d-flex align-items-center gap-1">
                    <select class="form-select select-takaran" onchange="onTakaranChange(this)">
                        <option value="0.5">&frac12;</option>
                        <option value="1" selected>1</option>
                        <option value="1.5">1&frac12;</option>
                        <option value="2">2</option>
                        <option value="3">3</option>
                    </select>
                    <span class="badge badge-secondary obat-takaran-unit" style="white-space:nowrap; font-size:11px;">Unit</span>
                </div>
            </div>
            <div>
                <label class="form-label" style="font-size:12px; margin-bottom:4px;">Waktu / Cara Pakai</label>
                <select name="resep_waktu[]" class="form-select select-waktu" onchange="onResepFormulaChange(this)">
                    <option value="">-- Keterangan --</option>
                    <option value="Sesudah makan">Sesudah makan (p.c.)</option>
                    <option value="Sebelum makan">Sebelum makan (a.c.)</option>
                    <option value="Bersama makan">Bersama makan (d.c.)</option>
                    <option value="Bila nyeri / demam">Bila nyeri / demam (p.r.n.)</option>
                    <option value="Sebelum tidur">Sebelum tidur (h.s.)</option>
                    <option value="Kumur setelah sikat gigi (jangan ditelan)">Kumur — jangan ditelan (u.e.)</option>
                    <option value="Oles tipis pada area luka">Oles tipis pada luka (u.e.)</option>
                    <option value="custom">Lainnya (ketik manual)...</option>
                </select>
            </div>
        </div>
        <div class="resep-grid-qty mb-2">
            <div>
                <label class="form-label" style="font-size:12px; margin-bottom:4px;">Dosis per Pakai <span class="text-muted" style="font-weight:400;">(Auto / Edit)</span></label>
                <input type="text" name="resep_dosis[]" class="form-control input-resep-dosis" placeholder="Otomatis dari obat" oninput="onDosisManualChange(this)">
                <div class="dosis-efektif-hint text-muted" style="font-size:10.5px; margin-top:3px; min-height:14px;"></div>
            </div>
            <div>
                <label class="form-label" style="font-size:12px; margin-bottom:4px;">Lama (Hari)</label>
                <input type="number" name="resep_lama_hari[]" min="1" max="90" class="form-control input-lama-hari" placeholder="cth: 5" oninput="onResepFormulaChange(this)">
            </div>
            <div>
                <label class="form-label" style="font-size:12px; margin-bottom:4px;">Jumlah Obat (No.)</label>
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <input type="number" name="resep_qty[]" value="1" min="1" class="form-control input-resep-qty" style="width:84px;" oninput="onQtyChange(this)">
                    <span class="badge badge-secondary obat-unit-label" style="white-space:nowrap; font-size:11.5px;">Unit</span>
                </div>
                <div class="qty-calc-hint text-muted" style="font-size:10.5px; margin-top:3px; min-height:14px;"></div>
            </div>
        </div>
        <div class="resep-custom-waktu-wrap mb-2" style="display:none;">
            <label class="form-label" style="font-size:12px; margin-bottom:4px;">Aturan Pakai Khusus</label>
            <input type="text" name="resep_waktu_custom[]" class="form-control input-waktu-custom" placeholder="cth: Diminum 1 jam sebelum tindakan, atau 2x sehari pagi &amp; malam" oninput="syncResepSummary(this.closest('.resep-row'))">
        </div>
        <div class="resep-etiket-preview mb-2" style="display:none; font-size:12px; padding:8px 10px; border-radius:var(--radius-sm); background:rgba(43,181,160,0.08); border:1px dashed rgba(43,181,160,0.45); color:var(--text-main);">
            <i class="bx bx-purchase-tag-alt text-primary"></i>
            <strong>Etiket Farmasi:</strong> <span class="resep-etiket-text"></span>
        </div>
        <div>
            <label class="form-label" style="font-size:12px; margin-bottom:4px;">Instruksi / Catatan Farmasi (Opsional)</label>
            <input type="text" name="resep_catatan[]" class="form-control input-resep-catatan" placeholder="cth: Harus dihabiskan (antibiotik), diminum bila nyeri, atau beli sisa di apotek luar...">
            <div class="resep-note-chips">
                <button type="button" class="resep-note-chip" onclick="appendCatatanObat(this, 'Harus dihabiskan sesuai anjuran dokter')">+ Habiskan antibiotik</button>
                <button type="button" class="resep-note-chip" onclick="appendCatatanObat(this, 'Diminum bila nyeri, hentikan jika nyeri reda')">+ Diminum bila nyeri</button>
                <button type="button" class="resep-note-chip" onclick="appendCatatanObat(this, 'Obat luar, tidak untuk ditelan')">+ Obat luar</button>
            </div>
        </div>
        <div class="resep-stock-alert alert alert-danger mt-2 mb-0 p-2" style="display:none; font-size:12px;">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                <span class="resep-stock-msg font-bold"></span>
                <button type="button" class="btn btn-warning btn-sm" onclick="gunakanSisaStok(this)">
                    <i class="bx bx-edit-alt"></i> Ambil Sisa Stok &amp; Tambah Catatan Beli Luar
                </button>
            </div>
        </div>
    `;
    container.appendChild(div);
}

function appendCatatanObat(btnEl, text) {
    const row = btnEl.closest('.resep-row');
    const input = row.querySelector('.input-resep-catatan');
    const cur = (input.value || '').trim();
    if (cur.toLowerCase().includes(text.toLowerCase())) return;
    input.value = cur ? `${cur}. ${text}` : text;
    input.focus();
}

function hapusBarisResep(btnEl) {
    const container = document.getElementById('resep-container');
    const row = btnEl.closest('.resep-row');
    if (container.querySelectorAll('.resep-row').length > 1) {
        row.remove();
    } else {
        row.querySelector('.select-obat').value = '';
        const dosisInput = row.querySelector('.input-resep-dosis');
        dosisInput.value = '';
        delete dosisInput.dataset.manualDosis;
        row.querySelector('.input-signa').value = '';
        row.querySelector('.input-resep-takaran').value = '1';
        row.querySelector('.select-frekuensi').value = '';
        row.querySelector('.select-takaran').value = '1';
        row.querySelector('.select-waktu').value = '';
        row.querySelector('.input-waktu-custom').value = '';
        row.querySelector('.input-lama-hari').value = '';
        const qtyInput = row.querySelector('.input-resep-qty');
        qtyInput.value = 1;
        delete qtyInput.dataset.manualQty;
        row.querySelector('.input-resep-catatan').value = '';
        onSelectObat(row.querySelector('.select-obat'));
    }
    validasiSemuaStok();
    hitungSummaryBiaya();
}

function onSelectObat(selectEl) {
    const row = selectEl.closest('.resep-row');
    const opt = selectEl.options[selectEl.selectedIndex];
    const infoEl = row.querySelector('.obat-stok-info');
    const unitEl = row.querySelector('.obat-unit-label');
    const takaranUnitEl = row.querySelector('.obat-takaran-unit');
    const takaranSel = row.querySelector('.select-takaran');
    const frekSel = row.querySelector('.select-frekuensi');
    const waktuSel = row.querySelector('.select-waktu');
    const qtyInput = row.querySelector('.input-resep-qty');
    const dosisInput = row.querySelector('.input-resep-dosis');
    const lamaInput = row.querySelector('.input-lama-hari');

    // Reset manual lock qty & dosis saat ganti jenis obat agar nilai baru selalu sinkron
    delete qtyInput.dataset.manualQty;
    delete dosisInput.dataset.manualDosis;

    if (!selectEl.value) {
        infoEl.textContent = 'Pilih obat untuk melihat kategori, kekuatan sediaan & sisa stok apotek.';
        infoEl.className = 'obat-stok-info text-muted';
        unitEl.textContent = 'Unit';
        takaranUnitEl.textContent = 'Unit';
        takaranSel.disabled = false;
        dosisInput.value = '';
        lamaInput.placeholder = 'cth: 5';
        row.querySelector('.dosis-efektif-hint').textContent = '';
        row.querySelector('.qty-calc-hint').textContent = '';
        row.querySelector('.resep-etiket-preview').style.display = 'none';
        row.querySelector('.resep-custom-waktu-wrap').style.display = 'none';
        row.querySelector('.input-signa').value = '';
    } else {
        const stok = parseInt(opt.dataset.stok || '0', 10);
        const satuan = opt.dataset.satuan || 'Unit';
        const kategori = opt.dataset.kategori || '';
        const harga = parseFloat(opt.dataset.harga || '0');
        const nama = opt.dataset.nama || '';
        const strength = parseStrengthFromName(nama);
        const isOral = isCountableOralUnit(satuan);

        unitEl.textContent = satuan;
        takaranUnitEl.textContent = isOral ? satuan : 'Kemasan';
        takaranSel.disabled = !isOral;
        if (!isOral) {
            takaranSel.value = '1';
        }

        const catBadge = kategori === 'Antibiotik'
            ? '<span class="badge badge-warning" style="font-size:10px; margin-right:6px;">Antibiotik • Wajib dihabiskan</span>'
            : (kategori ? `<span class="badge badge-secondary" style="font-size:10px; margin-right:6px;">${escapeHtml(kategori)}</span>` : '');
        const strengthBadge = strength ? `Kekuatan: <strong>${escapeHtml(strength.raw)}</strong> &bull; ` : '';
        infoEl.innerHTML = `${catBadge}${strengthBadge}Stok: <strong>${stok} ${escapeHtml(satuan)}</strong> &bull; Rp ${harga.toLocaleString('id-ID')}/${escapeHtml(satuan)}`;
        infoEl.className = stok <= 10 ? 'obat-stok-info text-warning' : 'obat-stok-info text-success';

        // Set smart default klinis sesuai standar peresepan kedokteran gigi Indonesia
        const lowerName = nama.toLowerCase();
        if (!isOral) {
            qtyInput.value = 1;
            lamaInput.placeholder = 'opsional';
            if (/gargle|kumur|mouthwash/.test(lowerName)) {
                frekSel.value = '2';
                waktuSel.value = 'Kumur setelah sikat gigi (jangan ditelan)';
            } else if (/gel|ointment|salep|orabase|cream|krim/.test(lowerName)) {
                frekSel.value = '3';
                waktuSel.value = 'Oles tipis pada area luka';
            } else {
                if (!frekSel.value) frekSel.value = '2';
                if (!waktuSel.value) waktuSel.value = 'Sesudah makan';
            }
        } else {
            lamaInput.placeholder = kategori === 'Antibiotik' ? 'cth: 5-7' : 'cth: 3-5';
            if (/cefadroxil/.test(lowerName)) {
                frekSel.value = '2';
            } else if (kategori === 'Vitamin' || /vitamin|caviplex/.test(lowerName)) {
                frekSel.value = '1';
            } else {
                frekSel.value = '3';
            }
            if (!waktuSel.value || /kumur|oles tipis/i.test(waktuSel.value)) {
                waktuSel.value = 'Sesudah makan';
            }
        }

        recalcQtyFromFormula(row, false);
        syncResepSummary(row);
    }

    validasiSemuaStok();
    hitungSummaryBiaya();
}

function recalcQtyFromFormula(row, forceUnlock = false) {
    const sel = row.querySelector('.select-obat');
    const qtyInput = row.querySelector('.input-resep-qty');
    const hintEl = row.querySelector('.qty-calc-hint');
    if (!sel || !sel.value) {
        if (hintEl) hintEl.textContent = '';
        return;
    }

    if (forceUnlock) {
        delete qtyInput.dataset.manualQty;
    }

    const opt = sel.options[sel.selectedIndex];
    const satuan = opt.dataset.satuan || 'Unit';
    const isOral = isCountableOralUnit(satuan);
    const frekVal = row.querySelector('.select-frekuensi').value;
    const takaran = parseFloat(row.querySelector('.select-takaran').value || '1') || 1;
    const days = parseInt(row.querySelector('.input-lama-hari').value || '0', 10);

    if (!isOral) {
        if (qtyInput.dataset.manualQty !== '1') {
            qtyInput.value = 1;
            if (hintEl) {
                hintEl.className = 'qty-calc-hint text-muted';
                hintEl.textContent = `Per kemasan (${satuan})`;
            }
        }
        return;
    }

    const frekNum = /^\d+$/.test(frekVal) ? parseInt(frekVal, 10) : 0;

    if (frekNum > 0 && days > 0) {
        const autoQty = Math.max(1, Math.ceil(frekNum * takaran * days));
        if (qtyInput.dataset.manualQty !== '1') {
            qtyInput.value = autoQty;
            if (hintEl) {
                hintEl.className = 'qty-calc-hint text-success font-bold';
                hintEl.textContent = `Auto: ${frekNum}×${formatTakaranLabel(takaran)}×${days} hari`;
            }
        } else if (hintEl) {
            hintEl.className = 'qty-calc-hint text-warning';
            hintEl.innerHTML = `Manual (<a href="javascript:void(0)" onclick="resetAutoQty(this)" style="color:var(--primary); text-decoration:underline;">Auto: ${autoQty}</a>)`;
        }
    } else if (qtyInput.dataset.manualQty !== '1') {
        if (hintEl) {
            hintEl.className = 'qty-calc-hint text-muted';
            hintEl.textContent = frekVal === 'prn' ? 'Atur jumlah sesuai kebutuhan' : 'Isi Lama (Hari) utk hitung otomatis';
        }
    }
}

function resetAutoQty(linkEl) {
    const row = linkEl.closest('.resep-row');
    recalcQtyFromFormula(row, true);
    syncResepSummary(row);
    validasiSemuaStok();
    hitungSummaryBiaya();
}

function syncResepSummary(row) {
    const sel = row.querySelector('.select-obat');
    const dosisInput = row.querySelector('.input-resep-dosis');
    const signaInput = row.querySelector('.input-signa');
    const dosisHint = row.querySelector('.dosis-efektif-hint');
    const previewBox = row.querySelector('.resep-etiket-preview');
    const previewTxt = row.querySelector('.resep-etiket-text');
    const customWrap = row.querySelector('.resep-custom-waktu-wrap');

    const frekVal = row.querySelector('.select-frekuensi').value;
    const waktuVal = row.querySelector('.select-waktu').value;
    const customVal = (row.querySelector('.input-waktu-custom').value || '').trim();

    if (customWrap) {
        customWrap.style.display = (frekVal === 'custom' || waktuVal === 'custom') ? 'block' : 'none';
    }

    if (!sel || !sel.value) {
        dosisInput.value = '';
        signaInput.value = '';
        if (dosisHint) dosisHint.textContent = '';
        if (previewBox) previewBox.style.display = 'none';
        return;
    }

    const opt = sel.options[sel.selectedIndex];
    const nama = opt.dataset.nama || '';
    const satuan = opt.dataset.satuan || 'Unit';
    const isOral = isCountableOralUnit(satuan);
    const strength = parseStrengthFromName(nama);
    const takaran = parseFloat(row.querySelector('.select-takaran').value || '1') || 1;
    const takaranLbl = formatTakaranLabel(takaran);
    const days = parseInt(row.querySelector('.input-lama-hari').value || '0', 10);
    const qty = parseInt(row.querySelector('.input-resep-qty').value || '1', 10) || 1;

    const takaranHidden = row.querySelector('.input-resep-takaran');
    if (takaranHidden) {
        takaranHidden.value = String(takaran);
    }

    // 1. Hitung Dosis per Pakai secara otomatis (tetapi tetap menghormati editan manual dokter!)
    let autoDosisText = '';
    if (strength) {
        const isMassUnit = ['mg', 'mcg', 'g', 'gr'].includes(strength.unit.toLowerCase());
        if (isOral && isMassUnit && Math.abs(takaran - 1) >= 0.01) {
            const effVal = formatNumClean(strength.value * takaran);
            autoDosisText = `${effVal}${strength.unit} (${takaranLbl} ${satuan})`;
        } else {
            autoDosisText = strength.raw;
        }
    } else {
        autoDosisText = isOral ? `${takaranLbl} ${satuan}` : satuan;
    }

    let dosisText = '';
    if (dosisInput.dataset.manualDosis === '1') {
        dosisText = (dosisInput.value || '').trim() || autoDosisText;
        if (dosisHint) {
            dosisHint.className = 'dosis-efektif-hint text-warning';
            dosisHint.innerHTML = `Manual (<a href="javascript:void(0)" onclick="resetAutoDosis(this)" style="color:var(--primary); text-decoration:underline;">Auto: ${escapeHtml(autoDosisText)}</a>)`;
        }
    } else {
        dosisInput.value = autoDosisText;
        dosisText = autoDosisText;
        if (dosisHint) {
            dosisHint.className = 'dosis-efektif-hint text-muted';
            dosisHint.textContent = isOral
                ? (strength ? `Otomatis (${takaranLbl} × ${strength.raw}) • bisa diedit` : 'Otomatis • bisa diedit')
                : (strength ? `Sediaan ${strength.raw} • bisa diedit` : 'Pemakaian luar');
        }
    }

    // 2. Gabungkan Aturan Pakai (Signa) terstruktur untuk disimpan & dicetak di Etiket
    const waktuFinal = (waktuVal === 'custom') ? customVal : waktuVal;
    let signaText = '';
    if (frekVal === 'custom') {
        signaText = customVal || (waktuFinal || 'Sesuai anjuran dokter');
    } else if (frekVal === 'prn') {
        const base = isOral ? `Bila perlu (${takaranLbl} ${satuan})` : 'Bila perlu';
        signaText = waktuFinal ? `${base}, ${waktuFinal.charAt(0).toLowerCase() + waktuFinal.slice(1)}` : base;
    } else if (/^\d+$/.test(frekVal)) {
        const base = isOral ? `${frekVal}x${takaranLbl} ${satuan}` : `${frekVal}x sehari`;
        signaText = waktuFinal ? `${base}, ${waktuFinal.charAt(0).toLowerCase() + waktuFinal.slice(1)}` : base;
    } else {
        signaText = waktuFinal || 'Sesuai anjuran dokter';
    }
    signaInput.value = signaText;

    // 3. Tampilkan Live Preview Etiket Farmasi Standar Indonesia (R/ ... No. ... S: ...)
    if (previewBox && previewTxt) {
        const lamaPart = days > 0 ? ` &bull; Selama <strong>${days} hari</strong>` : '';
        previewTxt.innerHTML = `<strong>R/ ${escapeHtml(nama)}</strong> &mdash; <strong>No. ${qty} ${escapeHtml(satuan)}</strong> &bull; <strong>S:</strong> ${escapeHtml(signaText)} <span class="badge badge-info" style="font-size:11px;">${escapeHtml(dosisText)}</span>${lamaPart}`;
        previewBox.style.display = 'block';
    }
}

function onTakaranChange(selectEl) {
    const row = selectEl.closest('.resep-row');
    // Saat dokter mengubah Sekali Pakai (mis. 1 -> 1/2 atau 2), perbarui dosis efektif & jumlah otomatis
    const dosisInput = row.querySelector('.input-resep-dosis');
    if (dosisInput) delete dosisInput.dataset.manualDosis;
    onResepFormulaChange(selectEl);
}

function onDosisManualChange(inputEl) {
    const row = inputEl.closest('.resep-row');
    inputEl.dataset.manualDosis = '1';
    syncResepSummary(row);
    validasiSemuaStok();
}

function resetAutoDosis(linkEl) {
    const row = linkEl.closest('.resep-row');
    const dosisInput = row.querySelector('.input-resep-dosis');
    if (dosisInput) delete dosisInput.dataset.manualDosis;
    syncResepSummary(row);
}

function onResepFormulaChange(inputEl) {
    const row = inputEl.closest('.resep-row');
    // Setiap dokter mengubah Frekuensi / Takaran / Lama Hari, otomatis hitung ulang jumlahnya
    recalcQtyFromFormula(row, true);
    syncResepSummary(row);
    validasiSemuaStok();
    hitungSummaryBiaya();
}

function onQtyChange(inputEl) {
    const row = inputEl.closest('.resep-row');
    inputEl.dataset.manualQty = '1';
    recalcQtyFromFormula(row, false);
    syncResepSummary(row);
    validasiSemuaStok();
    hitungSummaryBiaya();
}

function gunakanSisaStok(btnEl) {
    const row = btnEl.closest('.resep-row');
    const sel = row.querySelector('.select-obat');
    if (!sel || !sel.value) return;
    const opt = sel.options[sel.selectedIndex];
    const stokTotal = parseInt(opt.dataset.stok || '0', 10);
    const satuan = opt.dataset.satuan || 'Unit';
    const qtyInput = row.querySelector('.input-resep-qty');
    const diminta = parseInt(qtyInput.value || '1', 10);

    // Hitung sisa stok yang masih bebas (dikurangi baris lain dengan obat yang sama)
    let terpakaiBarisLain = 0;
    document.querySelectorAll('.resep-row').forEach(r => {
        if (r === row) return;
        const s = r.querySelector('.select-obat');
        if (s && s.value === sel.value) {
            terpakaiBarisLain += (parseInt(r.querySelector('.input-resep-qty').value || '0', 10) || 0);
        }
    });
    const sisaTersedia = Math.max(0, stokTotal - terpakaiBarisLain);

    if (sisaTersedia <= 0) {
        Swal.fire({
            icon: 'info',
            title: 'Stok Sudah Terpakai Habis',
            text: 'Seluruh sisa stok obat ini sudah dipakai pada baris resep lain.',
            confirmButtonColor: '#2BB5A0'
        });
        return;
    }

    const kurang = Math.max(1, diminta - sisaTersedia);
    qtyInput.value = sisaTersedia;
    qtyInput.dataset.manualQty = '1';

    const catInput = row.querySelector('.input-resep-catatan');
    const noteText = `Stok apotek klinik hanya tersedia ${sisaTersedia} ${satuan}; silakan beli sisa ${kurang} ${satuan} di apotek luar.`;
    const existing = (catInput.value || '').trim();
    if (!existing.includes('apotek luar')) {
        catInput.value = existing ? `${existing}. ${noteText}` : noteText;
    }

    recalcQtyFromFormula(row, false);
    syncResepSummary(row);
    validasiSemuaStok();
    hitungSummaryBiaya();
}

function validasiSemuaStok() {
    const rows = Array.from(document.querySelectorAll('.resep-row'));
    const totalsByObat = {};

    rows.forEach(row => {
        const sel = row.querySelector('.select-obat');
        const qtyInput = row.querySelector('.input-resep-qty');
        if (!sel || !sel.value) return;
        const idObat = sel.value;
        const qty = parseInt(qtyInput.value || '0', 10) || 0;
        const opt = sel.options[sel.selectedIndex];
        if (!totalsByObat[idObat]) {
            totalsByObat[idObat] = {
                nama: opt.dataset.nama || 'Obat',
                stok: parseInt(opt.dataset.stok || '0', 10),
                satuan: opt.dataset.satuan || 'Unit',
                total: 0
            };
        }
        totalsByObat[idObat].total += qty;
    });

    let firstError = null;

    rows.forEach(row => {
        const sel = row.querySelector('.select-obat');
        const alertBox = row.querySelector('.resep-stock-alert');
        const msgEl = row.querySelector('.resep-stock-msg');
        const qtyInput = row.querySelector('.input-resep-qty');

        if (!sel || !sel.value) {
            alertBox.style.display = 'none';
            // Cek jika user mengisi detail dosis/aturan/hari/catatan tapi lupa pilih obatnya
            const dosis = (row.querySelector('.input-resep-dosis').value || '').trim();
            const frek = (row.querySelector('.select-frekuensi').value || '').trim();
            const waktu = (row.querySelector('.select-waktu').value || '').trim();
            const lama = (row.querySelector('.input-lama-hari').value || '').trim();
            const cat = (row.querySelector('.input-resep-catatan').value || '').trim();
            if ((dosis || frek || waktu || lama || cat) && !firstError) {
                firstError = {
                    title: 'Obat Belum Dipilih',
                    message: 'Ada baris resep yang sudah diisi dosis/aturan minum/lama hari/catatannya, namun nama obatnya belum dipilih dari dropdown.'
                };
            }
            return;
        }

        const info = totalsByObat[sel.value];
        const qty = parseInt(qtyInput.value || '0', 10) || 0;

        if (qty <= 0) {
            alertBox.style.display = 'block';
            msgEl.textContent = 'Jumlah obat minimal 1 ' + info.satuan + '.';
            if (!firstError) {
                firstError = {
                    title: 'Jumlah Obat Tidak Valid',
                    message: `Jumlah untuk <strong>${escapeHtml(info.nama)}</strong> harus minimal 1 ${escapeHtml(info.satuan)}.`
                };
            }
        } else if (info.total > info.stok) {
            alertBox.style.display = 'block';
            msgEl.textContent = `Melebihi stok apotek! Tersedia ${info.stok} ${info.satuan}, total diminta ${info.total} ${info.satuan}.`;
            if (!firstError) {
                firstError = {
                    title: 'Stok Obat Tidak Mencukupi',
                    message: `Permintaan <strong>${escapeHtml(info.nama)}</strong> (${info.total} ${escapeHtml(info.satuan)}) melebihi stok apotek (${info.stok} ${escapeHtml(info.satuan)}).<br><br>Silakan klik tombol <strong>"Ambil Sisa Stok &amp; Tambah Catatan Beli Luar"</strong> atau kurangi jumlahnya.`
                };
            }
        } else {
            alertBox.style.display = 'none';
        }
    });

    return firstError ? { valid: false, ...firstError } : { valid: true };
}
</script>
<?php
}, 'panel_antrian');

