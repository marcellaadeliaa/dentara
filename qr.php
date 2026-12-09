<?php
/**
 * DENTARA - QR Code Generator Endpoint
 * File: qr.php
 * Parameter: ?kode=ABC123
 */

require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/phpqrcode/qrlib.php';

$kode = trim($_GET['kode'] ?? '');
$data = trim($_GET['data'] ?? '');

if ($data !== '') {
    // Mode payload QRIS / data bebas (3 - 512 karakter ASCII aman)
    if (strlen($data) < 3 || strlen($data) > 512 || !preg_match('/^[\x20-\x7E]+$/', $data)) {
        http_response_code(400);
        header('Content-Type: text/plain');
        echo 'Data QR tidak valid.';
        exit;
    }
    $payload = $data;
} else {
    // Mode kode booking: hanya alfanumerik 3-20 karakter
    if (empty($kode) || !preg_match('/^[A-Za-z0-9\-\/]{3,20}$/', $kode)) {
        http_response_code(400);
        header('Content-Type: text/plain');
        echo 'Kode tidak valid.';
        exit;
    }
    $payload = $kode;
}

// Generate PNG QR Code langsung ke output stream
QRcode::png($payload, false, QR_ECLEVEL_M, 5, 2);
exit;

