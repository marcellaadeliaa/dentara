<?php
/**
 * DENTARA - Portal Admin: Rating Kunjungan & Keluhan Privat Pasien (Khusus Admin)
 * File: admin/kelola_rating_keluhan.php
 */

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout_staff.php';

// Ketat: Hanya Admin yang dapat mengakses keluhan pasien terhadap dokter
require_role(['admin']);
ensure_rating_keluhan_tables($pdo);

// Handle POST: Tanggapi Keluhan Privat Pasien
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        set_flash('error', 'Token Keamanan Kadaluarsa', 'Silakan muat ulang halaman dan coba lagi.');
        header('Location: ' . base_url('admin/kelola_rating_keluhan.php'));
        exit;
    }

    $action = $_POST['action'] ?? '';
    if ($action === 'tanggapi_keluhan') {
        $id_keluhan      = (int)($_POST['id_keluhan'] ?? 0);
        $status          = in_array($_POST['status'] ?? 'diproses', ['baru', 'diproses', 'selesai'], true) ? $_POST['status'] : 'diproses';
        $tanggapan_admin = trim((string)($_POST['tanggapan_admin'] ?? ''));
        $kirim_notif     = !empty($_POST['kirim_notif_pasien']);

        try {
            if ($id_keluhan <= 0) {
                throw new Exception('ID keluhan tidak valid.');
            }
            $stmtChk = $pdo->prepare("
                SELECT k.*, res.kode_booking
                FROM keluhan_dokter k
                LEFT JOIN reservasi res ON k.id_reservasi = res.id_reservasi
                WHERE k.id_keluhan = ?
                LIMIT 1
            ");
            $stmtChk->execute([$id_keluhan]);
            $kel = $stmtChk->fetch();
            if (!$kel) {
                throw new Exception('Data keluhan tidak ditemukan.');
            }

            $pdo->prepare("
                UPDATE keluhan_dokter
                SET status = ?, tanggapan_admin = ?, ditanggapi_oleh = ?, ditanggapi_at = NOW()
                WHERE id_keluhan = ?
            ")->execute([
                $status,
                $tanggapan_admin !== '' ? $tanggapan_admin : null,
                (int)$_SESSION['id_pengguna'],
                $id_keluhan,
            ]);

            if ($kirim_notif && $tanggapan_admin !== '' && !empty($kel['id_pasien'])) {
                $kodeB = $kel['kode_booking'] ?: ('#' . $kel['id_reservasi']);
                kirim_notifikasi_pasien(
                    $pdo,
                    (int)$kel['id_pasien'],
                    "Tanggapan Admin untuk Keluhan Kunjungan #{$kodeB}",
                    $tanggapan_admin
                );
            }

            catat_log($pdo, 'TANGGAPI_KELUHAN', "Admin memperbarui keluhan #{$id_keluhan} -> status: {$status}");
            set_flash('success', 'Keluhan Diperbarui', 'Status dan tanggapan Admin berhasil disimpan.');
        } catch (Exception $e) {
            set_flash('error', 'Gagal Memproses', $e->getMessage());
        }
    }

    header('Location: ' . base_url('admin/kelola_rating_keluhan.php'));
    exit;
}

render_staff_layout('Rating & Keluhan Pasien', function() {
    global $pdo;

    $tab = ($_GET['tab'] ?? 'keluhan') === 'rating' ? 'rating' : 'keluhan';
    $statusFilter = in_array($_GET['status'] ?? 'semua', ['semua', 'baru', 'diproses', 'selesai'], true)
        ? ($_GET['status'] ?? 'semua')
        : 'semua';

    $countKelBaru   = (int)$pdo->query("SELECT COUNT(*) FROM keluhan_dokter WHERE status = 'baru'")->fetchColumn();
    $countKelTotal  = (int)$pdo->query("SELECT COUNT(*) FROM keluhan_dokter")->fetchColumn();
    $statsRating    = $pdo->query("SELECT COALESCE(ROUND(AVG(rating), 1), 0) AS avg_r, COUNT(*) AS cnt_r FROM rating_kunjungan")->fetch();
    $avgRating      = (float)($statsRating['avg_r'] ?? 0);
    $totalRating    = (int)($statsRating['cnt_r'] ?? 0);

    $kelWhere = $statusFilter !== 'semua' ? "WHERE k.status = " . $pdo->quote($statusFilter) : '';
    $keluhanList = $pdo->query("
        SELECT k.*,
               p.nama_pasien, p.no_rm, p.no_hp,
               res.kode_booking, res.tanggal AS tanggal_kunjungan,
               ud.nama_lengkap AS nama_dokter, d.spesialisasi,
               rk.rating AS nilai_rating
        FROM keluhan_dokter k
        JOIN pasien p ON k.id_pasien = p.id_pasien
        JOIN dokter d ON k.id_dokter = d.id_dokter
        JOIN pengguna ud ON d.id_pengguna = ud.id_pengguna
        LEFT JOIN reservasi res ON k.id_reservasi = res.id_reservasi
        LEFT JOIN rating_kunjungan rk ON rk.id_reservasi = k.id_reservasi
        {$kelWhere}
        ORDER BY FIELD(k.status, 'baru', 'diproses', 'selesai'), k.id_keluhan DESC
    ")->fetchAll();

    $ratingRekapDokter = $pdo->query("
        SELECT d.id_dokter, ud.nama_lengkap AS nama_dokter, d.spesialisasi,
               COUNT(rk.id_rating) AS jumlah_ulasan,
               COALESCE(ROUND(AVG(rk.rating), 1), 0) AS rata_rating
        FROM dokter d
        JOIN pengguna ud ON d.id_pengguna = ud.id_pengguna
        LEFT JOIN rating_kunjungan rk ON rk.id_dokter = d.id_dokter
        WHERE ud.status = 'aktif'
        GROUP BY d.id_dokter
        ORDER BY rata_rating DESC, jumlah_ulasan DESC, ud.nama_lengkap ASC
    ")->fetchAll();

    $ratingList = $pdo->query("
        SELECT rk.*,
               p.nama_pasien, p.no_rm,
               res.kode_booking, res.tanggal AS tanggal_kunjungan,
               ud.nama_lengkap AS nama_dokter
        FROM rating_kunjungan rk
        JOIN pasien p ON rk.id_pasien = p.id_pasien
        JOIN dokter d ON rk.id_dokter = d.id_dokter
        JOIN pengguna ud ON d.id_pengguna = ud.id_pengguna
        LEFT JOIN reservasi res ON rk.id_reservasi = res.id_reservasi
        ORDER BY rk.id_rating DESC
        LIMIT 50
    ")->fetchAll();
    ?>

    <style>
        .rk-kpi-strip {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 10px;
            margin-bottom: 16px;
        }
        .rk-kpi-item {
            background: var(--surface);
            border: 1px solid var(--border-color);
            border-radius: 12px;
            padding: 10px 14px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
        }
        .rk-kpi-label { font-size: 11.5px; font-weight: 700; color: var(--text-muted); }
        .rk-kpi-val   { font-size: 16px; font-weight: 800; color: var(--text-main); white-space: nowrap; }
        .rk-pill {
            padding: 6px 14px;
            border-radius: 999px;
            font-size: 12.5px;
            font-weight: 700;
            text-decoration: none;
            color: var(--text-muted);
            background: var(--surface);
            border: 1px solid var(--border-color);
        }
        .rk-pill.active {
            background: var(--primary);
            color: #fff;
            border-color: var(--primary);
        }
        @media (max-width: 900px) {
            .rk-kpi-strip { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
    </style>

    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <div>
            <h1 style="font-family:var(--font-heading); font-size:22px; margin:0;">Rating &amp; Keluhan Dokter</h1>
            <p class="text-muted" style="font-size:13px; margin:2px 0 0;">Pantau kepuasan pasien serta tindak lanjuti keluhan privat tentang dokter (hanya terlihat oleh Admin).</p>
        </div>
    </div>

    <!-- KPI Strip -->
    <div class="rk-kpi-strip">
        <div class="rk-kpi-item" style="border-left:3px solid #EF4444;">
            <span class="rk-kpi-label">Keluhan Baru</span>
            <span class="rk-kpi-val"><?= $countKelBaru ?></span>
        </div>
        <div class="rk-kpi-item" style="border-left:3px solid #F59E0B;">
            <span class="rk-kpi-label">Total Keluhan</span>
            <span class="rk-kpi-val"><?= $countKelTotal ?></span>
        </div>
        <div class="rk-kpi-item" style="border-left:3px solid var(--primary);">
            <span class="rk-kpi-label">Rata-Rata Rating</span>
            <span class="rk-kpi-val"><i class="bx bxs-star" style="color:#F59E0B;"></i> <?= number_format($avgRating, 1) ?> / 5</span>
        </div>
        <div class="rk-kpi-item" style="border-left:3px solid #10B981;">
            <span class="rk-kpi-label">Total Ulasan</span>
            <span class="rk-kpi-val"><?= $totalRating ?> Ulasan</span>
        </div>
    </div>

    <!-- Tabs Utama -->
    <div class="d-flex flex-wrap gap-2 mb-3">
        <a href="<?= base_url('admin/kelola_rating_keluhan.php?tab=keluhan') ?>" class="rk-pill <?= $tab === 'keluhan' ? 'active' : '' ?>">
            <i class="bx bx-lock-alt"></i> Keluhan Dokter (Privat Admin) (<?= $countKelTotal ?>)
        </a>
        <a href="<?= base_url('admin/kelola_rating_keluhan.php?tab=rating') ?>" class="rk-pill <?= $tab === 'rating' ? 'active' : '' ?>">
            <i class="bx bxs-star"></i> Rekap Rating &amp; Ulasan (<?= $totalRating ?>)
        </a>
    </div>

    <?php if ($tab === 'keluhan'): ?>
        <div class="alert alert-info mb-3 py-2 px-3" style="font-size:12.5px;">
            <i class="bx bx-shield-quarter" style="font-size:18px;"></i>
            <span><strong>Kanal Privat Admin:</strong> Semua keluhan dokter dari pasien hanya diteruskan ke halaman Admin ini dan tidak tampil di portal dokter maupun publik.</span>
        </div>

        <div class="d-flex flex-wrap gap-2 mb-3">
            <?php foreach (['semua' => 'Semua', 'baru' => 'Baru', 'diproses' => 'Diproses', 'selesai' => 'Selesai'] as $sKey => $sLabel): ?>
                <a href="<?= base_url('admin/kelola_rating_keluhan.php?tab=keluhan&status=' . $sKey) ?>"
                   class="btn <?= $statusFilter === $sKey ? 'btn-primary' : 'btn-secondary' ?> btn-sm" style="font-size:12px;">
                    <?= $sLabel ?>
                </a>
            <?php endforeach; ?>
        </div>

        <div class="card p-0" style="overflow:hidden;">
            <div class="table-responsive">
                <table class="table mb-0 align-middle">
                    <thead>
                        <tr>
                            <th>Pasien &amp; Kunjungan</th>
                            <th>Dokter Terlapor</th>
                            <th style="min-width:280px;">Kategori &amp; Keluhan</th>
                            <th class="text-center">Status</th>
                            <th class="text-end">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($keluhanList)): ?>
                            <tr>
                                <td colspan="5" class="text-center py-5 text-muted">Belum ada keluhan pasien pada filter ini.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($keluhanList as $k):
                                $bCls = $k['status'] === 'selesai' ? 'badge-success' : ($k['status'] === 'diproses' ? 'badge-info' : 'badge-danger');
                                $kPayload = json_encode([
                                    'id_keluhan'      => (int)$k['id_keluhan'],
                                    'nama_pasien'     => $k['nama_pasien'],
                                    'no_rm'           => $k['no_rm'],
                                    'nama_dokter'     => $k['nama_dokter'],
                                    'kode_booking'    => $k['kode_booking'] ?: ('#' . $k['id_reservasi']),
                                    'kategori'        => $k['kategori'],
                                    'isi_keluhan'     => $k['isi_keluhan'],
                                    'status'          => $k['status'],
                                    'tanggapan_admin' => $k['tanggapan_admin'] ?? '',
                                ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
                            ?>
                            <tr>
                                <td>
                                    <strong style="font-size:13.5px;"><?= e($k['nama_pasien']) ?></strong>
                                    <div class="text-muted" style="font-size:11.5px;">
                                        <?= e($k['no_rm']) ?> &bull; #<?= e($k['kode_booking'] ?: $k['id_reservasi']) ?>
                                    </div>
                                    <div class="text-muted" style="font-size:11px;">
                                        <?= tanggal_indo(date('Y-m-d', strtotime($k['created_at']))) ?>
                                    </div>
                                </td>
                                <td>
                                    <strong style="font-size:13.5px;"><?= e($k['nama_dokter']) ?></strong>
                                    <div class="text-muted" style="font-size:11.5px;"><?= e(format_spesialisasi_dokter($k['spesialisasi'])) ?></div>
                                    <?php if (!empty($k['nilai_rating'])): ?>
                                        <span class="badge badge-gold mt-1" style="font-size:10.5px;">Rating: <?= (int)$k['nilai_rating'] ?>/5</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge badge-warning mb-1" style="font-size:10.5px;"><?= e($k['kategori']) ?></span>
                                    <div style="font-size:13px; color:var(--text-main); line-height:1.45;"><?= e($k['isi_keluhan']) ?></div>
                                    <?php if (!empty($k['tanggapan_admin'])): ?>
                                        <div class="mt-1 text-muted" style="font-size:12px;">
                                            <i class="bx bx-reply text-primary"></i> <strong>Tanggapan:</strong> <?= e($k['tanggapan_admin']) ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <span class="badge <?= $bCls ?>" style="font-size:11px;"><?= ucfirst($k['status']) ?></span>
                                </td>
                                <td class="text-end" style="white-space:nowrap;">
                                    <button type="button" class="btn btn-primary btn-sm" onclick='bukaModalTanggapi(<?= $kPayload ?>)'>
                                        <i class="bx bx-message-square-edit"></i> Tanggapi
                                    </button>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    <?php else: ?>
        <!-- Rekap Per Dokter -->
        <div class="row g-3 mb-4">
            <?php foreach ($ratingRekapDokter as $rd): ?>
            <div class="col-12 col-md-4">
                <div class="card p-3 h-100">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <div>
                            <strong style="font-size:14.5px;"><?= e($rd['nama_dokter']) ?></strong>
                            <div class="text-muted" style="font-size:12px;"><?= e(format_spesialisasi_dokter($rd['spesialisasi'])) ?></div>
                        </div>
                        <span class="badge badge-gold" style="font-size:12.5px;">
                            <i class="bx bxs-star"></i> <?= number_format((float)$rd['rata_rating'], 1) ?>
                        </span>
                    </div>
                    <div class="text-muted mt-2" style="font-size:12px;">Total <?= (int)$rd['jumlah_ulasan'] ?> ulasan pasien</div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>

        <div class="card p-0" style="overflow:hidden;">
            <div class="table-responsive">
                <table class="table mb-0 align-middle">
                    <thead>
                        <tr>
                            <th>Pasien</th>
                            <th>Dokter</th>
                            <th class="text-center">Rating</th>
                            <th>Ulasan</th>
                            <th>Tanggal</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($ratingList)): ?>
                            <tr>
                                <td colspan="5" class="text-center py-5 text-muted">Belum ada rating kunjungan dari pasien.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($ratingList as $rl): ?>
                            <tr>
                                <td>
                                    <strong style="font-size:13.5px;"><?= e($rl['nama_pasien']) ?></strong>
                                    <div class="text-muted" style="font-size:11.5px;"><?= e($rl['no_rm']) ?> &bull; #<?= e($rl['kode_booking'] ?: $rl['id_reservasi']) ?></div>
                                </td>
                                <td style="font-size:13.5px;"><strong><?= e($rl['nama_dokter']) ?></strong></td>
                                <td class="text-center">
                                    <span class="badge badge-gold" style="font-size:12px;">
                                        <i class="bx bxs-star"></i> <?= (int)$rl['rating'] ?>/5
                                    </span>
                                </td>
                                <td style="font-size:13px;"><?= e($rl['ulasan'] ?: '-') ?></td>
                                <td style="font-size:12px; white-space:nowrap;"><?= tanggal_indo(date('Y-m-d', strtotime($rl['created_at']))) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>

    <!-- MODAL TANGGAPI KELUHAN -->
    <div id="modal-tanggapi-keluhan" class="modal-backdrop" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.55); z-index:9999; align-items:center; justify-content:center; padding:16px;">
        <div class="card p-4" style="max-width:540px; width:100%; max-height:90vh; overflow-y:auto; background:var(--surface);">
            <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom">
                <h4 style="margin:0; font-family:var(--font-heading);">Tanggapi Keluhan Pasien</h4>
                <button type="button" class="btn btn-ghost btn-sm" onclick="tutupModalTanggapi()" style="font-size:20px;">&times;</button>
            </div>

            <form method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="tanggapi_keluhan">
                <input type="hidden" name="id_keluhan" id="tk-id-keluhan" value="">

                <div class="p-3 mb-3" style="background:var(--surface-subtle); border-radius:10px; border:1px solid var(--border-color); font-size:13px;">
                    <div id="tk-meta" style="font-weight:700; color:var(--text-main); margin-bottom:4px;"></div>
                    <div id="tk-kat" class="text-muted" style="font-size:12px; margin-bottom:6px;"></div>
                    <div id="tk-isi" style="color:var(--text-main); line-height:1.5;"></div>
                </div>

                <div class="mb-3">
                    <label class="form-label font-bold">Status Penanganan</label>
                    <select name="status" id="tk-status" class="form-select">
                        <option value="baru">Baru</option>
                        <option value="diproses">Diproses</option>
                        <option value="selesai">Selesai</option>
                    </select>
                </div>

                <div class="mb-3">
                    <label class="form-label font-bold">Tanggapan / Catatan Admin</label>
                    <textarea name="tanggapan_admin" id="tk-tanggapan" class="form-control" rows="4" placeholder="Tuliskan tindak lanjut atau tanggapan resmi Admin..."></textarea>
                </div>

                <div class="mb-4">
                    <label class="d-flex align-items-center gap-2" style="cursor:pointer; font-size:13px;">
                        <input type="checkbox" name="kirim_notif_pasien" value="1" checked>
                        <span>Kirim tanggapan ini ke kotak pesan portal pasien</span>
                    </label>
                </div>

                <div class="d-flex justify-content-end gap-2">
                    <button type="button" class="btn btn-secondary btn-sm" onclick="tutupModalTanggapi()">Batal</button>
                    <button type="submit" class="btn btn-primary btn-sm">
                        <i class="bx bx-save"></i> Simpan Tanggapan
                    </button>
                </div>
            </form>
        </div>
    </div>

    <script>
    function bukaModalTanggapi(k) {
        document.getElementById('tk-id-keluhan').value = k.id_keluhan;
        document.getElementById('tk-meta').innerText =
            k.nama_pasien + ' (' + k.no_rm + ') • Dokter: ' + k.nama_dokter;
        document.getElementById('tk-kat').innerText =
            'Kunjungan #' + k.kode_booking + ' • Kategori: ' + k.kategori;
        document.getElementById('tk-isi').innerText = k.isi_keluhan;
        document.getElementById('tk-status').value = k.status === 'baru' ? 'diproses' : k.status;
        document.getElementById('tk-tanggapan').value = k.tanggapan_admin || '';

        const modal = document.getElementById('modal-tanggapi-keluhan');
        modal.style.display = 'flex';
        modal.classList.add('is-open');
    }

    function tutupModalTanggapi() {
        const modal = document.getElementById('modal-tanggapi-keluhan');
        if (!modal) return;
        modal.classList.remove('is-open');
        modal.style.display = 'none';
    }
    </script>
    <?php
}, 'rating_keluhan');
