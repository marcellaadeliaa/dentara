<?php
/**
 * DENTARA API - Cek Kuota & Status Jadwal Dokter
 * File: api/cek_kuota.php
 */

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../includes/helpers.php';
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
require_once __DIR__ . '/../includes/db_connect.php';

$dokter_id = (int)($_GET['dokter'] ?? 0);
$tanggal   = trim($_GET['tanggal'] ?? '');

try {
    echo json_encode(cek_ketersediaan_jadwal_dokter($pdo, $dokter_id, $tanggal));
} catch (Exception $e) {
    echo json_encode([
        'status'  => false,
        'message' => 'Error: ' . $e->getMessage()
    ]);
}

