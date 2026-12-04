<?php
/**
 * DENTARA - Logout Handler
 * File: includes/process/logout.php
 */

require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../db_connect.php';

// Deteksi role sebelum sesi dihancurkan
$req_type = $_GET['type'] ?? '';
$is_staff = !empty($_SESSION['id_pengguna']) || $req_type === 'staff';
$is_patient = !empty($_SESSION['id_akun_pasien']) || $req_type === 'pasien';

if (!empty($_SESSION['id_pengguna'])) {
    catat_log($pdo, 'LOGOUT_STAFF', "Staff {$_SESSION['nama_lengkap']} ({$_SESSION['role']}) keluar sistem.", (int)$_SESSION['id_pengguna']);
}

// Hapus seluruh session
$_SESSION = [];
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $params["path"], $params["domain"],
        $params["secure"], $params["httponly"]
    );
}
session_destroy();
session_start();

set_flash('info', 'Sampai Jumpa!', 'Anda telah berhasil keluar dari sistem DENTARA.');

// Jika parameter eksplisit ?type=pasien diberikan, arahkan ke login_pasien.php
if ($req_type === 'pasien') {
    header('Location: ' . base_url('login_pasien.php'));
    exit;
}

// Jika staff yang logout, arahkan kembali ke login_staff.php
if ($is_staff) {
    header('Location: ' . base_url('login_staff.php'));
    exit;
}

// Jika pasien yang logout, arahkan ke login_pasien.php
if ($is_patient) {
    header('Location: ' . base_url('login_pasien.php'));
    exit;
}

// Default fallback untuk keamanan diarahkan ke login_staff.php
header('Location: ' . base_url('login_staff.php'));
exit;

