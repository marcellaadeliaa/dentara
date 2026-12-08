<?php
/**
 * DENTARA - Halaman Direktori Agenda & Event Klinik (Akan Datang & Event Selesai)
 * File: event.php
 */

require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/db_connect.php';
require_once __DIR__ . '/includes/layout_public.php';

render_public_layout('Agenda & Event Klinik', function() {
    global $pdo;

    ensure_event_tables($pdo);

    $today  = date('Y-m-d');
    $filter = in_array($_GET['filter'] ?? 'semua', ['semua', 'mendatang', 'selesai'], true)
        ? ($_GET['filter'] ?? 'semua')
        : 'semua';
    $search = trim((string)($_GET['q'] ?? ''));

    $klinik = $pdo->query("SELECT * FROM pengaturan_klinik LIMIT 1")->fetch() ?: [];

    $countMendatang = (int)$pdo->query("
        SELECT COUNT(*) FROM event_klinik
        WHERE status = 'aktif' AND tanggal_event >= CURDATE()
    ")->fetchColumn();
    $countSelesai = (int)$pdo->query("
        SELECT COUNT(*) FROM event_klinik
        WHERE status = 'selesai'
    ")->fetchColumn();
    $countSemua = $countMendatang + $countSelesai;

    $searchClause = '';
    $searchParams = [];
    if ($search !== '') {
        $like = '%' . $search . '%';
        $searchClause = " AND (judul LIKE ? OR kategori LIKE ? OR deskripsi LIKE ? OR lokasi LIKE ?)";
        $searchParams = [$like, $like, $like, $like];
    }

    $upcomingList = [];
    if ($filter === 'semua' || $filter === 'mendatang') {
        $stmtUp = $pdo->prepare("
            SELECT * FROM event_klinik
            WHERE status = 'aktif' AND tanggal_event >= CURDATE() {$searchClause}
            ORDER BY tanggal_event ASC, jam_mulai ASC
        ");
        $stmtUp->execute($searchParams);
        $upcomingList = $stmtUp->fetchAll();
    }

    $pastList = [];
    if ($filter === 'semua' || $filter === 'selesai') {
        $stmtPast = $pdo->prepare("
            SELECT * FROM event_klinik
            WHERE status = 'selesai' {$searchClause}
            ORDER BY tanggal_event DESC, id_event DESC
        ");
        $stmtPast->execute($searchParams);
        $pastList = $stmtPast->fetchAll();
    }

    $shortMonths = [1=>'Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agu','Sep','Okt','Nov','Des'];
    $hasAnyResult = !empty($upcomingList) || !empty($pastList);
?>
<div class="container" style="padding-top:105px; padding-bottom:64px;">
    <div class="d-flex align-items-end justify-content-between flex-wrap gap-3 mb-5">
        <div>
            <span class="badge badge-mint mb-2"><i class="bx bxs-calendar-event"></i> AGENDA &amp; EVENT KLINIK</span>
            <h1 style="font-size:clamp(24px, 3.4vw, 34px); margin:0 0 6px;">Event &amp; Kegiatan DENTARA</h1>
            <p class="text-muted" style="margin:0; font-size:14.5px;">
                Ikuti promo spesial, edukasi kesehatan gigi keluarga, hingga arsip acara yang telah berlangsung.
            </p>
        </div>
    </div>

    <!-- Filter Tabs & Pencarian -->
    <div class="card p-3 mb-6">
        <div class="event-filter-bar" style="margin-bottom:0;">
            <div class="event-filter-tabs">
                <?php
                $tabs = [
                    'semua'     => "Semua ({$countSemua})",
                    'mendatang' => "Akan Datang ({$countMendatang})",
                    'selesai'   => "Event Selesai ({$countSelesai})",
                ];
                foreach ($tabs as $tKey => $tLabel):
                    $isActive = ($filter === $tKey);
                    $url = $tKey === 'semua'
                        ? base_url('event.php' . ($search !== '' ? '?q=' . urlencode($search) : ''))
                        : base_url('event.php?filter=' . $tKey . ($search !== '' ? '&q=' . urlencode($search) : ''));
                ?>
                    <a href="<?= $url ?>" class="btn <?= $isActive ? 'btn-primary' : 'btn-secondary' ?> btn-sm">
                        <?= e($tLabel) ?>
                    </a>
                <?php endforeach; ?>
            </div>

            <form action="<?= base_url('event.php') ?>" method="GET" class="d-flex gap-2" style="max-width:300px; width:100%;">
                <?php if ($filter !== 'semua'): ?>
                    <input type="hidden" name="filter" value="<?= e($filter) ?>">
                <?php endif; ?>
                <div class="input-icon-group flex-1">
                    <i class="bx bx-search"></i>
                    <input type="text" name="q" value="<?= e($search) ?>" class="form-control" placeholder="Cari event atau lokasi...">
                </div>
                <button type="submit" class="btn btn-primary btn-sm"><i class="bx bx-search"></i></button>
            </form>
        </div>
    </div>

    <?php if (!$hasAnyResult): ?>
        <div class="card empty-state p-6">
            <?= render_mascot('thinking', 100) ?>
            <div class="empty-state-title">Event Tidak Ditemukan</div>
            <div class="empty-state-desc">Belum ada event yang cocok dengan filter atau kata kunci pencarian Anda.</div>
            <a href="<?= base_url('event.php') ?>" class="btn btn-secondary btn-sm">Tampilkan Semua Event</a>
        </div>
    <?php else: ?>

        <?php if (!empty($upcomingList)): ?>
        <section class="mb-6">
            <div class="d-flex align-items-center justify-content-between mb-4">
                <h2 style="font-size:20px; margin:0; display:flex; align-items:center; gap:8px;">
                    <i class="bx bxs-calendar-star text-primary"></i> Akan Datang
                </h2>
                <span class="badge badge-success"><?= count($upcomingList) ?> Event Aktif</span>
            </div>

            <div class="grid grid-cols-3 gap-5">
                <?php foreach ($upcomingList as $ev):
                    $evTs        = strtotime($ev['tanggal_event']);
                    $diffDays    = (int)floor(($evTs - strtotime($today)) / 86400);
                    $evChip      = date('j', $evTs) . ' ' . ($shortMonths[(int)date('n', $evTs)] ?? date('M', $evTs));
                    $evCountdown = $diffDays === 0 ? 'Hari Ini' : ($diffDays === 1 ? 'Besok' : 'H-' . $diffDays);
                    $evWaktu     = substr((string)$ev['jam_mulai'], 0, 5)
                        . (!empty($ev['jam_selesai']) ? ' - ' . substr((string)$ev['jam_selesai'], 0, 5) : '')
                        . ' WIB';
                    $evWaHref    = get_event_whatsapp_url($ev, $klinik);
                ?>
                <article class="event-dir-card">
                    <div class="event-dir-thumb">
                        <img src="<?= e(get_event_image($ev)) ?>" alt="<?= e($ev['judul']) ?>" loading="lazy">
                        <span class="next-event-date-chip"><?= e($evChip) ?></span>
                    </div>
                    <div class="event-dir-body">
                        <div class="next-event-top">
                            <span class="next-event-cat"><?= e($ev['kategori']) ?></span>
                            <span class="next-event-cd"><?= e($evCountdown) ?></span>
                        </div>
                        <h3 class="event-dir-title"><?= e($ev['judul']) ?></h3>
                        <p class="event-dir-desc"><?= e($ev['deskripsi']) ?></p>
                        <div class="next-event-info mb-3">
                            <span><i class="bx bx-calendar"></i> <?= e(tanggal_indo($ev['tanggal_event'], true)) ?></span>
                            <span><i class="bx bx-time-five"></i> <?= e($evWaktu) ?><?= !empty($ev['kuota']) ? ' &bull; Kuota ' . (int)$ev['kuota'] : '' ?></span>
                            <span title="<?= e($ev['lokasi']) ?>"><i class="bx bx-map"></i> <?= e($ev['lokasi']) ?></span>
                        </div>
                        <div class="event-dir-foot">
                            <span class="text-muted" style="font-size:11.5px; font-weight:700;">Pendaftaran via WhatsApp</span>
                            <a href="<?= e($evWaHref) ?>" target="_blank" rel="noopener" class="btn btn-primary btn-sm next-event-cta no-spa">
                                <i class="bx bxl-whatsapp"></i> Daftar Event
                            </a>
                        </div>
                    </div>
                </article>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>

        <?php if (!empty($pastList)): ?>
        <section>
            <div class="d-flex align-items-center justify-content-between mb-4">
                <h2 style="font-size:20px; margin:0; display:flex; align-items:center; gap:8px; color:var(--text-muted);">
                    <i class="bx bx-history"></i> Event Selesai
                </h2>
                <span class="badge badge-secondary"><?= count($pastList) ?> Arsip</span>
            </div>

            <div class="grid grid-cols-3 gap-5">
                <?php foreach ($pastList as $ev):
                    $evTs   = strtotime($ev['tanggal_event']);
                    $evChip = date('j', $evTs) . ' ' . ($shortMonths[(int)date('n', $evTs)] ?? date('M', $evTs)) . ' ' . date('Y', $evTs);
                    $evWaktu = substr((string)$ev['jam_mulai'], 0, 5)
                        . (!empty($ev['jam_selesai']) ? ' - ' . substr((string)$ev['jam_selesai'], 0, 5) : '')
                        . ' WIB';
                ?>
                <article class="event-dir-card is-done">
                    <div class="event-dir-thumb">
                        <img src="<?= e(get_event_image($ev)) ?>" alt="<?= e($ev['judul']) ?>" loading="lazy">
                        <span class="next-event-date-chip"><?= e($evChip) ?></span>
                        <span class="event-dir-done-pill">Event Selesai</span>
                    </div>
                    <div class="event-dir-body">
                        <div class="next-event-top">
                            <span class="next-event-cat" style="color:var(--text-muted);"><?= e($ev['kategori']) ?></span>
                        </div>
                        <h3 class="event-dir-title"><?= e($ev['judul']) ?></h3>
                        <p class="event-dir-desc"><?= e($ev['deskripsi']) ?></p>
                        <div class="next-event-info mb-3">
                            <span><i class="bx bx-calendar"></i> <?= e(tanggal_indo($ev['tanggal_event'], true)) ?></span>
                            <span><i class="bx bx-time-five"></i> <?= e($evWaktu) ?></span>
                            <span title="<?= e($ev['lokasi']) ?>"><i class="bx bx-map"></i> <?= e($ev['lokasi']) ?></span>
                        </div>
                        <div class="event-dir-foot">
                            <span class="badge badge-secondary" style="font-size:11.5px;">
                                <i class="bx bx-check-circle"></i> Telah Berlangsung
                            </span>
                            <span class="text-muted" style="font-size:11.5px;">Arsip Kegiatan</span>
                        </div>
                    </div>
                </article>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>

    <?php endif; ?>
</div>
<?php
}, 'event');
