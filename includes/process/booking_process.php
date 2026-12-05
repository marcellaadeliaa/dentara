<?php
/**
 * DENTARA - Online Booking Process
 * File: includes/process/booking_process.php
 */

require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../db_connect.php';
require_once __DIR__ . '/../auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . base_url('booking.php'));
    exit;
}

if (!verify_csrf()) {
    set_flash('error', 'Token Tidak Valid', 'Sesi booking Anda telah kedaluwarsa. Silakan ulangi.');
    header('Location: ' . base_url('booking.php'));
    exit;
}

$id_dokter  = (int)($_POST['id_dokter'] ?? 0);
$id_layanan = !empty($_POST['id_layanan']) ? (int)$_POST['id_layanan'] : null;
$tanggal    = trim($_POST['tanggal'] ?? '');
$jam        = trim($_POST['jam'] ?? '');
$keluhan    = trim($_POST['keluhan'] ?? '');

$id_pasien  = !empty($_POST['id_pasien']) ? (int)$_POST['id_pasien'] : null;
$nama_tamu  = trim($_POST['nama_tamu'] ?? '');
$no_hp_tamu = trim($_POST['no_hp_tamu'] ?? '');
$id_plan    = !empty($_POST['id_plan']) ? (int)$_POST['id_plan'] : 0;

$back_url = base_url('booking.php' . ($id_plan > 0 ? '?id_plan=' . $id_plan : ''));

// Validasi dasar
if (!$id_dokter || empty($tanggal) || empty($jam)) {
    set_flash('warning', 'Data Belum Lengkap', 'Pilih dokter, tanggal kunjungan, dan jam layanan.');
    header('Location: ' . $back_url);
    exit;
}

if (!$id_pasien && (empty($nama_tamu) || empty($no_hp_tamu))) {
    set_flash('warning', 'Identitas Diperlukan', 'Nama lengkap dan nomor WhatsApp wajib diisi.');
    header('Location: ' . $back_url);
    exit;
}

try {
    $res = buat_reservasi_pasien($pdo, [
        'id_dokter'  => $id_dokter,
        'id_pasien'  => $id_pasien,
        'id_layanan' => $id_layanan,
        'tanggal'    => $tanggal,
        'jam'        => $jam,
        'keluhan'    => $keluhan,
        'nama_tamu'  => $nama_tamu,
        'no_hp_tamu' => $no_hp_tamu,
        'sumber'     => 'online',
        'id_plan'    => $id_plan,
    ]);

    $kode_booking = $res['kode_booking'];
    set_flash('success', 'Booking Sukses!', "Reservasi Anda berhasil! Kode Booking: {$kode_booking}");
    header('Location: ' . base_url('booking_sukses.php?kode=' . $kode_booking));
    exit;

} catch (Exception $e) {
    set_flash('warning', 'Tidak Dapat Memproses Booking', $e->getMessage());
    header('Location: ' . $back_url);
    exit;
}

