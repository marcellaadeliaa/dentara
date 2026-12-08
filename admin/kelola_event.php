<?php
/**
 * DENTARA - Portal Admin: Kelola Event Klinik & Blast Email / Notifikasi Pasien
 * File: admin/kelola_event.php
 */

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout_staff.php';

require_role(['admin']);
ensure_event_tables($pdo);

$preset_images = [
    ''                                           => 'Otomatis sesuai kategori / judul',
    'assets/img/artikel/artikel-anak-gigi.jpg'   => 'Edukasi Anak & Keluarga',
    'assets/img/layanan/layanan-scaling.jpg'     => 'Promo Scaling & Perawatan',
    'assets/img/layanan/layanan-ortodonti.jpg'   => 'Konsultasi Behel & Aligner',
    'assets/img/layanan/layanan-checkup.jpg'     => 'Check-up & Open House Klinik',
    'assets/img/artikel/artikel-saluran-akar.jpg'=> 'Seminar & Konsultasi Dokter',
];

// Handle POST Actions (Tambah, Edit, Hapus, Blast Email & Notifikasi Akun)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        set_flash('error', 'Token Keamanan Kadaluarsa', 'Silakan muat ulang halaman dan coba lagi.');
        header('Location: ' . base_url('admin/kelola_event.php'));
        exit;
    }

    $action   = $_POST['action'] ?? '';
    $id_event = (int)($_POST['id_event'] ?? 0);

    try {
        if ($action === 'tambah' || $action === 'edit') {
            $judul         = trim((string)($_POST['judul'] ?? ''));
            $kategori      = trim((string)($_POST['kategori'] ?? 'Edukasi & Promo')) ?: 'Edukasi & Promo';
            $deskripsi     = trim((string)($_POST['deskripsi'] ?? ''));
            $tanggal_event = trim((string)($_POST['tanggal_event'] ?? ''));
            $jam_mulai_raw = trim((string)($_POST['jam_mulai'] ?? '09:00'));
            $jam_selesai_raw = trim((string)($_POST['jam_selesai'] ?? ''));
            $lokasi        = trim((string)($_POST['lokasi'] ?? 'Klinik Gigi DENTARA')) ?: 'Klinik Gigi DENTARA';
            $kuota_raw     = (int)($_POST['kuota'] ?? 0);
            $kuota         = $kuota_raw > 0 ? $kuota_raw : null;
            $cta_label     = 'Daftar Event';
            $cta_url       = null;
            $status        = in_array($_POST['status'] ?? 'aktif', ['aktif', 'draft', 'selesai'], true) ? $_POST['status'] : 'aktif';
            $gambar_preset = trim((string)($_POST['gambar_preset'] ?? ''));

            if ($judul === '' || $tanggal_event === '' || $deskripsi === '') {
                throw new Exception('Judul event, tanggal pelaksanaan, dan deskripsi wajib diisi.');
            }
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal_event)) {
                throw new Exception('Format tanggal event tidak valid.');
            }

            $jam_mulai   = preg_match('/^\d{2}:\d{2}/', $jam_mulai_raw) ? substr($jam_mulai_raw, 0, 5) . ':00' : '09:00:00';
            $jam_selesai = ($jam_selesai_raw !== '' && preg_match('/^\d{2}:\d{2}/', $jam_selesai_raw))
                ? substr($jam_selesai_raw, 0, 5) . ':00'
                : null;

            $gambar_final = $gambar_preset !== '' ? $gambar_preset : null;
            if ($action === 'edit' && $id_event > 0) {
                $stmtOld = $pdo->prepare("SELECT gambar FROM event_klinik WHERE id_event = ?");
                $stmtOld->execute([$id_event]);
                $oldGambar = $stmtOld->fetchColumn();
                if ($gambar_final === null && !empty($oldGambar)) {
                    $gambar_final = $oldGambar;
                }
            }

            // Optional Image Upload
            if (!empty($_FILES['gambar_upload']['name']) && ($_FILES['gambar_upload']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                if ($_FILES['gambar_upload']['error'] !== UPLOAD_ERR_OK) {
                    throw new Exception('Gagal mengunggah gambar event.');
                }
                if ($_FILES['gambar_upload']['size'] > 2 * 1024 * 1024) {
                    throw new Exception('Ukuran gambar maksimal 2 MB.');
                }
                $ext = strtolower(pathinfo($_FILES['gambar_upload']['name'], PATHINFO_EXTENSION));
                if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                    throw new Exception('Format gambar harus JPG, PNG, atau WEBP.');
                }
                $uploadDir = __DIR__ . '/../assets/img/event';
                if (!is_dir($uploadDir)) {
                    mkdir($uploadDir, 0775, true);
                }
                $newName = 'event_' . time() . '_' . random_int(100, 999) . '.' . $ext;
                if (!move_uploaded_file($_FILES['gambar_upload']['tmp_name'], $uploadDir . '/' . $newName)) {
                    throw new Exception('Tidak dapat menyimpan file gambar ke server.');
                }
                $gambar_final = 'assets/img/event/' . $newName;
            }

            if ($action === 'tambah') {
                $stmt = $pdo->prepare("
                    INSERT INTO event_klinik
                        (judul, kategori, deskripsi, tanggal_event, jam_mulai, jam_selesai, lokasi, kuota, gambar, cta_label, cta_url, status, created_by)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([
                    $judul, $kategori, $deskripsi, $tanggal_event, $jam_mulai, $jam_selesai,
                    $lokasi, $kuota, $gambar_final, $cta_label, $cta_url,
                    $status, (int)$_SESSION['id_pengguna']
                ]);
                catat_log($pdo, 'Tambah Event', "Menambahkan event \"$judul\" (" . tanggal_indo($tanggal_event) . ")");
                set_flash('success', 'Event Ditambahkan', "Event \"$judul\" berhasil disimpan.");
            } else {
                if ($id_event <= 0) {
                    throw new Exception('ID event tidak valid.');
                }
                $stmt = $pdo->prepare("
                    UPDATE event_klinik
                    SET judul = ?, kategori = ?, deskripsi = ?, tanggal_event = ?, jam_mulai = ?, jam_selesai = ?,
                        lokasi = ?, kuota = ?, gambar = ?, cta_label = ?, cta_url = ?, status = ?
                    WHERE id_event = ?
                ");
                $stmt->execute([
                    $judul, $kategori, $deskripsi, $tanggal_event, $jam_mulai, $jam_selesai,
                    $lokasi, $kuota, $gambar_final, $cta_label, $cta_url,
                    $status, $id_event
                ]);
                catat_log($pdo, 'Edit Event', "Memperbarui event #$id_event ($judul)");
                set_flash('success', 'Event Diperbarui', "Perubahan pada event \"$judul\" berhasil disimpan.");
            }

        } elseif ($action === 'hapus' && $id_event > 0) {
            $pdo->prepare("DELETE FROM event_blast_log WHERE id_event = ?")->execute([$id_event]);
            $pdo->prepare("DELETE FROM event_klinik WHERE id_event = ?")->execute([$id_event]);
            catat_log($pdo, 'Hapus Event', "Menghapus event #$id_event");
            set_flash('success', 'Event Dihapus', 'Event telah dihapus dari sistem.');

        } elseif ($action === 'blast' && $id_event > 0) {
            $stmtEv = $pdo->prepare("SELECT * FROM event_klinik WHERE id_event = ? LIMIT 1");
            $stmtEv->execute([$id_event]);
            $event = $stmtEv->fetch();
            if (!$event) {
                throw new Exception('Data event tidak ditemukan.');
            }

            $sendNotif = !empty($_POST['kirim_notifikasi']);
            $sendEmail = !empty($_POST['kirim_email']);
            if (!$sendNotif && !$sendEmail) {
                throw new Exception('Pilih minimal satu kanal pengiriman (Notifikasi Akun atau Email).');
            }

            $kanal = ($sendNotif && $sendEmail) ? 'keduanya' : ($sendNotif ? 'notifikasi' : 'email');

            $waktuText = substr((string)$event['jam_mulai'], 0, 5)
                . (!empty($event['jam_selesai']) ? ' - ' . substr((string)$event['jam_selesai'], 0, 5) : '')
                . ' WIB';
            $defaultSubjek = '[Event DENTARA] ' . $event['judul'];
            $defaultPesan  = "Halo Sobat Senyum DENTARA! Jangan lewatkan event spesial \"" . $event['judul'] . "\" pada "
                . tanggal_indo($event['tanggal_event'], true) . " pukul " . $waktuText
                . " di " . $event['lokasi'] . ". " . $event['deskripsi']
                . " Klik tombol Daftar Event di email atau balas via WhatsApp resmi DENTARA untuk pendaftaran.";

            $subjek    = trim((string)($_POST['blast_subjek'] ?? '')) ?: $defaultSubjek;
            $pesanBody = trim((string)($_POST['blast_pesan'] ?? '')) ?: $defaultPesan;

            $notifCount = 0;
            if ($sendNotif) {
                $pasienIds = $pdo->query("SELECT id_pasien FROM pasien ORDER BY id_pasien ASC")->fetchAll(PDO::FETCH_COLUMN);
                if (!empty($pasienIds)) {
                    $pdo->beginTransaction();
                    $stmtNotif = $pdo->prepare("
                        INSERT INTO pesan_notifikasi (id_pasien, judul, isi, status, tanggal_kirim)
                        VALUES (?, ?, ?, 'belum_dibaca', CURRENT_TIMESTAMP)
                    ");
                    foreach ($pasienIds as $pid) {
                        $stmtNotif->execute([(int)$pid, $subjek, $pesanBody]);
                        $notifCount++;
                    }
                    $pdo->commit();
                }
            }

            $emailRes = ['target' => 0, 'sent' => 0, 'fallback_logged' => 0, 'emails' => []];
            if ($sendEmail) {
                $emailList = $pdo->query("
                    SELECT DISTINCT TRIM(email) AS email
                    FROM akun_pasien
                    WHERE email IS NOT NULL AND TRIM(email) <> ''
                    ORDER BY email ASC
                ")->fetchAll(PDO::FETCH_COLUMN);
                $klinikInfo = $pdo->query("SELECT * FROM pengaturan_klinik LIMIT 1")->fetch() ?: [];
                $emailRes = kirim_email_blast_event($event, $klinikInfo, $emailList, $subjek, $pesanBody);
            }

            $stmtLog = $pdo->prepare("
                INSERT INTO event_blast_log
                    (id_event, dikirim_oleh, kanal, jumlah_notifikasi, jumlah_email_target, jumlah_email_terkirim, daftar_email, subjek, ringkasan_pesan)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmtLog->execute([
                $id_event,
                (int)$_SESSION['id_pengguna'],
                $kanal,
                $notifCount,
                $emailRes['target'],
                $emailRes['sent'],
                json_encode($emailRes['emails'], JSON_UNESCAPED_UNICODE),
                $subjek,
                $pesanBody,
            ]);

            $pdo->prepare("
                UPDATE event_klinik
                SET last_blast_at = NOW(), last_blast_notif = ?, last_blast_email = ?
                WHERE id_event = ?
            ")->execute([$notifCount, $emailRes['target'], $id_event]);

            catat_log(
                $pdo,
                'Blast Event',
                "Blast event #{$id_event} ({$event['judul']}): {$notifCount} notif akun, {$emailRes['target']} target email ({$emailRes['sent']} terkirim SMTP)"
            );

            $ringkasan = [];
            if ($sendNotif) {
                $ringkasan[] = "Notifikasi akun terkirim ke {$notifCount} profil pasien";
            }
            if ($sendEmail) {
                if ($emailRes['target'] === 0) {
                    $ringkasan[] = 'belum ada email pelanggan terdaftar';
                } elseif ($emailRes['sent'] > 0) {
                    $ringkasan[] = "Email terkirim ke {$emailRes['sent']}/{$emailRes['target']} alamat pelanggan";
                } else {
                    $ringkasan[] = "Email diproses & dicatat untuk {$emailRes['target']} alamat pelanggan (Mailpit/SMTP lokal belum aktif)";
                }
            }
            set_flash('success', 'Blast Event Selesai', implode(' • ', $ringkasan) . '.');
        }
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        set_flash('error', 'Gagal Memproses Event', $e->getMessage());
    }

    header('Location: ' . base_url('admin/kelola_event.php'));
    exit;
}

render_staff_layout('Kelola Event Klinik', function() use ($preset_images) {
    global $pdo;

    $today = date('Y-m-d');
    $filterStatus = $_GET['status'] ?? 'semua';

    $whereSql = '';
    if ($filterStatus === 'mendatang') {
        $whereSql = "WHERE e.status = 'aktif' AND e.tanggal_event >= CURDATE()";
    } elseif (in_array($filterStatus, ['aktif', 'draft', 'selesai'], true)) {
        $whereSql = "WHERE e.status = " . $pdo->quote($filterStatus);
    }

    $events = $pdo->query("
        SELECT e.*,
               (SELECT COUNT(*) FROM event_blast_log b WHERE b.id_event = e.id_event) AS total_blast
        FROM event_klinik e
        {$whereSql}
        ORDER BY (e.status = 'aktif' AND e.tanggal_event >= CURDATE()) DESC, e.tanggal_event ASC, e.id_event DESC
    ")->fetchAll();

    $nextEvent = $pdo->query("
        SELECT * FROM event_klinik
        WHERE status = 'aktif' AND tanggal_event >= CURDATE()
        ORDER BY tanggal_event ASC, jam_mulai ASC
        LIMIT 1
    ")->fetch();

    $countMendatang = (int)$pdo->query("SELECT COUNT(*) FROM event_klinik WHERE status = 'aktif' AND tanggal_event >= CURDATE()")->fetchColumn();
    $countPasien    = (int)$pdo->query("SELECT COUNT(*) FROM pasien")->fetchColumn();
    $countEmail     = (int)$pdo->query("SELECT COUNT(DISTINCT LOWER(TRIM(email))) FROM akun_pasien WHERE email IS NOT NULL AND TRIM(email) <> ''")->fetchColumn();

    $blastLogs = $pdo->query("
        SELECT b.*, e.judul AS nama_event, u.nama_lengkap AS pengirim
        FROM event_blast_log b
        JOIN event_klinik e ON b.id_event = e.id_event
        LEFT JOIN pengguna u ON b.dikirim_oleh = u.id_pengguna
        ORDER BY b.id_blast DESC
        LIMIT 10
    ")->fetchAll();
    ?>

    <style>
        .ev-kpi-strip {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 10px;
            margin-bottom: 16px;
        }
        .ev-kpi-item {
            background: var(--surface);
            border: 1px solid var(--border-color);
            border-radius: 12px;
            padding: 10px 14px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
        }
        .ev-kpi-label {
            font-size: 11.5px;
            font-weight: 700;
            color: var(--text-muted);
        }
        .ev-kpi-val {
            font-size: 16px;
            font-weight: 800;
            color: var(--text-main);
            white-space: nowrap;
        }
        .event-thumb-mini {
            width: 56px;
            height: 38px;
            border-radius: 8px;
            overflow: hidden;
            flex-shrink: 0;
            background: var(--surface-subtle);
            border: 1px solid var(--border-color);
        }
        .event-thumb-mini img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            display: block;
        }
        .event-tab-pill {
            padding: 6px 12px;
            border-radius: 999px;
            font-size: 12.5px;
            font-weight: 700;
            text-decoration: none;
            color: var(--text-muted);
            background: var(--surface);
            border: 1px solid var(--border-color);
            transition: all 0.2s ease;
        }
        .event-tab-pill:hover {
            border-color: var(--primary);
            color: var(--primary);
        }
        .event-tab-pill.active {
            background: var(--primary);
            color: #fff;
            border-color: var(--primary);
        }
        @media (max-width: 900px) {
            .ev-kpi-strip { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
    </style>

    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <div>
            <h1 style="font-family:var(--font-heading); font-size:22px; margin:0;">Kelola Event Klinik</h1>
            <p class="text-muted" style="font-size:13px; margin:2px 0 0;">Atur agenda Next Event beranda &amp; kirim blast email / notifikasi akun pasien.</p>
        </div>
        <button type="button" class="btn btn-primary btn-sm" onclick="bukaModalTambahEvent()">
            <i class="bx bx-plus-circle"></i> Tambah Event
        </button>
    </div>

    <!-- KPI Strip Ringkas -->
    <div class="ev-kpi-strip">
        <div class="ev-kpi-item" style="border-left:3px solid var(--primary);">
            <span class="ev-kpi-label">Event Aktif</span>
            <span class="ev-kpi-val"><?= $countMendatang ?></span>
        </div>
        <div class="ev-kpi-item" style="border-left:3px solid #3B82F6;">
            <span class="ev-kpi-label">Event Terdekat</span>
            <span class="ev-kpi-val" style="font-size:13.5px;"><?= $nextEvent ? e(tanggal_indo($nextEvent['tanggal_event'])) : '-' ?></span>
        </div>
        <div class="ev-kpi-item" style="border-left:3px solid #10B981;">
            <span class="ev-kpi-label">Notifikasi Akun</span>
            <span class="ev-kpi-val"><?= $countPasien ?> Pasien</span>
        </div>
        <div class="ev-kpi-item" style="border-left:3px solid #F59E0B;">
            <span class="ev-kpi-label">Email Pelanggan</span>
            <span class="ev-kpi-val"><?= $countEmail ?> Email</span>
        </div>
    </div>

    <!-- Filter Tabs -->
    <div class="d-flex flex-wrap gap-2 mb-3">
        <?php
        $tabs = [
            'semua'     => 'Semua Event',
            'mendatang' => 'Akan Datang',
            'aktif'     => 'Aktif',
            'draft'     => 'Draft',
            'selesai'   => 'Selesai',
        ];
        foreach ($tabs as $tKey => $tLabel):
            $isActive = ($filterStatus === $tKey);
            $tabUrl = $tKey === 'semua' ? base_url('admin/kelola_event.php') : base_url('admin/kelola_event.php?status=' . $tKey);
        ?>
            <a href="<?= $tabUrl ?>" class="event-tab-pill <?= $isActive ? 'active' : '' ?>"><?= $tLabel ?></a>
        <?php endforeach; ?>
    </div>

    <!-- Tabel Daftar Event -->
    <div class="card p-0 mb-4" style="overflow:hidden;">
        <div class="table-responsive">
            <table class="table mb-0 align-middle">
                <thead>
                    <tr>
                        <th style="min-width:290px;">Event &amp; Jadwal</th>
                        <th style="width:140px;" class="text-center">Status</th>
                        <th style="width:200px;">Riwayat Blast</th>
                        <th style="width:220px;" class="text-end">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($events)): ?>
                        <tr>
                            <td colspan="4" class="text-center py-5 text-muted">
                                Belum ada event pada filter ini. Klik <strong>Tambah Event Baru</strong> untuk membuat agenda klinik.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($events as $ev):
                            $evDate = $ev['tanggal_event'];
                            $diffDays = (int)floor((strtotime($evDate) - strtotime($today)) / 86400);
                            $isUpcoming = ($ev['status'] === 'aktif' && $diffDays >= 0);
                            $waktu = substr((string)$ev['jam_mulai'], 0, 5)
                                . (!empty($ev['jam_selesai']) ? ' - ' . substr((string)$ev['jam_selesai'], 0, 5) : '')
                                . ' WIB';
                            $evImg = get_event_image($ev);
                        ?>
                        <tr>
                            <td>
                                <div class="d-flex align-items-center gap-3">
                                    <div class="event-thumb-mini">
                                        <img src="<?= e($evImg) ?>" alt="<?= e($ev['judul']) ?>">
                                    </div>
                                    <div style="min-width:0;">
                                        <div class="d-flex align-items-center gap-2 flex-wrap mb-1">
                                            <span class="badge badge-mint" style="font-size:10.5px;"><?= e($ev['kategori']) ?></span>
                                            <strong style="font-size:14.5px; color:var(--text-main);"><?= e($ev['judul']) ?></strong>
                                        </div>
                                        <div class="text-muted" style="font-size:12px;">
                                            <i class="bx bx-calendar"></i> <?= tanggal_indo($evDate, true) ?> &bull;
                                            <i class="bx bx-time-five"></i> <?= e($waktu) ?>
                                        </div>
                                        <div class="text-muted" style="font-size:12px;">
                                            <i class="bx bx-map"></i> <?= e($ev['lokasi']) ?>
                                            <?php if (!empty($ev['kuota'])): ?>
                                                &bull; Kuota <?= (int)$ev['kuota'] ?> org
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            </td>
                            <td class="text-center">
                                <?php if ($isUpcoming): ?>
                                    <span class="badge badge-success" style="font-size:11px;">
                                        <?= $diffDays === 0 ? 'Hari Ini' : ($diffDays === 1 ? 'Besok' : 'H-' . $diffDays) ?>
                                    </span>
                                    <div class="text-muted mt-1" style="font-size:11px;">Tampil di Beranda</div>
                                <?php elseif ($ev['status'] === 'draft'): ?>
                                    <span class="badge badge-warning" style="font-size:11px;">Draft</span>
                                <?php else: ?>
                                    <span class="badge badge-secondary" style="font-size:11px;">Selesai / Lewat</span>
                                <?php endif; ?>
                            </td>
                            <td style="font-size:12px;">
                                <?php if (!empty($ev['last_blast_at'])): ?>
                                    <div style="font-weight:700; color:var(--text-main);">
                                        <i class="bx bx-check-circle text-success"></i> <?= (int)$ev['total_blast'] ?>x Blast
                                    </div>
                                    <div class="text-muted">
                                        Terakhir: <?= tanggal_indo(date('Y-m-d', strtotime($ev['last_blast_at']))) ?> <?= date('H:i', strtotime($ev['last_blast_at'])) ?>
                                    </div>
                                    <div class="text-muted">
                                        <?= (int)$ev['last_blast_notif'] ?> notif &bull; <?= (int)$ev['last_blast_email'] ?> email
                                    </div>
                                <?php else: ?>
                                    <span class="text-muted">Belum pernah di-blast</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-end" style="white-space:nowrap;">
                                <button type="button" class="btn btn-primary btn-sm"
                                        onclick='bukaModalBlastEvent(<?= json_encode($ev, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>)'
                                        title="Blast Email & Notifikasi Akun Pasien">
                                    <i class="bx bx-paper-plane"></i> Blast
                                </button>
                                <button type="button" class="btn btn-secondary btn-sm"
                                        onclick='bukaModalEditEvent(<?= json_encode($ev, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>)'
                                        title="Edit Event">
                                    <i class="bx bx-edit"></i>
                                </button>
                                <form method="POST" class="d-inline" onsubmit="return confirm('Hapus event ini beserta log blast-nya?')">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="hapus">
                                    <input type="hidden" name="id_event" value="<?= (int)$ev['id_event'] ?>">
                                    <button type="submit" class="btn btn-ghost btn-sm text-danger" title="Hapus Event">
                                        <i class="bx bx-trash"></i>
                                    </button>
                                </form>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Riwayat Blast Email & Notifikasi -->
    <div class="card p-0" style="overflow:hidden;">
        <div class="p-3 border-bottom d-flex justify-content-between align-items-center">
            <h3 style="font-family:var(--font-heading); font-size:var(--text-lg); margin:0;">
                <i class="bx bx-mail-send text-primary"></i> Riwayat Blast Email &amp; Notifikasi Terbaru
            </h3>
            <span class="badge badge-mint"><?= count($blastLogs) ?> Log</span>
        </div>
        <div class="table-responsive">
            <table class="table mb-0 align-middle">
                <thead>
                    <tr>
                        <th>Event</th>
                        <th>Kanal</th>
                        <th class="text-center">Notif Akun</th>
                        <th class="text-center">Email</th>
                        <th>Waktu</th>
                        <th class="text-end">Detail</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($blastLogs)): ?>
                        <tr>
                            <td colspan="6" class="text-center py-4 text-muted">Belum ada riwayat blast event. Klik tombol <strong>Blast</strong> pada event di atas untuk mengirim pengumuman ke pasien.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($blastLogs as $log):
                            $emailItems = json_decode((string)$log['daftar_email'], true) ?: [];
                        ?>
                        <tr>
                            <td>
                                <strong style="font-size:13.5px;"><?= e($log['nama_event']) ?></strong>
                                <div class="text-muted" style="font-size:11.5px;"><?= e($log['subjek']) ?></div>
                            </td>
                            <td>
                                <span class="badge badge-purple" style="font-size:11px;">
                                    <?= $log['kanal'] === 'keduanya' ? 'Notifikasi + Email' : ucfirst($log['kanal']) ?>
                                </span>
                            </td>
                            <td class="text-center"><strong><?= (int)$log['jumlah_notifikasi'] ?></strong> pasien</td>
                            <td class="text-center">
                                <strong><?= (int)$log['jumlah_email_target'] ?></strong> target
                                <div class="text-muted" style="font-size:11px;"><?= (int)$log['jumlah_email_terkirim'] ?> terkirim SMTP</div>
                            </td>
                            <td style="font-size:12px; white-space:nowrap;">
                                <?= tanggal_indo(date('Y-m-d', strtotime($log['created_at']))) ?> <?= date('H:i', strtotime($log['created_at'])) ?>
                            </td>
                            <td class="text-end">
                                <button type="button" class="btn btn-secondary btn-sm"
                                        onclick='bukaModalDetailBlast(<?= json_encode([
                                            "subjek" => $log["subjek"],
                                            "pesan"  => $log["ringkasan_pesan"],
                                            "emails" => $emailItems,
                                            "notif"  => (int)$log["jumlah_notifikasi"],
                                            "waktu"  => tanggal_indo(date("Y-m-d", strtotime($log["created_at"]))) . " " . date("H:i", strtotime($log["created_at"])),
                                        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>)'>
                                    <i class="bx bx-list-ul"></i> Log
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- MODAL TAMBAH / EDIT EVENT -->
    <div id="modal-event" class="modal-backdrop" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.55); z-index:9999; align-items:center; justify-content:center; padding:16px;">
        <div class="card p-4" style="max-width:660px; width:100%; max-height:92vh; overflow-y:auto; background:var(--surface);">
            <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom">
                <h4 style="margin:0; font-family:var(--font-heading);" id="modal-event-title">Tambah Event Baru</h4>
                <button type="button" class="btn btn-ghost btn-sm" onclick="tutupModalEvent()" style="font-size:20px;">&times;</button>
            </div>

            <form method="POST" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <input type="hidden" name="action" id="ev-action" value="tambah">
                <input type="hidden" name="id_event" id="ev-id" value="">

                <div class="row g-3 mb-3">
                    <div class="col-12 col-md-8">
                        <label class="form-label font-bold">Judul Event <span class="text-danger">*</span></label>
                        <input type="text" name="judul" id="ev-judul" class="form-control" required placeholder="Contoh: Kids Dental Fun Day">
                    </div>
                    <div class="col-12 col-md-4">
                        <label class="form-label font-bold">Kategori</label>
                        <input type="text" name="kategori" id="ev-kategori" class="form-control" value="Edukasi & Promo" placeholder="Promo Spesial / Seminar">
                    </div>
                </div>

                <div class="row g-3 mb-3">
                    <div class="col-12 col-md-4">
                        <label class="form-label font-bold">Tanggal Event <span class="text-danger">*</span></label>
                        <input type="date" name="tanggal_event" id="ev-tanggal" class="form-control" required>
                    </div>
                    <div class="col-6 col-md-4">
                        <label class="form-label font-bold">Jam Mulai</label>
                        <input type="time" name="jam_mulai" id="ev-jam-mulai" class="form-control" value="09:00">
                    </div>
                    <div class="col-6 col-md-4">
                        <label class="form-label font-bold">Jam Selesai</label>
                        <input type="time" name="jam_selesai" id="ev-jam-selesai" class="form-control" value="13:00">
                    </div>
                </div>

                <div class="row g-3 mb-3">
                    <div class="col-12 col-md-6">
                        <label class="form-label font-bold">Lokasi Acara</label>
                        <input type="text" name="lokasi" id="ev-lokasi" class="form-control" value="Klinik Gigi DENTARA">
                    </div>
                    <div class="col-6 col-md-3">
                        <label class="form-label font-bold">Kuota Peserta</label>
                        <input type="number" name="kuota" id="ev-kuota" class="form-control" min="0" placeholder="Opsional">
                    </div>
                    <div class="col-6 col-md-3">
                        <label class="form-label font-bold">Status</label>
                        <select name="status" id="ev-status" class="form-select">
                            <option value="aktif">Aktif</option>
                            <option value="draft">Draft</option>
                            <option value="selesai">Selesai</option>
                        </select>
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label font-bold">Deskripsi Event <span class="text-danger">*</span></label>
                    <textarea name="deskripsi" id="ev-deskripsi" class="form-control" rows="3" required placeholder="Jelaskan kegiatan, manfaat, dan penawaran selama event..."></textarea>
                </div>

                <div class="row g-3 mb-4">
                    <div class="col-12 col-md-6">
                        <label class="form-label font-bold">Pilih Gambar Banner</label>
                        <select name="gambar_preset" id="ev-gambar-preset" class="form-select">
                            <?php foreach ($preset_images as $pPath => $pLabel): ?>
                                <option value="<?= e($pPath) ?>"><?= e($pLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12 col-md-6">
                        <label class="form-label font-bold">Atau Upload Gambar Sendiri (Max 2MB)</label>
                        <input type="file" name="gambar_upload" id="ev-gambar-upload" class="form-control" accept=".jpg,.jpeg,.png,.webp">
                    </div>
                </div>

                <div class="d-flex justify-content-end gap-2">
                    <button type="button" class="btn btn-secondary" onclick="tutupModalEvent()">Batal</button>
                    <button type="submit" class="btn btn-primary" id="btn-submit-event">Simpan Event</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL BLAST EMAIL & NOTIFIKASI PASIEN -->
    <div id="modal-blast-event" class="modal-backdrop" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.55); z-index:9999; align-items:center; justify-content:center; padding:16px;">
        <div class="card p-4" style="max-width:600px; width:100%; max-height:92vh; overflow-y:auto; background:var(--surface);">
            <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom">
                <h4 style="margin:0; font-family:var(--font-heading);">
                    <i class="bx bx-paper-plane text-primary"></i> Blast Event ke Pelanggan
                </h4>
                <button type="button" class="btn btn-ghost btn-sm" onclick="tutupModalBlastEvent()" style="font-size:20px;">&times;</button>
            </div>

            <form method="POST" onsubmit="return disableBlastSubmit()">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="blast">
                <input type="hidden" name="id_event" id="blast-id-event" value="">

                <div class="p-3 mb-3" style="background:var(--surface-subtle); border-radius:12px; border:1px solid var(--border-color);">
                    <div style="font-size:12px; color:var(--text-muted); font-weight:700;">Event yang akan diumumkan:</div>
                    <div id="blast-event-preview" style="font-weight:800; font-size:15px; color:var(--text-main); margin-top:2px;">-</div>
                </div>

                <div class="mb-3">
                    <label class="form-label font-bold">Kanal Pengiriman</label>
                    <div class="d-flex flex-column gap-2">
                        <label class="d-flex align-items-center gap-2" style="cursor:pointer;">
                            <input type="checkbox" name="kirim_notifikasi" value="1" checked>
                            <span><strong>Notifikasi Akun Portal Pasien</strong> (<?= $countPasien ?> profil pasien)</span>
                        </label>
                        <label class="d-flex align-items-center gap-2" style="cursor:pointer;">
                            <input type="checkbox" name="kirim_email" value="1" checked>
                            <span><strong>Email Blast Pelanggan</strong> (<?= $countEmail ?> alamat email terdaftar)</span>
                        </label>
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label font-bold">Subjek Email / Judul Notifikasi <span class="text-danger">*</span></label>
                    <input type="text" name="blast_subjek" id="blast-subjek" class="form-control" required>
                </div>

                <div class="mb-4">
                    <label class="form-label font-bold">Isi Pesan Pengumuman <span class="text-danger">*</span></label>
                    <textarea name="blast_pesan" id="blast-pesan" class="form-control" rows="5" required></textarea>
                </div>

                <div class="d-flex justify-content-end gap-2">
                    <button type="button" class="btn btn-secondary" onclick="tutupModalBlastEvent()">Batal</button>
                    <button type="submit" class="btn btn-primary" id="btn-submit-blast">
                        <i class="bx bx-send"></i> Kirim Blast Sekarang
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL DETAIL LOG BLAST -->
    <div id="modal-blast-detail" class="modal-backdrop" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.55); z-index:9999; align-items:center; justify-content:center; padding:16px;">
        <div class="card p-4" style="max-width:560px; width:100%; max-height:88vh; overflow-y:auto; background:var(--surface);">
            <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom">
                <h4 style="margin:0; font-family:var(--font-heading);">Detail Log Pengiriman</h4>
                <button type="button" class="btn btn-ghost btn-sm" onclick="tutupModalDetailBlast()" style="font-size:20px;">&times;</button>
            </div>
            <div class="mb-2"><strong id="detail-blast-subjek"></strong></div>
            <div class="text-muted mb-3" style="font-size:12px;" id="detail-blast-waktu"></div>
            <div class="p-3 mb-3" style="background:var(--surface-subtle); border-radius:10px; font-size:13px;" id="detail-blast-pesan"></div>
            <div style="font-weight:700; font-size:13px; margin-bottom:8px;">Daftar Email Penerima:</div>
            <div id="detail-blast-emails" style="display:flex; flex-direction:column; gap:6px; font-size:12.5px;"></div>
            <div class="d-flex justify-content-end mt-4">
                <button type="button" class="btn btn-secondary" onclick="tutupModalDetailBlast()">Tutup</button>
            </div>
        </div>
    </div>

    <script>
    function openModalEl(id) {
        const el = document.getElementById(id);
        if (!el) return;
        el.style.display = 'flex';
        el.classList.add('is-open');
    }
    function closeModalEl(id) {
        const el = document.getElementById(id);
        if (!el) return;
        el.classList.remove('is-open');
        el.style.display = 'none';
    }

    function bukaModalTambahEvent() {
        document.getElementById('modal-event-title').innerText = 'Tambah Event Klinik Baru';
        document.getElementById('ev-action').value = 'tambah';
        document.getElementById('ev-id').value = '';
        document.getElementById('ev-judul').value = '';
        document.getElementById('ev-kategori').value = 'Edukasi & Promo';
        document.getElementById('ev-tanggal').value = '<?= date('Y-m-d', strtotime('+7 days')) ?>';
        document.getElementById('ev-jam-mulai').value = '09:00';
        document.getElementById('ev-jam-selesai').value = '13:00';
        document.getElementById('ev-lokasi').value = 'Klinik Gigi DENTARA';
        document.getElementById('ev-kuota').value = '40';
        document.getElementById('ev-status').value = 'aktif';
        document.getElementById('ev-deskripsi').value = '';
        document.getElementById('ev-gambar-preset').value = '';
        document.getElementById('ev-gambar-upload').value = '';
        document.getElementById('btn-submit-event').innerText = 'Simpan Event';
        openModalEl('modal-event');
    }

    function bukaModalEditEvent(ev) {
        document.getElementById('modal-event-title').innerText = 'Edit Event: ' + (ev.judul || '');
        document.getElementById('ev-action').value = 'edit';
        document.getElementById('ev-id').value = ev.id_event || '';
        document.getElementById('ev-judul').value = ev.judul || '';
        document.getElementById('ev-kategori').value = ev.kategori || 'Edukasi & Promo';
        document.getElementById('ev-tanggal').value = ev.tanggal_event || '';
        document.getElementById('ev-jam-mulai').value = (ev.jam_mulai || '09:00').slice(0, 5);
        document.getElementById('ev-jam-selesai').value = ev.jam_selesai ? ev.jam_selesai.slice(0, 5) : '';
        document.getElementById('ev-lokasi').value = ev.lokasi || 'Klinik Gigi DENTARA';
        document.getElementById('ev-kuota').value = ev.kuota || '';
        document.getElementById('ev-status').value = ev.status || 'aktif';
        document.getElementById('ev-deskripsi').value = ev.deskripsi || '';
        const presetSel = document.getElementById('ev-gambar-preset');
        const hasPreset = Array.from(presetSel.options).some(o => o.value === (ev.gambar || ''));
        presetSel.value = hasPreset ? (ev.gambar || '') : '';
        document.getElementById('ev-gambar-upload').value = '';
        document.getElementById('btn-submit-event').innerText = 'Simpan Perubahan';
        openModalEl('modal-event');
    }

    function tutupModalEvent() {
        closeModalEl('modal-event');
    }

    function formatTanggalIdSimple(isoDate) {
        if (!isoDate) return '-';
        const bulan = ['Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
        const p = isoDate.split('-');
        if (p.length !== 3) return isoDate;
        return parseInt(p[2], 10) + ' ' + (bulan[parseInt(p[1], 10) - 1] || p[1]) + ' ' + p[0];
    }

    function bukaModalBlastEvent(ev) {
        document.getElementById('blast-id-event').value = ev.id_event;
        const jam = (ev.jam_mulai || '09:00').slice(0, 5) + (ev.jam_selesai ? ' - ' + ev.jam_selesai.slice(0, 5) : '') + ' WIB';
        const tgl = formatTanggalIdSimple(ev.tanggal_event);
        document.getElementById('blast-event-preview').innerText = ev.judul + ' (' + tgl + ', ' + jam + ')';
        document.getElementById('blast-subjek').value = '[Event DENTARA] ' + ev.judul;
        document.getElementById('blast-pesan').value =
            'Halo Sobat Senyum DENTARA!\n\nKami mengundang Anda mengikuti "' + ev.judul + '" pada ' + tgl + ' pukul ' + jam + ' bertempat di ' + (ev.lokasi || 'Klinik Gigi DENTARA') + '.\n\n' + (ev.deskripsi || '') + '\n\nUntuk pendaftaran, silakan klik Daftar Event atau hubungi WhatsApp resmi DENTARA!';
        const btn = document.getElementById('btn-submit-blast');
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = '<i class="bx bx-send"></i> Kirim Blast Sekarang';
        }
        openModalEl('modal-blast-event');
    }

    function tutupModalBlastEvent() {
        closeModalEl('modal-blast-event');
    }

    function disableBlastSubmit() {
        const btn = document.getElementById('btn-submit-blast');
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<i class="bx bx-loader-alt bx-spin"></i> Mengirim...';
        }
        return true;
    }

    function bukaModalDetailBlast(data) {
        document.getElementById('detail-blast-subjek').innerText = data.subjek || '-';
        document.getElementById('detail-blast-waktu').innerText = 'Dikirim pada ' + (data.waktu || '-') + ' • Notif akun: ' + (data.notif || 0) + ' pasien';
        document.getElementById('detail-blast-pesan').innerText = data.pesan || '-';
        const wrap = document.getElementById('detail-blast-emails');
        wrap.innerHTML = '';
        const list = Array.isArray(data.emails) ? data.emails : [];
        if (list.length === 0) {
            wrap.innerHTML = '<span class="text-muted">Tidak ada email pada pengiriman ini.</span>';
        } else {
            list.forEach(item => {
                const row = document.createElement('div');
                row.className = 'd-flex justify-content-between align-items-center p-2';
                row.style.background = 'var(--surface-subtle)';
                row.style.borderRadius = '8px';
                const left = document.createElement('span');
                left.textContent = item.email || '-';
                const right = document.createElement('span');
                right.className = item.status === 'terkirim' ? 'badge badge-success' : 'badge badge-secondary';
                right.textContent = item.status === 'terkirim' ? 'Terkirim SMTP' : 'Tercatat Lokal';
                row.appendChild(left);
                row.appendChild(right);
                wrap.appendChild(row);
            });
        }
        openModalEl('modal-blast-detail');
    }

    function tutupModalDetailBlast() {
        closeModalEl('modal-blast-detail');
    }
    </script>
    <?php
}, 'event');
