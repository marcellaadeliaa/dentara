<?php
/**
 * DENTARA - Portal Pasien: Kelola Janji Temu
 * File: pasien/janji_temu.php
 */

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout_pasien.php';

require_patient();
ensure_rating_keluhan_tables($pdo);

$id_akun = (int)$_SESSION['id_akun_pasien'];
$id_pasien_aktif = (int)($_SESSION['id_pasien_aktif'] ?? 0);

// Handle POST actions: Batal Mandiri & Reschedule
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        set_flash('error', 'Token Tidak Valid', 'Sesi Anda telah kedaluwarsa.');
        header('Location: ' . base_url('pasien/janji_temu.php'));
        exit;
    }

    $action = $_POST['action'] ?? '';
    $id_reservasi = (int)($_POST['id_reservasi'] ?? 0);

    // Pastikan reservasi milik akun pasien ini
    $stmt_check = $pdo->prepare("
        SELECT r.*, p.id_akun 
        FROM reservasi r 
        JOIN pasien p ON r.id_pasien = p.id_pasien 
        WHERE r.id_reservasi = ? AND p.id_akun = ?
    ");
    $stmt_check->execute([$id_reservasi, $id_akun]);
    $res = $stmt_check->fetch();

    if (!$res) {
        set_flash('error', 'Tidak Ditemukan', 'Reservasi tidak ditemukan atau bukan milik akun Anda.');
        header('Location: ' . base_url('pasien/janji_temu.php'));
        exit;
    }

    if ($action === 'batalkan') {
        // Aturan: Tidak boleh membatalkan jika kurang dari 2 jam sebelum jadwal
        $schedule_timestamp = strtotime($res['tanggal'] . ' ' . $res['jam']);
        $diff_hours = ($schedule_timestamp - time()) / 3600;

        if ($diff_hours < 2 && $diff_hours > 0) {
            set_flash('warning', 'Pembatalan Terlambat', 'Pembatalan mandiri tidak diizinkan kurang dari 2 jam sebelum jadwal. Silakan hubungi resepsionis via WhatsApp.');
            header('Location: ' . base_url('pasien/janji_temu.php'));
            exit;
        }

        $stmt_upd = $pdo->prepare("UPDATE reservasi SET status = 'dibatalkan' WHERE id_reservasi = ?");
        $stmt_upd->execute([$id_reservasi]);

        // Batalkan juga di tabel antrian jika sudah terbit
        $stmt_ant = $pdo->prepare("DELETE FROM antrian WHERE id_reservasi = ? AND status = 'menunggu'");
        $stmt_ant->execute([$id_reservasi]);

        // Kembalikan status treatment_plan terkait agar bisa dibooking ulang pasien
        $stmt_tp_reset = $pdo->prepare("UPDATE treatment_plan SET id_reservasi = NULL, status = 'direncanakan' WHERE id_reservasi = ?");
        $stmt_tp_reset->execute([$id_reservasi]);

        set_flash('success', 'Berhasil Dibatalkan', "Reservasi kode {$res['kode_booking']} telah dibatalkan.");
        header('Location: ' . base_url('pasien/janji_temu.php'));
        exit;
    }

    if ($action === 'reschedule') {
        $tanggal_baru = trim($_POST['tanggal_baru'] ?? '');
        $jam_baru     = trim($_POST['jam_baru'] ?? '');
        $alasan       = trim($_POST['alasan_reschedule'] ?? '');

        if (empty($tanggal_baru) || empty($jam_baru) || $tanggal_baru < date('Y-m-d')) {
            set_flash('warning', 'Tanggal Tidak Valid', 'Pilih tanggal kunjungan yang sah.');
            header('Location: ' . base_url('pasien/janji_temu.php'));
            exit;
        }

        $stmt_upd = $pdo->prepare("
            UPDATE reservasi 
            SET tanggal = ?, jam = ?, status = 'menunggu', catatan_reschedule = ? 
            WHERE id_reservasi = ?
        ");
        $stmt_upd->execute([$tanggal_baru, $jam_baru, $alasan, $id_reservasi]);

        set_flash('success', 'Pengajuan Reschedule Terkirim', "Jadwal baru tanggal " . tanggal_indo($tanggal_baru) . " telah diajukan ke resepsionis untuk konfirmasi.");
        header('Location: ' . base_url('pasien/janji_temu.php'));
        exit;
    }

    if ($action === 'simpan_rating') {
        if ($res['status'] !== 'selesai') {
            set_flash('warning', 'Belum Selesai', 'Rating hanya dapat diberikan setelah kunjungan selesai.');
            header('Location: ' . base_url('pasien/janji_temu.php'));
            exit;
        }
        $rating = (int)($_POST['rating'] ?? 0);
        if ($rating < 1 || $rating > 5) {
            set_flash('warning', 'Pilih Bintang', 'Silakan pilih nilai rating antara 1 sampai 5 bintang.');
            header('Location: ' . base_url('pasien/janji_temu.php'));
            exit;
        }
        $ulasan = trim((string)($_POST['ulasan'] ?? ''));

        $stmt_rat = $pdo->prepare("
            INSERT INTO rating_kunjungan (id_reservasi, id_pasien, id_dokter, rating, ulasan)
            VALUES (?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE rating = VALUES(rating), ulasan = VALUES(ulasan)
        ");
        $stmt_rat->execute([
            $id_reservasi,
            (int)$res['id_pasien'],
            (int)$res['id_dokter'],
            $rating,
            $ulasan !== '' ? $ulasan : null,
        ]);

        $stmt_rid = $pdo->prepare("SELECT id_rating FROM rating_kunjungan WHERE id_reservasi = ? LIMIT 1");
        $stmt_rid->execute([$id_reservasi]);
        $id_rating = (int)$stmt_rid->fetchColumn() ?: null;

        if (!empty($_POST['ajukan_keluhan'])) {
            $kategori_keluhan = trim((string)($_POST['kategori_keluhan'] ?? 'Pelayanan Dokter')) ?: 'Pelayanan Dokter';
            $isi_keluhan      = trim((string)($_POST['isi_keluhan'] ?? ''));
            if ($isi_keluhan === '') {
                set_flash('warning', 'Keluhan Kosong', 'Rating tersimpan, namun detail keluhan tidak boleh kosong jika ingin diajukan.');
                header('Location: ' . base_url('pasien/janji_temu.php'));
                exit;
            }
            $pdo->prepare("
                INSERT INTO keluhan_dokter (id_reservasi, id_pasien, id_dokter, id_rating, kategori, isi_keluhan, status)
                VALUES (?, ?, ?, ?, ?, ?, 'baru')
            ")->execute([
                $id_reservasi,
                (int)$res['id_pasien'],
                (int)$res['id_dokter'],
                $id_rating,
                $kategori_keluhan,
                $isi_keluhan,
            ]);
            catat_log($pdo, 'KELUHAN_DOKTER', "Pasien mengajukan keluhan privat untuk kunjungan #{$res['kode_booking']}");
            set_flash('success', 'Rating & Keluhan Terkirim', 'Terima kasih atas penilaian Anda. Keluhan Anda telah diteruskan secara privat langsung ke Admin Klinik.');
        } else {
            set_flash('success', 'Rating Tersimpan', 'Terima kasih! Penilaian kunjungan Anda berhasil disimpan.');
        }

        header('Location: ' . base_url('pasien/janji_temu.php'));
        exit;
    }

    if ($action === 'ajukan_keluhan') {
        if ($res['status'] !== 'selesai') {
            set_flash('warning', 'Belum Selesai', 'Keluhan kunjungan hanya dapat diajukan untuk kunjungan yang telah selesai.');
            header('Location: ' . base_url('pasien/janji_temu.php'));
            exit;
        }
        $kategori_keluhan = trim((string)($_POST['kategori_keluhan'] ?? 'Pelayanan Dokter')) ?: 'Pelayanan Dokter';
        $isi_keluhan      = trim((string)($_POST['isi_keluhan'] ?? ''));
        if ($isi_keluhan === '') {
            set_flash('warning', 'Isi Keluhan Kosong', 'Mohon tuliskan detail keluhan Anda agar Admin dapat menindaklanjuti.');
            header('Location: ' . base_url('pasien/janji_temu.php'));
            exit;
        }

        $stmt_rid = $pdo->prepare("SELECT id_rating FROM rating_kunjungan WHERE id_reservasi = ? LIMIT 1");
        $stmt_rid->execute([$id_reservasi]);
        $id_rating = (int)$stmt_rid->fetchColumn() ?: null;

        $pdo->prepare("
            INSERT INTO keluhan_dokter (id_reservasi, id_pasien, id_dokter, id_rating, kategori, isi_keluhan, status)
            VALUES (?, ?, ?, ?, ?, ?, 'baru')
        ")->execute([
            $id_reservasi,
            (int)$res['id_pasien'],
            (int)$res['id_dokter'],
            $id_rating,
            $kategori_keluhan,
            $isi_keluhan,
        ]);
        catat_log($pdo, 'KELUHAN_DOKTER', "Pasien mengajukan keluhan privat untuk kunjungan #{$res['kode_booking']}");
        set_flash('success', 'Keluhan Terkirim ke Admin', 'Laporan keluhan Anda telah diteruskan secara privat dan hanya dapat dibaca oleh Admin Klinik.');
        header('Location: ' . base_url('pasien/janji_temu.php'));
        exit;
    }
}

render_patient_layout('Daftar Janji Temu', function() use ($id_pasien_aktif) {
    global $pdo;

    $stmt = $pdo->prepare("
        SELECT r.*, 
               u.nama_lengkap as nama_dokter, d.spesialisasi,
               l.nama_layanan,
               a.nomor_antrian, a.kode_antrian, a.nama_ruangan,
               rk.id_rating, rk.rating AS nilai_rating, rk.ulasan AS isi_ulasan,
               (SELECT k.id_keluhan FROM keluhan_dokter k WHERE k.id_reservasi = r.id_reservasi ORDER BY k.id_keluhan DESC LIMIT 1) AS id_keluhan,
               (SELECT k.status FROM keluhan_dokter k WHERE k.id_reservasi = r.id_reservasi ORDER BY k.id_keluhan DESC LIMIT 1) AS status_keluhan,
               (SELECT k.kategori FROM keluhan_dokter k WHERE k.id_reservasi = r.id_reservasi ORDER BY k.id_keluhan DESC LIMIT 1) AS kategori_keluhan,
               (SELECT k.tanggapan_admin FROM keluhan_dokter k WHERE k.id_reservasi = r.id_reservasi ORDER BY k.id_keluhan DESC LIMIT 1) AS tanggapan_admin
        FROM reservasi r
        JOIN dokter d ON r.id_dokter = d.id_dokter
        JOIN pengguna u ON d.id_pengguna = u.id_pengguna
        LEFT JOIN layanan l ON r.id_layanan = l.id_layanan
        LEFT JOIN antrian a ON a.id_reservasi = r.id_reservasi
        LEFT JOIN rating_kunjungan rk ON rk.id_reservasi = r.id_reservasi
        WHERE r.id_pasien = ?
        ORDER BY r.tanggal DESC, r.jam DESC
    ");
    $stmt->execute([$id_pasien_aktif]);
    $reservasis = $stmt->fetchAll();

    $rencana_kontrol_list = get_rencana_kontrol_pasien($pdo, (int)$id_pasien_aktif);
?>
<div class="fade-in">
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-4 mb-6">
        <div>
            <h1 style="font-size:var(--text-2xl); margin-bottom:4px;">Kelola Janji Temu</h1>
            <p class="text-muted" style="margin:0;">Riwayat jadwal kunjungan, anjuran kontrol dari dokter, reschedule, dan tiket antrean Anda.</p>
        </div>
        <a href="<?= base_url('booking.php') ?>" class="btn btn-primary btn-md no-spa">
            <i class="bx bx-calendar-plus"></i> Booking Janji Baru
        </a>
    </div>

    <!-- ANJURAN KONTROL LANJUTAN DARI DOKTER -->
    <?php if (!empty($rencana_kontrol_list)): ?>
    <div class="card p-5 mb-6" style="border-left:5px solid var(--primary); background:rgba(43,181,160,0.04);">
        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
            <h3 style="font-size:17px; margin:0; color:var(--primary);">
                <i class="bx bx-calendar-check"></i> Rencana Konsultasi / Kontrol Lanjutan dari Dokter
            </h3>
            <span class="badge badge-mint"><?= count($rencana_kontrol_list) ?> Rencana Aktif</span>
        </div>
        <div style="display:flex; flex-direction:column; gap:10px;">
            <?php foreach ($rencana_kontrol_list as $tp):
                $sudah_dibooking = !empty($tp['kode_booking']);
            ?>
                <div class="p-3 rounded d-flex justify-content-between align-items-center flex-wrap gap-3" style="background:var(--surface); border:1px solid var(--border-color);">
                    <div>
                        <div class="d-flex align-items-center gap-2 flex-wrap mb-1">
                            <?php if ($sudah_dibooking): ?>
                                <span class="badge badge-success">Sudah Dibooking (#<?= e($tp['kode_booking']) ?>)</span>
                                <span style="font-size:12.5px; font-weight:700;">
                                    <?= tanggal_indo($tp['tanggal_booking'], true) ?> &bull; <?= substr($tp['jam_booking'], 0, 5) ?> WIB
                                </span>
                            <?php else: ?>
                                <span class="badge badge-warning">Belum Dibooking</span>
                                <span style="font-size:12.5px; font-weight:700;">
                                    <?= !empty($tp['tanggal_kontrol_berikut']) ? 'Anjuran Dokter: ' . tanggal_indo($tp['tanggal_kontrol_berikut'], true) : 'Tanggal fleksibel (pilih sendiri)' ?>
                                </span>
                            <?php endif; ?>
                        </div>
                        <div style="font-weight:700; font-size:14px;"><?= e($tp['rencana']) ?></div>
                        <div style="font-size:12px; color:var(--text-muted);"><?= e($tp['nama_dokter']) ?> (<?= e(format_spesialisasi_dokter($tp['spesialisasi'])) ?>)</div>
                    </div>
                    <div>
                        <?php if ($sudah_dibooking): ?>
                            <a href="<?= base_url('booking_sukses.php?kode=' . urlencode($tp['kode_booking'])) ?>" class="btn btn-secondary btn-sm no-spa">
                                <i class="bx bx-qr"></i> Lihat Tiket
                            </a>
                        <?php else: ?>
                            <a href="<?= base_url('booking.php?id_plan=' . (int)$tp['id_plan']) ?>" class="btn btn-primary btn-sm no-spa">
                                <i class="bx bx-calendar-plus"></i> Booking Kontrol Sekarang
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <?php if (empty($reservasis)): ?>
        <div class="card empty-state">
            <?= render_mascot('thinking', 110) ?>
            <div class="empty-state-title">Belum Ada Janji Temu</div>
            <div class="empty-state-desc">Profil pasien ini belum memiliki riwayat reservasi. Buat janji temu pertama sekarang!</div>
            <a href="<?= base_url('booking.php') ?>" class="btn btn-primary btn-md">
                <i class="bx bx-calendar-plus"></i> Buat Janji Sekarang
            </a>
        </div>
    <?php else: ?>
        <div style="display:flex; flex-direction:column; gap:16px;">
            <?php foreach ($reservasis as $res): 
                $badge_class = match($res['status']) {
                    'dikonfirmasi' => 'badge-success',
                    'check_in'     => 'badge-info badge-pulse',
                    'selesai'      => 'badge-mint',
                    'dibatalkan'   => 'badge-danger',
                    default        => 'badge-warning'
                };
                $can_cancel = in_array($res['status'], ['menunggu', 'dikonfirmasi']) && $res['tanggal'] >= date('Y-m-d');
                $ruang_res = resolve_info_ruang_dokter($pdo, (int)$res['id_dokter'], $res['tanggal'], $res['jam']);
                $nama_ruang_res = $res['nama_ruangan'] ?: $ruang_res['nama_ruangan'];
            ?>
            <div class="card p-5 card-hover">
                <div class="d-flex align-items-center justify-content-between flex-wrap gap-3 mb-3">
                    <div class="d-flex align-items-center gap-2">
                        <span class="badge <?= $badge_class ?>"><?= strtoupper($res['status']) ?></span>
                        <span style="font-family:var(--font-heading); font-size:18px; font-weight:700; color:var(--primary);">
                            #<?= e($res['kode_booking']) ?>
                        </span>
                        <?php if ($res['nomor_antrian']): ?>
                            <span class="badge badge-purple">Antrean <?= e(format_kode_antrian($res['kode_antrian'] ?? null, (int)$res['nomor_antrian'], $ruang_res['prefix'])) ?></span>
                        <?php endif; ?>
                    </div>

                    <div style="font-size:13px; color:var(--text-muted); font-weight:700;">
                        <i class="bx bx-calendar"></i> <?= tanggal_indo($res['tanggal'], true) ?> pukul <?= substr($res['jam'], 0, 5) ?> WIB
                    </div>
                </div>

                <div class="grid grid-cols-3 gap-4" style="font-size:14px; border-top:1px solid var(--border-color); padding-top:12px;">
                    <div>
                        <span class="text-muted" style="display:block; font-size:12px;">Dokter Pemeriksa</span>
                        <strong><?= e($res['nama_dokter']) ?></strong>
                        <span style="display:block; font-size:12px; color:var(--accent);"><?= e(format_spesialisasi_dokter($res['spesialisasi'])) ?></span>
                        <span style="display:block; font-size:12px; color:var(--primary); font-weight:600; margin-top:2px;"><i class="bx bx-door-open"></i> <?= e($nama_ruang_res) ?></span>
                    </div>

                    <div>
                        <span class="text-muted" style="display:block; font-size:12px;">Layanan</span>
                        <strong><?= e($res['nama_layanan'] ?: 'Pemeriksaan Umum') ?></strong>
                    </div>

                    <div>
                        <span class="text-muted" style="display:block; font-size:12px;">Keluhan</span>
                        <span><?= e($res['keluhan'] ?: '-') ?></span>
                    </div>
                </div>

                <?php if ($res['catatan_reschedule']): ?>
                <div class="mt-3 p-2" style="background:var(--warning-light); color:var(--warning-dark); font-size:12px; border-radius:var(--radius-sm);">
                    <i class="bx bx-time"></i> Catatan Reschedule: <?= e($res['catatan_reschedule']) ?>
                </div>
                <?php endif; ?>

                <?php if ($res['status'] === 'selesai' && (!empty($res['nilai_rating']) || !empty($res['id_keluhan']))): ?>
                <div class="mt-3 d-flex flex-column gap-2">
                    <?php if (!empty($res['nilai_rating'])): ?>
                    <div class="p-2 px-3 rounded d-flex align-items-center justify-content-between flex-wrap gap-2" style="background:rgba(245,158,11,0.08); border:1px solid rgba(245,158,11,0.28); font-size:13px;">
                        <div>
                            <span style="color:#D97706; font-weight:800;">
                                <?php for ($s = 1; $s <= 5; $s++): ?>
                                    <i class="bx <?= $s <= (int)$res['nilai_rating'] ? 'bxs-star' : 'bx-star' ?>"></i>
                                <?php endfor; ?>
                                <?= (int)$res['nilai_rating'] ?>/5
                            </span>
                            <?php if (!empty($res['isi_ulasan'])): ?>
                                <span class="text-muted" style="margin-left:8px;">&ldquo;<?= e($res['isi_ulasan']) ?>&rdquo;</span>
                            <?php endif; ?>
                        </div>
                        <span class="badge badge-gold" style="font-size:10.5px;">Sudah Dinilai</span>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($res['id_keluhan'])):
                        $stKel = $res['status_keluhan'] ?? 'baru';
                        $kelBadge = $stKel === 'selesai' ? 'badge-success' : ($stKel === 'diproses' ? 'badge-info' : 'badge-warning');
                        $kelLabel = $stKel === 'selesai' ? 'Ditanggapi Admin' : ($stKel === 'diproses' ? 'Diproses Admin' : 'Diteruskan ke Admin');
                    ?>
                    <div class="p-2 px-3 rounded" style="background:rgba(239,68,68,0.06); border:1px solid rgba(239,68,68,0.22); font-size:12.5px;">
                        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                            <span>
                                <i class="bx bx-lock-alt text-danger"></i>
                                <strong>Keluhan Privat ke Admin</strong>
                                (<?= e($res['kategori_keluhan'] ?: 'Pelayanan Dokter') ?>)
                            </span>
                            <span class="badge <?= $kelBadge ?>" style="font-size:10.5px;"><?= $kelLabel ?></span>
                        </div>
                        <?php if (!empty($res['tanggapan_admin'])): ?>
                            <div class="mt-1 pt-1" style="border-top:1px dashed rgba(15,23,42,0.12); color:var(--text-main);">
                                <strong>Tanggapan Admin:</strong> <?= e($res['tanggapan_admin']) ?>
                            </div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <!-- Tombol Aksi -->
                <div class="d-flex justify-content-end flex-wrap gap-2 mt-4 pt-3" style="border-top:1px solid var(--border-color);">
                    <a href="<?= base_url('booking_sukses.php?kode=' . $res['kode_booking']) ?>" class="btn btn-secondary btn-sm">
                        <i class="bx bx-show"></i> Tiket & QR
                    </a>

                    <?php if ($res['status'] === 'selesai'):
                        $ratingPayload = json_encode([
                            'id_reservasi' => (int)$res['id_reservasi'],
                            'kode_booking' => $res['kode_booking'],
                            'nama_dokter'  => $res['nama_dokter'],
                            'tanggal'      => tanggal_indo($res['tanggal'], true),
                            'rating'       => (int)($res['nilai_rating'] ?? 5),
                            'has_rating'   => !empty($res['nilai_rating']),
                            'ulasan'       => $res['isi_ulasan'] ?? '',
                        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
                    ?>
                        <button type="button" class="btn btn-primary btn-sm" onclick='bukaModalRating(<?= $ratingPayload ?>, false)'>
                            <i class="bx bxs-star"></i> <?= !empty($res['nilai_rating']) ? 'Ubah Rating' : 'Beri Rating' ?>
                        </button>
                        <button type="button" class="btn btn-outline btn-sm" style="color:var(--danger); border-color:rgba(239,68,68,0.45);" onclick='bukaModalRating(<?= $ratingPayload ?>, true)'>
                            <i class="bx bx-message-square-error"></i> Ajukan Keluhan
                        </button>
                    <?php endif; ?>

                    <?php if ($can_cancel): ?>
                        <button type="button" class="btn btn-outline btn-sm" onclick="showRescheduleModal(<?= $res['id_reservasi'] ?>, '<?= $res['kode_booking'] ?>')">
                            <i class="bx bx-calendar-edit"></i> Reschedule
                        </button>
                        <button type="button" class="btn btn-danger btn-sm" onclick="confirmBatal(<?= $res['id_reservasi'] ?>, '<?= $res['kode_booking'] ?>')">
                            <i class="bx bx-x"></i> Batalkan
                        </button>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<!-- Form Hidden untuk Cancel -->
<form id="form-cancel" action="<?= base_url('pasien/janji_temu.php') ?>" method="POST" style="display:none;">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="batalkan">
    <input type="hidden" name="id_reservasi" id="cancel-id-reservasi">
</form>

<!-- MODAL RATING KUNJUNGAN & KELUHAN PRIVAT KE ADMIN -->
<div id="modal-rating-kunjungan" class="modal-backdrop" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.55); z-index:9999; align-items:center; justify-content:center; padding:16px;">
    <div class="card p-4" style="max-width:520px; width:100%; max-height:92vh; overflow-y:auto; background:var(--surface);">
        <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom">
            <div>
                <h4 style="margin:0; font-family:var(--font-heading);" id="modal-rk-title">Beri Rating Kunjungan</h4>
                <div class="text-muted" style="font-size:12px;" id="modal-rk-subtitle">-</div>
            </div>
            <button type="button" class="btn btn-ghost btn-sm" onclick="tutupModalRating()" style="font-size:20px;">&times;</button>
        </div>

        <form method="POST" action="<?= base_url('pasien/janji_temu.php') ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" id="rk-action" value="simpan_rating">
            <input type="hidden" name="id_reservasi" id="rk-id-reservasi" value="">
            <input type="hidden" name="rating" id="rk-rating-val" value="5">
            <input type="hidden" name="ajukan_keluhan" id="rk-ajukan-flag" value="0">

            <!-- Bagian Rating & Ulasan -->
            <div id="rk-rating-section">
                <div class="mb-3">
                    <label class="form-label font-bold" style="display:block;">Penilaian Pelayanan Dokter</label>
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <div class="d-flex align-items-center gap-1" id="rk-stars-wrap">
                            <?php for ($i = 1; $i <= 5; $i++): ?>
                                <button type="button" class="btn btn-ghost btn-sm star-pick-btn" data-val="<?= $i ?>" onclick="setRatingStars(<?= $i ?>)" style="padding:4px 6px; font-size:26px; color:#F59E0B;">
                                    <i class="bx bxs-star"></i>
                                </button>
                            <?php endfor; ?>
                        </div>
                        <span id="rk-rating-label" class="badge badge-gold" style="font-size:12px;">Sangat Puas (5/5)</span>
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label font-bold">Ulasan Singkat (Opsional)</label>
                    <textarea name="ulasan" id="rk-ulasan" class="form-control" rows="2" placeholder="Bagikan pengalaman Anda selama diperiksa dokter..."></textarea>
                </div>

                <div class="mb-3">
                    <button type="button" id="rk-toggle-keluhan-btn" class="btn btn-secondary btn-sm w-100" onclick="toggleKeluhanPanel()" style="justify-content:center; border-style:dashed;">
                        <i class="bx bx-message-square-error text-danger"></i> + Ajukan Keluhan tentang Dokter (Privat ke Admin)
                    </button>
                </div>
            </div>

            <!-- Panel Keluhan Privat (Hanya Terkirim ke Admin) -->
            <div id="rk-keluhan-panel" style="display:none; background:rgba(239,68,68,0.05); border:1px solid rgba(239,68,68,0.25); border-radius:12px; padding:12px 14px; margin-bottom:14px;">
                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
                    <span class="badge badge-danger" style="font-size:11px;">
                        <i class="bx bx-lock-alt"></i> Privat — Hanya Diteruskan ke Admin Klinik
                    </span>
                    <button type="button" id="rk-cancel-keluhan-btn" class="btn btn-ghost btn-sm" onclick="toggleKeluhanPanel(false)" style="font-size:11.5px; padding:2px 8px;">Tutup</button>
                </div>
                <p class="text-muted" style="font-size:12px; line-height:1.45; margin-bottom:10px;">
                    Keluhan mengenai dokter pemeriksa hanya dapat dibaca oleh <strong>Admin Klinik</strong> dan tidak ditampilkan ke dokter maupun halaman publik.
                </p>

                <div class="mb-2">
                    <label class="form-label font-bold" style="font-size:12.5px;">Kategori Keluhan</label>
                    <select name="kategori_keluhan" id="rk-keluhan-kategori" class="form-select">
                        <option value="Komunikasi & Sikap">Komunikasi &amp; Sikap Dokter</option>
                        <option value="Kenyamanan Tindakan">Kenyamanan / Rasa Sakit Tindakan</option>
                        <option value="Ketepatan Waktu">Ketepatan Waktu Pemeriksaan</option>
                        <option value="Penjelasan Perawatan">Penjelasan Diagnosa &amp; Biaya</option>
                        <option value="Lainnya">Lainnya</option>
                    </select>
                </div>

                <div>
                    <label class="form-label font-bold" style="font-size:12.5px;">Detail Keluhan ke Admin <span class="text-danger">*</span></label>
                    <textarea name="isi_keluhan" id="rk-keluhan-isi" class="form-control" rows="3" placeholder="Tuliskan keluhan Anda agar Admin Klinik dapat segera menindaklanjuti..."></textarea>
                </div>
            </div>

            <div class="d-flex justify-content-end gap-2">
                <button type="button" class="btn btn-secondary btn-sm" onclick="tutupModalRating()">Batal</button>
                <button type="submit" class="btn btn-primary btn-sm" id="rk-submit-btn">
                    <i class="bx bx-send"></i> Simpan Penilaian
                </button>
            </div>
        </form>
    </div>
</div>

<script>
const RATING_LABELS = {
    1: 'Kurang Sekali (1/5)',
    2: 'Kurang (2/5)',
    3: 'Cukup (3/5)',
    4: 'Puas (4/5)',
    5: 'Sangat Puas (5/5)'
};

function setRatingStars(val) {
    const score = Math.max(1, Math.min(5, parseInt(val, 10) || 5));
    document.getElementById('rk-rating-val').value = score;
    document.getElementById('rk-rating-label').innerText = RATING_LABELS[score] || (score + '/5');
    document.querySelectorAll('#rk-stars-wrap .star-pick-btn').forEach(btn => {
        const bVal = parseInt(btn.getAttribute('data-val'), 10);
        const icon = btn.querySelector('i');
        if (bVal <= score) {
            btn.style.color = '#F59E0B';
            if (icon) icon.className = 'bx bxs-star';
        } else {
            btn.style.color = '#CBD5E1';
            if (icon) icon.className = 'bx bx-star';
        }
    });
}

function toggleKeluhanPanel(forceState) {
    const panel = document.getElementById('rk-keluhan-panel');
    const flag = document.getElementById('rk-ajukan-flag');
    const isi = document.getElementById('rk-keluhan-isi');
    const toggleBtn = document.getElementById('rk-toggle-keluhan-btn');
    const isOpen = (typeof forceState === 'boolean') ? forceState : (panel.style.display === 'none');
    panel.style.display = isOpen ? 'block' : 'none';
    flag.value = isOpen ? '1' : '0';
    isi.required = isOpen;
    if (toggleBtn) {
        toggleBtn.style.display = isOpen ? 'none' : 'inline-flex';
    }
    updateRkSubmitText();
}

function updateRkSubmitText() {
    const act = document.getElementById('rk-action').value;
    const ajukan = document.getElementById('rk-ajukan-flag').value === '1';
    const btn = document.getElementById('rk-submit-btn');
    if (act === 'ajukan_keluhan') {
        btn.innerHTML = '<i class="bx bx-lock-alt"></i> Kirim Keluhan ke Admin';
    } else if (ajukan) {
        btn.innerHTML = '<i class="bx bx-send"></i> Simpan Rating &amp; Kirim Keluhan';
    } else {
        btn.innerHTML = '<i class="bx bx-check"></i> Simpan Penilaian';
    }
}

function bukaModalRating(data, directKeluhan) {
    const modal = document.getElementById('modal-rating-kunjungan');
    document.getElementById('rk-id-reservasi').value = data.id_reservasi;
    document.getElementById('modal-rk-subtitle').innerText =
        '#' + data.kode_booking + ' • ' + data.nama_dokter + ' (' + data.tanggal + ')';

    setRatingStars(data.rating || 5);
    document.getElementById('rk-ulasan').value = data.ulasan || '';
    document.getElementById('rk-keluhan-isi').value = '';
    document.getElementById('rk-keluhan-kategori').value = 'Komunikasi & Sikap';

    const ratingSec = document.getElementById('rk-rating-section');
    const cancelKelBtn = document.getElementById('rk-cancel-keluhan-btn');

    if (directKeluhan) {
        document.getElementById('modal-rk-title').innerText = 'Ajukan Keluhan Dokter (Ke Admin)';
        document.getElementById('rk-action').value = 'ajukan_keluhan';
        ratingSec.style.display = 'none';
        cancelKelBtn.style.display = 'none';
        toggleKeluhanPanel(true);
    } else {
        document.getElementById('modal-rk-title').innerText = data.has_rating ? 'Ubah Rating Kunjungan' : 'Beri Rating Kunjungan';
        document.getElementById('rk-action').value = 'simpan_rating';
        ratingSec.style.display = 'block';
        cancelKelBtn.style.display = 'inline-flex';
        toggleKeluhanPanel(false);
    }

    modal.style.display = 'flex';
    modal.classList.add('is-open');
}

function tutupModalRating() {
    const modal = document.getElementById('modal-rating-kunjungan');
    if (!modal) return;
    modal.classList.remove('is-open');
    modal.style.display = 'none';
}

function confirmBatal(id, kode) {
    DENTARA.confirm(
        'Batalkan Janji Temu?', 
        `Apakah Anda yakin ingin membatalkan reservasi <strong>#${kode}</strong>? Sesuai kebijakan klinik, pembatalan tidak dapat dilakukan kurang dari 2 jam sebelum jadwal.`,
        'Ya, Batalkan Janji',
        'Kembali'
    ).then(confirmed => {
        if (confirmed) {
            document.getElementById('cancel-id-reservasi').value = id;
            document.getElementById('form-cancel').submit();
        }
    });
}

function showRescheduleModal(id, kode) {
    Swal.fire({
        title: `Reschedule Janji #${kode}`,
        html: `
            <form id="swal-reschedule-form" class="text-left" style="font-size:14px;">
                <div class="form-group mb-3">
                    <label class="form-label required">Pilih Tanggal Baru:</label>
                    <input type="date" id="swal-tanggal" class="form-control" min="<?= date('Y-m-d') ?>" required>
                </div>
                <div class="form-group mb-3">
                    <label class="form-label required">Estimasi Jam Baru:</label>
                    <select id="swal-jam" class="form-control" required>
                        <option value="09:00:00">09:00 WIB</option>
                        <option value="10:00:00">10:00 WIB</option>
                        <option value="11:00:00">11:00 WIB</option>
                        <option value="15:00:00">15:00 WIB</option>
                        <option value="16:00:00">16:00 WIB</option>
                        <option value="17:00:00">17:00 WIB</option>
                        <option value="19:00:00">19:00 WIB</option>
                    </select>
                </div>
                <div class="form-group mb-0">
                    <label class="form-label">Alasan Perubahan:</label>
                    <textarea id="swal-alasan" class="form-control" rows="2" placeholder="Contoh: Ada keperluan mendadak..."></textarea>
                </div>
            </form>
        `,
        showCancelButton: true,
        confirmButtonText: 'Ajukan Tanggal Baru',
        cancelButtonText: 'Tutup',
        preConfirm: () => {
            const tanggal = document.getElementById('swal-tanggal').value;
            const jam = document.getElementById('swal-jam').value;
            const alasan = document.getElementById('swal-alasan').value;
            if (!tanggal) {
                Swal.showValidationMessage('Harap pilih tanggal kunjungan baru.');
                return false;
            }
            return { tanggal, jam, alasan };
        }
    }).then((result) => {
        if (result.isConfirmed) {
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = '<?= base_url('pasien/janji_temu.php') ?>';

            const csrf = document.createElement('input');
            csrf.type = 'hidden';
            csrf.name = 'csrf_token';
            csrf.value = '<?= csrf_token() ?>';
            form.appendChild(csrf);

            const act = document.createElement('input');
            act.type = 'hidden';
            act.name = 'action';
            act.value = 'reschedule';
            form.appendChild(act);

            const idField = document.createElement('input');
            idField.type = 'hidden';
            idField.name = 'id_reservasi';
            idField.value = id;
            form.appendChild(idField);

            const tglField = document.createElement('input');
            tglField.type = 'hidden';
            tglField.name = 'tanggal_baru';
            tglField.value = result.value.tanggal;
            form.appendChild(tglField);

            const jamField = document.createElement('input');
            jamField.type = 'hidden';
            jamField.name = 'jam_baru';
            jamField.value = result.value.jam;
            form.appendChild(jamField);

            const alasanField = document.createElement('input');
            alasanField.type = 'hidden';
            alasanField.name = 'alasan_reschedule';
            alasanField.value = result.value.alasan;
            form.appendChild(alasanField);

            document.body.appendChild(form);
            form.submit();
        }
    });
}
</script>
<?php
}, 'janji_temu');

