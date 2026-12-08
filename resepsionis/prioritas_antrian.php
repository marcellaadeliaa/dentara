<?php
/**
 * DENTARA - Portal Resepsionis: Pengaturan Prioritas Antrean (Normal & Darurat)
 * File: resepsionis/prioritas_antrian.php
 */

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout_staff.php';

require_role(['resepsionis', 'admin']);

// Handle POST: Ubah Prioritas (0 = Normal, 2 = Darurat)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $return_query = '';
    if (!empty($_POST['return_query'])) {
        parse_str((string)$_POST['return_query'], $parsed_q);
        $clean_q = [];
        foreach (['level', 'tanggal', 'dokter', 'q'] as $k) {
            if (isset($parsed_q[$k]) && is_string($parsed_q[$k]) && $parsed_q[$k] !== '') {
                $clean_q[$k] = $parsed_q[$k];
            }
        }
        if (!empty($clean_q)) {
            $return_query = '?' . http_build_query($clean_q);
        }
    }
    $redirect_back = base_url('resepsionis/prioritas_antrian.php' . $return_query);

    if (!verify_csrf()) {
        set_flash('error', 'Token Kadaluarsa', 'Silakan coba lagi.');
        header('Location: ' . $redirect_back);
        exit;
    }

    $id_antrian  = (int)($_POST['id_antrian'] ?? 0);
    $prioritas   = ((int)($_POST['prioritas'] ?? 0)) > 0 ? 2 : 0;
    $alasan_prio = $prioritas === 2 ? trim((string)($_POST['alasan_prioritas'] ?? '')) : '';

    if ($id_antrian <= 0) {
        set_flash('error', 'Tidak Valid', 'Antrean tidak ditemukan.');
        header('Location: ' . $redirect_back);
        exit;
    }

    if ($prioritas === 2 && $alasan_prio === '') {
        set_flash('warning', 'Alasan Wajib Diisi', 'Isi alasan singkat untuk antrean Darurat.');
        header('Location: ' . base_url('resepsionis/prioritas_antrian.php?id=' . $id_antrian));
        exit;
    }

    try {
        $stmt_cek = $pdo->prepare("
            SELECT a.id_antrian, COALESCE(p.nama_pasien, r.nama_tamu) AS nama_pasien
            FROM antrian a
            JOIN reservasi r ON a.id_reservasi = r.id_reservasi
            LEFT JOIN pasien p ON r.id_pasien = p.id_pasien
            WHERE a.id_antrian = ?
        ");
        $stmt_cek->execute([$id_antrian]);
        $target = $stmt_cek->fetch();
        if (!$target) {
            throw new Exception('Data antrean tidak ditemukan.');
        }

        $stmt_u = $pdo->prepare("UPDATE antrian SET prioritas = ?, alasan_prioritas = ? WHERE id_antrian = ?");
        $stmt_u->execute([$prioritas, $alasan_prio !== '' ? mb_substr($alasan_prio, 0, 255) : null, $id_antrian]);

        $_SESSION['tv_priority_ping'] = ['ts' => (int)round(microtime(true) * 1000)];

        $lbl = $prioritas === 2 ? 'Darurat' : 'Normal';
        catat_log($pdo, 'UPDATE_PRIORITAS', "Prioritas antrean #{$id_antrian} ({$target['nama_pasien']}) -> {$lbl}");
        set_flash('success', 'Prioritas Diperbarui', "{$target['nama_pasien']} diubah menjadi {$lbl}.");
    } catch (Exception $e) {
        set_flash('error', 'Gagal Update', $e->getMessage());
    }

    header('Location: ' . $redirect_back);
    exit;
}

render_staff_layout('Prioritas Antrean', function() {
    global $pdo;

    $today = date('Y-m-d');
    $focus_id = max(0, (int)($_GET['id'] ?? 0));

    $filter_level = trim((string)($_GET['level'] ?? ''));
    if (!in_array($filter_level, ['', 'darurat', 'normal'], true)) {
        $filter_level = '';
    }

    $filter_tanggal_raw = trim((string)($_GET['tanggal'] ?? ''));
    $filter_tanggal = preg_match('/^\d{4}-\d{2}-\d{2}$/', $filter_tanggal_raw) ? $filter_tanggal_raw : $today;
    $filter_dokter = max(0, (int)($_GET['dokter'] ?? 0));
    $filter_q = trim((string)($_GET['q'] ?? ''));

    $has_filter = ($filter_level !== '' || $filter_tanggal !== $today || $filter_dokter > 0 || $filter_q !== '');

    $base_params = [
        'level'   => $filter_level,
        'tanggal' => $filter_tanggal !== $today ? $filter_tanggal : '',
        'dokter'  => $filter_dokter > 0 ? (string)$filter_dokter : '',
        'q'       => $filter_q,
    ];
    $build_url = static function(array $overrides = []) use ($base_params, $today): string {
        $merged = array_merge($base_params, $overrides);
        if (($merged['tanggal'] ?? '') === $today) {
            $merged['tanggal'] = '';
        }
        $clean = array_filter($merged, static fn($v) => $v !== '' && $v !== null);
        $qs = http_build_query($clean);
        return base_url('resepsionis/prioritas_antrian.php' . ($qs !== '' ? '?' . $qs : ''));
    };
    $current_query_str = http_build_query(array_filter($base_params, static fn($v) => $v !== ''));

    $dokters_list = $pdo->query("
        SELECT d.id_dokter, u.nama_lengkap
        FROM dokter d
        JOIN pengguna u ON d.id_pengguna = u.id_pengguna
        WHERE u.status = 'aktif'
        ORDER BY d.id_dokter ASC
    ")->fetchAll();

    // Filter dasar: tampilkan antrean pada tanggal terpilih (default hari ini saja)
    $where_base = ["a.tanggal = ?"];
    $params_base = [$filter_tanggal];

    if ($filter_dokter > 0) {
        $where_base[] = "a.id_dokter = ?";
        $params_base[] = $filter_dokter;
    }
    if ($filter_q !== '') {
        $like = '%' . $filter_q . '%';
        $where_base[] = "(COALESCE(p.nama_pasien, r.nama_tamu) LIKE ? OR p.no_rm LIKE ? OR a.kode_antrian LIKE ? OR r.kode_booking LIKE ?)";
        array_push($params_base, $like, $like, $like, $like);
    }
    $where_base_sql = 'WHERE ' . implode(' AND ', $where_base);

    // Hitung jumlah Semua / Darurat / Normal
    $stmt_cnt = $pdo->prepare("
        SELECT
            COUNT(*) AS total_all,
            SUM(CASE WHEN a.prioritas > 0 THEN 1 ELSE 0 END) AS total_darurat,
            SUM(CASE WHEN a.prioritas = 0 THEN 1 ELSE 0 END) AS total_normal
        FROM antrian a
        JOIN reservasi r ON a.id_reservasi = r.id_reservasi
        LEFT JOIN pasien p ON r.id_pasien = p.id_pasien
        {$where_base_sql}
    ");
    $stmt_cnt->execute($params_base);
    $cnt = $stmt_cnt->fetch() ?: [];
    $cnt_all     = (int)($cnt['total_all'] ?? 0);
    $cnt_darurat = (int)($cnt['total_darurat'] ?? 0);
    $cnt_normal  = (int)($cnt['total_normal'] ?? 0);

    // Query daftar antrean
    $where_main  = $where_base;
    $params_main = $params_base;
    if ($filter_level === 'darurat') {
        $where_main[] = "a.prioritas > 0";
    } elseif ($filter_level === 'normal') {
        $where_main[] = "a.prioritas = 0";
    }
    $where_main_sql = 'WHERE ' . implode(' AND ', $where_main);

    $stmt_list = $pdo->prepare("
        SELECT a.*, r.kode_booking,
               COALESCE(p.nama_pasien, r.nama_tamu) AS nama_pasien,
               p.no_rm, p.alergi_obat,
               u.nama_lengkap AS nama_dokter
        FROM antrian a
        JOIN reservasi r ON a.id_reservasi = r.id_reservasi
        LEFT JOIN pasien p ON r.id_pasien = p.id_pasien
        JOIN dokter d ON a.id_dokter = d.id_dokter
        JOIN pengguna u ON d.id_pengguna = u.id_pengguna
        {$where_main_sql}
        ORDER BY
            FIELD(a.status, 'menunggu', 'ditunda', 'dipanggil', 'diperiksa', 'selesai') ASC,
            (a.prioritas > 0) DESC,
            a.tanggal DESC,
            a.nomor_antrian ASC
    ");
    $stmt_list->execute($params_main);
    $antreans = $stmt_list->fetchAll();

    $modal_map = [];
    $prepareRow = static function(array $row) use ($pdo): array {
        $ruang = resolve_info_ruang_dokter($pdo, (int)$row['id_dokter'], $row['tanggal']);
        return [
            'id_antrian'       => (int)$row['id_antrian'],
            'kode_antrian'     => format_kode_antrian($row['kode_antrian'] ?? null, (int)$row['nomor_antrian'], $ruang['prefix']),
            'tanggal'          => date('d/m/Y', strtotime($row['tanggal'])),
            'nama_pasien'      => $row['nama_pasien'] ?? 'Pasien',
            'no_rm'            => $row['no_rm'] ?: '-',
            'alergi_obat'      => $row['alergi_obat'] ?? '',
            'nama_dokter'      => format_nama_dokter($row['nama_dokter'] ?? ''),
            'nama_ruangan'     => $row['nama_ruangan'] ?: $ruang['nama_ruangan'],
            'status'           => $row['status'],
            'is_darurat'       => ((int)$row['prioritas']) > 0,
            'alasan_prioritas' => $row['alasan_prioritas'] ?? '',
        ];
    };

    $rows = [];
    foreach ($antreans as $a) {
        $item = $prepareRow($a);
        $rows[] = $item;
        $modal_map[$item['id_antrian']] = $item;
    }

    // Jika dibuka lewat ?id= dari dashboard dan tidak masuk filter aktif, tetap muat untuk modal
    if ($focus_id > 0 && !isset($modal_map[$focus_id])) {
        $stmt_f = $pdo->prepare("
            SELECT a.*, r.kode_booking,
                   COALESCE(p.nama_pasien, r.nama_tamu) AS nama_pasien,
                   p.no_rm, p.alergi_obat,
                   u.nama_lengkap AS nama_dokter
            FROM antrian a
            JOIN reservasi r ON a.id_reservasi = r.id_reservasi
            LEFT JOIN pasien p ON r.id_pasien = p.id_pasien
            JOIN dokter d ON a.id_dokter = d.id_dokter
            JOIN pengguna u ON d.id_pengguna = u.id_pengguna
            WHERE a.id_antrian = ?
        ");
        $stmt_f->execute([$focus_id]);
        if ($f_row = $stmt_f->fetch()) {
            $modal_map[$focus_id] = $prepareRow($f_row);
        }
    }
?>
<style>
    .prio-tabs {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        margin-bottom: 14px;
    }
    .prio-tab {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 6px 14px;
        border-radius: 999px;
        font-size: 13px;
        font-weight: 700;
        text-decoration: none;
        color: var(--text-muted);
        background: var(--surface);
        border: 1px solid var(--border-color);
        transition: all 0.15s ease;
    }
    .prio-tab:hover {
        border-color: var(--primary);
        color: var(--primary);
    }
    .prio-tab.is-active {
        background: var(--primary);
        border-color: var(--primary);
        color: #FFFFFF;
    }
    .prio-tab.is-active-danger {
        background: #DC2626;
        border-color: #DC2626;
        color: #FFFFFF;
    }
    .prio-filter-row {
        display: grid;
        grid-template-columns: minmax(180px, 1.5fr) 165px minmax(170px, 1fr) auto;
        gap: 10px;
        align-items: center;
    }
    .prio-radio-grid {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 10px;
    }
    .prio-radio-card {
        position: relative;
        border: 2px solid var(--border-color);
        border-radius: 10px;
        padding: 12px 14px;
        cursor: pointer;
        background: var(--surface-subtle);
        text-align: center;
        font-weight: 800;
        font-size: 14px;
        transition: all 0.15s ease;
    }
    .prio-radio-card input {
        position: absolute;
        opacity: 0;
        pointer-events: none;
    }
    .prio-radio-card.is-normal {
        border-color: var(--primary);
        background: rgba(43, 181, 160, 0.12);
        color: var(--primary);
    }
    .prio-radio-card.is-darurat {
        border-color: #DC2626;
        background: rgba(239, 68, 68, 0.12);
        color: #DC2626;
    }
    .prio-chip {
        border: 1px solid var(--border-color);
        background: var(--surface);
        color: var(--text-muted);
        border-radius: 999px;
        padding: 3px 10px;
        font-size: 11.5px;
        font-weight: 700;
        cursor: pointer;
    }
    .prio-chip:hover {
        border-color: #DC2626;
        color: #DC2626;
    }
    @media (max-width: 768px) {
        .prio-filter-row {
            grid-template-columns: 1fr;
        }
    }
</style>

<div class="fade-in">
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-3 mb-4">
        <h1 style="font-size:var(--text-2xl); margin:0; font-family:var(--font-heading);">Prioritas Antrean</h1>
        <a href="<?= base_url('resepsionis/dashboard_antrian.php') ?>" class="btn btn-secondary btn-sm">
            <i class="bx bx-arrow-back"></i> Dashboard Antrean
        </a>
    </div>

    <!-- Tab Ringkas: Semua / Darurat / Normal -->
    <div class="prio-tabs">
        <a href="<?= $build_url(['level' => '']) ?>" class="prio-tab <?= $filter_level === '' ? 'is-active' : '' ?>">
            Semua (<?= $cnt_all ?>)
        </a>
        <a href="<?= $build_url(['level' => 'darurat']) ?>" class="prio-tab <?= $filter_level === 'darurat' ? 'is-active-danger' : '' ?>">
            <i class="bx bxs-ambulance"></i> Darurat (<?= $cnt_darurat ?>)
        </a>
        <a href="<?= $build_url(['level' => 'normal']) ?>" class="prio-tab <?= $filter_level === 'normal' ? 'is-active' : '' ?>">
            Normal (<?= $cnt_normal ?>)
        </a>
    </div>

    <!-- Filter 1 Baris -->
    <div class="card p-3 mb-4" style="background:var(--surface);">
        <form method="GET" action="<?= base_url('resepsionis/prioritas_antrian.php') ?>" class="prio-filter-row">
            <?php if ($filter_level !== ''): ?>
                <input type="hidden" name="level" value="<?= e($filter_level) ?>">
            <?php endif; ?>

            <input type="text" name="q" value="<?= e($filter_q) ?>" class="form-control form-control-sm" placeholder="Cari nama pasien, No. RM, atau kode...">
            <input type="date" name="tanggal" value="<?= e($filter_tanggal) ?>" class="form-control form-control-sm" title="Pilih tanggal antrean">
            <select name="dokter" class="form-select form-select-sm">
                <option value="">Semua Dokter</option>
                <?php foreach ($dokters_list as $dl): ?>
                    <option value="<?= (int)$dl['id_dokter'] ?>" <?= $filter_dokter === (int)$dl['id_dokter'] ? 'selected' : '' ?>>
                        <?= e(format_nama_dokter($dl['nama_lengkap'])) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-primary btn-sm" style="height:36px;">
                    <i class="bx bx-filter-alt"></i> Filter
                </button>
                <?php if ($has_filter): ?>
                    <a href="<?= base_url('resepsionis/prioritas_antrian.php') ?>" class="btn btn-secondary btn-sm" style="height:36px; display:inline-flex; align-items:center;">
                        Reset
                    </a>
                <?php endif; ?>
            </div>
        </form>
    </div>

    <!-- Tabel Antrean Ringkas -->
    <div class="card p-0" style="background:var(--surface); overflow:hidden;">
        <div class="table-responsive">
            <table class="table mb-0" style="font-size:13.5px;">
                <thead>
                    <tr>
                        <th style="width:130px;">Antrean</th>
                        <th>Pasien</th>
                        <th>Dokter &amp; Ruang</th>
                        <th>Prioritas</th>
                        <th class="text-end" style="width:190px;">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)): ?>
                        <tr>
                            <td colspan="5" class="text-center py-5 text-muted">
                                Belum ada antrean pada tanggal <?= e(tanggal_indo($filter_tanggal, true)) ?>.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($rows as $item):
                            $is_darurat = $item['is_darurat'];
                            $is_selesai = ($item['status'] === 'selesai');
                            $st_cls = match ($item['status']) {
                                'dipanggil' => 'badge-danger',
                                'diperiksa' => 'badge-info',
                                'ditunda'   => 'badge-warning',
                                'selesai'   => 'badge-success',
                                default     => 'badge-secondary'
                            };
                        ?>
                            <tr id="prio-row-<?= $item['id_antrian'] ?>" style="<?= $is_darurat ? 'background:rgba(239,68,68,0.04);' : '' ?><?= ($focus_id === $item['id_antrian']) ? ' outline:2px solid var(--primary);' : '' ?>">
                                <td>
                                    <strong style="font-family:var(--font-heading); font-size:16px; color:var(--primary);"><?= e($item['kode_antrian']) ?></strong>
                                    <div style="font-size:11px; color:var(--text-muted); margin-top:2px;">
                                        <?= e($item['tanggal']) ?> &bull; <span class="badge <?= $st_cls ?>" style="font-size:10px;"><?= ucfirst(e($item['status'])) ?></span>
                                    </div>
                                </td>
                                <td>
                                    <strong><?= e($item['nama_pasien']) ?></strong>
                                    <?php if ($item['alergi_obat'] !== ''): ?>
                                        <span class="badge badge-danger" style="font-size:10px; margin-left:4px;" title="Alergi: <?= e($item['alergi_obat']) ?>">Alergi</span>
                                    <?php endif; ?>
                                    <div style="font-size:11.5px; color:var(--text-muted);"><?= e($item['no_rm']) ?></div>
                                </td>
                                <td>
                                    <div style="font-weight:600;"><?= e($item['nama_dokter']) ?></div>
                                    <div style="font-size:11.5px; color:var(--text-muted);"><?= e($item['nama_ruangan']) ?></div>
                                </td>
                                <td>
                                    <?php if ($is_darurat): ?>
                                        <span class="badge badge-danger"><i class="bx bxs-ambulance"></i> Darurat</span>
                                        <?php if ($item['alasan_prioritas'] !== ''): ?>
                                            <div style="font-size:11.5px; color:#991B1B; margin-top:3px;"><?= e($item['alasan_prioritas']) ?></div>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="badge badge-mint">Normal</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end" style="white-space:nowrap;">
                                    <?php if ($is_selesai): ?>
                                        <span class="text-muted" style="font-size:12px;">Selesai</span>
                                    <?php elseif ($is_darurat): ?>
                                        <form method="POST" action="<?= base_url('resepsionis/prioritas_antrian.php') ?>" class="d-inline">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="id_antrian" value="<?= $item['id_antrian'] ?>">
                                            <input type="hidden" name="prioritas" value="0">
                                            <input type="hidden" name="alasan_prioritas" value="">
                                            <input type="hidden" name="return_query" value="<?= e($current_query_str) ?>">
                                            <button type="submit" class="btn btn-secondary btn-sm">Normal</button>
                                        </form>
                                        <button type="button" class="btn btn-ghost btn-sm text-primary" onclick="bukaModalPrioritas(<?= $item['id_antrian'] ?>, 2)" title="Ubah Alasan">
                                            <i class="bx bx-edit-alt" style="font-size:17px;"></i>
                                        </button>
                                    <?php else: ?>
                                        <button type="button" class="btn btn-sm" onclick="bukaModalPrioritas(<?= $item['id_antrian'] ?>, 2)"
                                                style="background:rgba(239,68,68,0.12); color:#DC2626; border:1px solid rgba(239,68,68,0.4); font-weight:700;">
                                            <i class="bx bxs-ambulance"></i> Jadikan Darurat
                                        </button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Modal Ringkas Ubah Prioritas -->
<div id="modal-prioritas" class="modal-backdrop" onclick="if(event.target===this) tutupModalPrioritas()" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.6); z-index:9999; align-items:center; justify-content:center; backdrop-filter:blur(3px);">
    <div class="card p-4" style="max-width:460px; width:92%; background:var(--surface); border-radius:12px;">
        <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom">
            <h4 style="margin:0; font-family:var(--font-heading);">Atur Prioritas</h4>
            <button type="button" class="btn btn-ghost btn-sm" onclick="tutupModalPrioritas()" style="font-size:20px;">&times;</button>
        </div>

        <div class="p-3 mb-3 rounded d-flex justify-content-between align-items-center" style="background:var(--surface-subtle); border:1px solid var(--border-color);">
            <div>
                <strong id="mp-nama" style="font-size:15px;">-</strong>
                <div class="text-muted" style="font-size:12px;" id="mp-dokter">-</div>
            </div>
            <span class="badge badge-primary" style="font-size:14px;" id="mp-kode">--</span>
        </div>

        <form method="POST" action="<?= base_url('resepsionis/prioritas_antrian.php') ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="id_antrian" id="mp-id" value="">
            <input type="hidden" name="return_query" value="<?= e($current_query_str) ?>">

            <div class="prio-radio-grid mb-3">
                <label class="prio-radio-card" id="mp-opt-0" onclick="setModalLevel(0)">
                    <input type="radio" name="prioritas" value="0"> Normal
                </label>
                <label class="prio-radio-card" id="mp-opt-2" onclick="setModalLevel(2)">
                    <input type="radio" name="prioritas" value="2"> <i class="bx bxs-ambulance"></i> Darurat
                </label>
            </div>

            <div class="mb-3" id="mp-alasan-box">
                <label class="form-label required font-bold" style="font-size:12.5px;">Alasan Darurat</label>
                <input type="text" name="alasan_prioritas" id="mp-alasan" class="form-control" placeholder="Contoh: Nyeri hebat / perdarahan">
                <div class="d-flex flex-wrap gap-1 mt-2">
                    <button type="button" class="prio-chip" onclick="pilihAlasan('Nyeri gigi hebat')">Nyeri hebat</button>
                    <button type="button" class="prio-chip" onclick="pilihAlasan('Perdarahan / Trauma')">Perdarahan</button>
                    <button type="button" class="prio-chip" onclick="pilihAlasan('Bengkak / Abses')">Bengkak</button>
                    <button type="button" class="prio-chip" onclick="pilihAlasan('Lansia / Ibu hamil')">Lansia / Hamil</button>
                </div>
            </div>

            <div class="d-flex justify-content-end gap-2 pt-2 border-top">
                <button type="button" class="btn btn-secondary btn-sm" onclick="tutupModalPrioritas()">Batal</button>
                <button type="submit" class="btn btn-primary btn-sm">Simpan</button>
            </div>
        </form>
    </div>
</div>

<script>
var PRIO_ITEMS = <?= json_encode($modal_map, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
var PRIO_FOCUS_ID = <?= (int)$focus_id ?>;

function setModalLevel(lvl) {
    const isDarurat = Number(lvl) > 0;
    const opt0 = document.getElementById('mp-opt-0');
    const opt2 = document.getElementById('mp-opt-2');
    const box  = document.getElementById('mp-alasan-box');
    const inp  = document.getElementById('mp-alasan');

    opt0.classList.toggle('is-normal', !isDarurat);
    opt2.classList.toggle('is-darurat', isDarurat);
    opt0.querySelector('input').checked = !isDarurat;
    opt2.querySelector('input').checked = isDarurat;

    box.style.display = isDarurat ? 'block' : 'none';
    inp.required = isDarurat;
}

function pilihAlasan(txt) {
    const inp = document.getElementById('mp-alasan');
    if (inp) {
        inp.value = txt;
        inp.focus();
    }
}

function bukaModalPrioritas(idAntrian, presetLevel = null) {
    const item = PRIO_ITEMS[String(idAntrian)] || PRIO_ITEMS[Number(idAntrian)];
    if (!item) return;

    document.getElementById('mp-id').value = item.id_antrian;
    document.getElementById('mp-nama').innerText = item.nama_pasien;
    document.getElementById('mp-dokter').innerText = `${item.nama_dokter} • ${item.nama_ruangan}`;
    document.getElementById('mp-kode').innerText = item.kode_antrian;
    document.getElementById('mp-alasan').value = item.alasan_prioritas || '';

    const lvl = (presetLevel !== null && presetLevel !== undefined) ? Number(presetLevel) : (item.is_darurat ? 2 : 0);
    setModalLevel(lvl);

    const modal = document.getElementById('modal-prioritas');
    modal.style.display = 'flex';
    modal.classList.add('is-open');
    document.body.style.overflow = 'hidden';
}

function tutupModalPrioritas() {
    const modal = document.getElementById('modal-prioritas');
    if (!modal) return;
    modal.classList.remove('is-open');
    modal.style.display = 'none';
    document.body.style.overflow = '';
}

if (window._dentaraPrioEsc) {
    document.removeEventListener('keydown', window._dentaraPrioEsc);
}
window._dentaraPrioEsc = function(e) {
    if (e.key === 'Escape') tutupModalPrioritas();
};
document.addEventListener('keydown', window._dentaraPrioEsc);

if (window.DENTARA && typeof DENTARA.onLeave === 'function') {
    DENTARA.onLeave(function() {
        if (window._dentaraPrioEsc) {
            document.removeEventListener('keydown', window._dentaraPrioEsc);
            window._dentaraPrioEsc = null;
        }
        document.body.style.overflow = '';
    });
}

if (PRIO_FOCUS_ID > 0 && (PRIO_ITEMS[String(PRIO_FOCUS_ID)] || PRIO_ITEMS[PRIO_FOCUS_ID])) {
    setTimeout(function() { bukaModalPrioritas(PRIO_FOCUS_ID); }, 80);
}
</script>
<?php
    $tv_prio_ping = $_SESSION['tv_priority_ping'] ?? null;
    if ($tv_prio_ping) {
        unset($_SESSION['tv_priority_ping']);
    }
?>
<?php if ($tv_prio_ping): ?>
<script>
(function() {
    const payload = <?= json_encode($tv_prio_ping) ?>;
    try {
        if ('BroadcastChannel' in window) {
            const ch = new BroadcastChannel('dentara_tv_call');
            ch.postMessage(payload);
            ch.close();
        }
    } catch (_) {}
    try {
        localStorage.setItem('dentara_tv_call_ping', JSON.stringify(payload));
    } catch (_) {}
})();
</script>
<?php endif; ?>
<?php
}, 'prioritas');
