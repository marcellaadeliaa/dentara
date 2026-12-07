<?php
/**
 * DENTARA - TV Layar Ruang Tunggu (Queue TV Monitor)
 * File: tv/monitor.php
 */

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/db_connect.php';

// Ambil info klinik dan promo untuk running ticker
global $pdo;
$stmt_k = $pdo->query("SELECT nama_klinik, telepon, alamat FROM pengaturan_klinik LIMIT 1");
$klinik = $stmt_k->fetch();

$stmt_promo = $pdo->query("SELECT judul, deskripsi FROM promo_banner WHERE status = 'aktif' LIMIT 3");
$promos = $stmt_promo->fetchAll();

$ticker_text = "Selamat datang di " . ($klinik['nama_klinik'] ?? 'DENTARA Dental Care') . " • Senyum Sehat, Hidup Hebat! • ";
foreach ($promos as $p) {
    $ticker_text .= e($p['judul']) . " : " . e($p['deskripsi']) . " • ";
}
$ticker_text .= "Harap menunggu hingga nomor antrean Anda dipanggil oleh dokter pemeriksa • ";
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Layar Monitor Antrean - DENTARA TV</title>
    <link rel="icon" type="image/svg+xml" href="<?= base_url('assets/img/favicon.svg') ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Fredoka:wght@600;700;800&family=Nunito:wght@400;600;700;800&display=swap" rel="stylesheet">
    <link href="https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">

    <link rel="stylesheet" href="<?= base_url('assets/css/design_tokens.css?v=' . (@filemtime(__DIR__ . '/../assets/css/design_tokens.css') ?: '1.2')) ?>">
    <link rel="stylesheet" href="<?= base_url('assets/css/tv.css?v=' . (@filemtime(__DIR__ . '/../assets/css/tv.css') ?: '1.2')) ?>">
</head>
<body class="tv-body">
    <!-- TV HEADER -->
    <header class="tv-header">
        <div style="display:flex; align-items:center; gap:16px;">
            <?= render_logo('lg', true, 'white') ?>
            <div style="border-left:2px solid #1E2D5A; padding-left:16px;">
                <h2 style="font-size:20px; color:#FFFFFF; margin:0; font-family:var(--font-heading);">Layar Informasi Antrean Ruang Tunggu</h2>
                <span style="font-size:12px; color:#64DDBB;"><?= tanggal_indo(date('Y-m-d'), true) ?></span>
            </div>
        </div>

        <div style="display:flex; align-items:center; gap:18px;">
            <div class="tv-controls">
                <button type="button" id="btn-audio-toggle" class="tv-btn tv-btn-audio-off" onclick="toggleAudio(event)">
                    <i class="bx bx-volume-full" id="icon-audio-toggle"></i>
                    <span id="label-audio-toggle">Aktifkan Suara</span>
                </button>
                <button type="button" id="btn-replay-call" class="tv-btn tv-btn-primary" onclick="replayCurrentCall(event)" title="Panggil ulang nomor antrean yang tampil sekarang">
                    <i class="bx bx-broadcast"></i> Panggil Suara
                </button>
                <button type="button" id="btn-test-audio" class="tv-btn tv-btn-ghost" onclick="testAudioVoice(event)" title="Uji speaker dan suara panggilan Bahasa Indonesia">
                    <i class="bx bx-music"></i> Tes Suara
                </button>
            </div>
            <div class="tv-clock" id="tv-digital-clock">00:00:00 WIB</div>
        </div>
    </header>

    <!-- BANNER AKTIVASI AUDIO (AUTO-HILANG SAAT SUARA AKTIF) -->
    <div id="tv-audio-banner" class="tv-audio-banner" onclick="enableAudio(true)">
        <div style="display:flex; align-items:center; gap:10px;">
            <i class="bx bxs-volume-full" style="font-size:20px; color:#FFD166;"></i>
            <span>Suara panggilan antrean belum diaktifkan oleh browser. Klik di mana saja pada layar atau tombol <strong>Aktifkan Suara</strong> untuk memulai pengumuman suara otomatis.</span>
        </div>
        <span style="font-size:12px; background:#FFD166; color:#0B132B; padding:4px 12px; border-radius:999px; font-weight:800;">Aktifkan Sekarang</span>
    </div>

    <!-- TV MAIN GRID -->
    <main class="tv-main-grid">
        <!-- Kolom Kiri: Panggilan Utama yang Sedang Berjalan -->
        <div class="tv-current-call-box" id="tv-main-call-box">
            <div class="tv-call-badge" id="tv-call-status-badge">
                <i class="bx bx-broadcast"></i> SEDANG DIPANGGIL
            </div>

            <div class="tv-number-huge" id="tv-huge-number">
                --
            </div>

            <div style="font-size:34px; font-weight:800; color:#FFFFFF; margin-bottom:6px;" id="tv-patient-name">
                Menunggu Panggilan Dokter
            </div>

            <div class="tv-doctor-box" id="tv-doctor-name">
                Klinik Gigi DENTARA
            </div>

            <div class="tv-room-box" id="tv-room-spec">
                Silakan perhatikan nomor antrean pada layar
            </div>

            <!-- Indikator Sedang Berbicara + Subtitel Pengumuman -->
            <div class="tv-speaking-pill" id="tv-speaking-pill">
                <div class="tv-sound-bars" aria-hidden="true">
                    <span></span><span></span><span></span><span></span>
                </div>
                <span id="tv-speaking-text">Memanggil antrean...</span>
            </div>

            <!-- Status Panggilan Aktif Semua Ruang Praktik -->
            <div class="tv-rooms-strip" id="tv-rooms-strip"></div>

            <!-- Maskot di Sudut Bawah -->
            <div style="position:absolute; top:18px; right:20px; opacity:0.85; pointer-events:none;">
                <?= render_mascot('happy', 84) ?>
            </div>
        </div>

        <!-- Kolom Kanan: Antrean Menunggu Berikutnya -->
        <div class="tv-waiting-list">
            <div class="tv-waiting-header" style="display:flex; align-items:center; justify-content:space-between;">
                <span><i class="bx bx-list-check" style="color:var(--primary);"></i> Antrean Berikutnya</span>
                <span id="tv-total-waiting-badge" class="tv-waiting-badge">0 Pasien</span>
            </div>

            <div class="tv-waiting-items" id="tv-waiting-container">
                <div style="text-align:center; padding:16px; color:#94A3B8;">Memuat data antrean klinik...</div>
            </div>
        </div>
    </main>

    <!-- TV FOOTER RUNNING TICKER -->
    <div class="tv-ticker-bar">
        <div class="tv-ticker-label">
            <i class="bx bx-info-circle"></i> Info DENTARA
        </div>
        <div class="tv-ticker-content" id="tv-ticker-text">
            <?= $ticker_text ?>
        </div>
    </div>

    <!-- Web Audio Chime Generator & Indonesian SpeechSynthesis Queue Engine -->
    <script>
    let audioContext = null;
    let audioEnabled = false;
    let userMuted = false;
    let initialPollDone = false;
    let currentDisplayedCall = null;
    let latestRoomsData = [];
    const lastCalledByRoom = new Map();
    const speechQueue = [];
    let isSpeaking = false;
    let speechWatchdog = null;
    let selectedIndonesianVoice = null;

    function loadIndonesianVoice() {
        if (!('speechSynthesis' in window)) return null;
        const voices = window.speechSynthesis.getVoices() || [];
        if (voices.length === 0) return null;

        selectedIndonesianVoice =
            voices.find(v => /google bahasa indonesia/i.test(v.name)) ||
            voices.find(v => /microsoft\s+(gadis|ardi)/i.test(v.name)) ||
            voices.find(v => /^id([-_]|$)/i.test(v.lang)) ||
            voices.find(v => /indones/i.test(v.name)) ||
            null;
        return selectedIndonesianVoice;
    }

    if ('speechSynthesis' in window) {
        loadIndonesianVoice();
        window.speechSynthesis.onvoiceschanged = loadIndonesianVoice;
    }

    function ensureAudioContext() {
        if (!audioContext) {
            const Ctx = window.AudioContext || window.webkitAudioContext;
            if (Ctx) audioContext = new Ctx();
        }
        if (audioContext && audioContext.state === 'suspended') {
            audioContext.resume().catch(() => {});
        }
    }

    function updateAudioUI() {
        const btn = document.getElementById('btn-audio-toggle');
        const icon = document.getElementById('icon-audio-toggle');
        const label = document.getElementById('label-audio-toggle');
        const banner = document.getElementById('tv-audio-banner');

        if (audioEnabled) {
            btn.className = 'tv-btn tv-btn-audio-on';
            icon.className = 'bx bxs-volume-full';
            label.textContent = 'Suara Aktif';
            if (banner) banner.classList.add('is-hidden');
        } else {
            btn.className = 'tv-btn tv-btn-audio-off';
            icon.className = userMuted ? 'bx bx-volume-mute' : 'bx bx-volume-full';
            label.textContent = userMuted ? 'Suara Nonaktif' : 'Aktifkan Suara';
            if (banner) banner.classList.toggle('is-hidden', userMuted);
        }
    }

    function unlockSpeechEngine() {
        if (!('speechSynthesis' in window)) return;
        try {
            window.speechSynthesis.cancel();
            window.speechSynthesis.resume();
            // Warm-up silent utterance di dalam user gesture agar Chrome mengizinkan TTS otomatis berikutnya
            const warm = new SpeechSynthesisUtterance(' ');
            warm.lang = 'id-ID';
            warm.volume = 0;
            window.speechSynthesis.speak(warm);
        } catch (_) {}
    }

    function enableAudio(announceCurrent = true) {
        ensureAudioContext();
        unlockSpeechEngine();
        audioEnabled = true;
        userMuted = false;
        updateAudioUI();

        if (announceCurrent) {
            if (currentDisplayedCall) {
                enqueueAnnouncement(currentDisplayedCall, true);
            } else {
                playDingDong();
            }
        }
    }

    function toggleAudio(e) {
        if (e) e.stopPropagation();
        if (audioEnabled) {
            audioEnabled = false;
            userMuted = true;
            speechQueue.length = 0;
            isSpeaking = false;
            clearTimeout(speechWatchdog);
            if ('speechSynthesis' in window) {
                window.speechSynthesis.cancel();
            }
            setSpeakingState(false);
            updateAudioUI();
        } else {
            enableAudio(true);
        }
    }

    function replayCurrentCall(e) {
        if (e) e.stopPropagation();
        if (!audioEnabled) {
            enableAudio(false);
        }
        if (currentDisplayedCall) {
            enqueueAnnouncement(currentDisplayedCall, true);
        } else {
            testAudioVoice();
        }
    }

    function callRoomNow(idDokter, e) {
        if (e) e.stopPropagation();
        const room = latestRoomsData.find(r => Number(r.id_dokter) === Number(idDokter));
        if (!room || !room.current) return;
        const callObj = buildCallObject(room);
        renderMainCallBox(callObj);
        if (!audioEnabled) {
            enableAudio(false);
        }
        enqueueAnnouncement(callObj, true);
    }

    function testAudioVoice(e) {
        if (e) e.stopPropagation();
        if (!audioEnabled) {
            enableAudio(false);
        }
        enqueueAnnouncement({
            kode_antrian_display: 'R1B-001',
            nama_pasien: 'Pasien Simulasi',
            nama_dokter: 'drg. Budi Santoso, Sp.KG',
            nama_ruangan: 'Ruang 1 (Konservasi)',
            isTest: true
        }, true);
    }

    // Nada Chime 3-tone lembut bergaya rumah sakit / klinik (C5 -> E5 -> G5)
    function playDingDong() {
        ensureAudioContext();
        if (!audioContext) return;
        const now = audioContext.currentTime;
        const notes = [
            { freq: 523.25, start: 0.00, dur: 0.45, vol: 0.24 }, // C5
            { freq: 659.25, start: 0.26, dur: 0.45, vol: 0.24 }, // E5
            { freq: 783.99, start: 0.52, dur: 0.85, vol: 0.26 }, // G5
        ];

        notes.forEach(n => {
            const osc = audioContext.createOscillator();
            const gain = audioContext.createGain();
            osc.type = 'sine';
            osc.frequency.setValueAtTime(n.freq, now + n.start);
            gain.gain.setValueAtTime(0.0001, now + n.start);
            gain.gain.linearRampToValueAtTime(n.vol, now + n.start + 0.02);
            gain.gain.exponentialRampToValueAtTime(0.0001, now + n.start + n.dur);
            osc.connect(gain);
            gain.connect(audioContext.destination);
            osc.start(now + n.start);
            osc.stop(now + n.start + n.dur + 0.02);
        });
    }

    function formatKodeTTS(kodeStr) {
        if (!kodeStr) return '';
        const parts = String(kodeStr).trim().split('-');
        const prefixSpaced = (parts[0] || '').split('').join(' ');
        const numInt = parts[1] ? parseInt(parts[1], 10) : NaN;
        if (!isNaN(numInt)) {
            return `${prefixSpaced}, nomor ${numInt}`;
        }
        return prefixSpaced;
    }

    function formatDokterTTS(namaDokter) {
        if (!namaDokter) return 'dokter pemeriksa';
        // Ubah "drg. Budi Santoso, Sp.KG" -> "Dokter Gigi Budi Santoso" agar lafal TTS natural
        let clean = String(namaDokter).replace(/,\s*Sp\.[^,]+/gi, '').trim();
        clean = clean.replace(/^drg\.?\s*/i, 'Dokter Gigi ');
        clean = clean.replace(/^dr\.?\s*/i, 'Dokter ');
        return clean;
    }

    function formatRuangTTS(namaRuangan) {
        if (!namaRuangan) return 'ruang pemeriksaan';
        return String(namaRuangan).replace(/[()]/g, ' ').replace(/\s+/g, ' ').trim();
    }

    function formatPasienTTS(namaPasien) {
        if (!namaPasien) return '';
        return String(namaPasien)
            .replace(/^Bpk\.?\s+/i, 'Bapak ')
            .replace(/^Tn\.?\s+/i, 'Tuan ')
            .replace(/^Ny\.?\s+/i, 'Nyonya ')
            .replace(/^Nn\.?\s+/i, 'Nona ')
            .replace(/^Sdri\.?\s+/i, 'Saudari ')
            .replace(/^Sdr\.?\s+/i, 'Saudara ')
            .replace(/^An\.?\s+/i, 'Anak ')
            .trim();
    }

    function buildAnnouncementText(callObj) {
        const spokenKode = formatKodeTTS(callObj.kode_antrian_display);
        const tujuanRuang = formatRuangTTS(callObj.nama_ruangan);
        const dokterSpoken = formatDokterTTS(callObj.nama_dokter);
        if (callObj.isTest) {
            return `Tes suara berhasil. Nomor antrean, ${spokenKode}. Silakan menuju ${tujuanRuang}, bersama ${dokterSpoken}.`;
        }
        const namaPasienClean = formatPasienTTS(callObj.nama_pasien);
        const namaPasien = namaPasienClean ? `, atas nama ${namaPasienClean}` : '';
        return `Nomor antrean, ${spokenKode}${namaPasien}. Silakan menuju ${tujuanRuang}, bersama ${dokterSpoken}.`;
    }

    function setSpeakingState(active, text = '') {
        const pill = document.getElementById('tv-speaking-pill');
        const txt = document.getElementById('tv-speaking-text');
        if (!pill || !txt) return;
        if (active) {
            txt.textContent = text;
            pill.classList.add('is-active');
        } else {
            pill.classList.remove('is-active');
        }
    }

    function enqueueAnnouncement(callObj, prioritize = false) {
        if (!audioEnabled || !callObj) return;
        if (prioritize) {
            speechQueue.length = 0;
            clearTimeout(speechWatchdog);
            if ('speechSynthesis' in window) {
                window.speechSynthesis.cancel();
            }
            isSpeaking = false;
        }
        speechQueue.push(callObj);
        processSpeechQueue();
    }

    function processSpeechQueue() {
        if (isSpeaking || speechQueue.length === 0 || !audioEnabled) return;
        const nextCall = speechQueue.shift();
        isSpeaking = true;

        const box = document.getElementById('tv-main-call-box');
        if (box) {
            box.classList.add('is-calling');
        }

        const spokenText = buildAnnouncementText(nextCall);
        setSpeakingState(true, `Memanggil ${nextCall.kode_antrian_display} • ${nextCall.nama_ruangan || 'Ruang Praktik'}`);
        playDingDong();

        const finishCurrent = () => {
            clearTimeout(speechWatchdog);
            isSpeaking = false;
            if (speechQueue.length === 0) {
                setSpeakingState(false);
                if (box) setTimeout(() => box.classList.remove('is-calling'), 3000);
            } else {
                setTimeout(processSpeechQueue, 450);
            }
        };

        if (!('speechSynthesis' in window)) {
            speechWatchdog = setTimeout(finishCurrent, 2200);
            return;
        }

        setTimeout(() => {
            if (!audioEnabled) {
                finishCurrent();
                return;
            }
            try {
                window.speechSynthesis.cancel();
                window.speechSynthesis.resume();

                const utterance = new SpeechSynthesisUtterance(spokenText);
                utterance.lang = 'id-ID';
                utterance.rate = 0.92;
                utterance.pitch = 1.0;
                utterance.volume = 1.0;

                const voice = selectedIndonesianVoice || loadIndonesianVoice();
                if (voice) utterance.voice = voice;

                // Simpan referensi global agar tidak di-GC oleh Chrome sebelum selesai berbicara
                window._dentaraActiveUtterance = utterance;
                utterance.onend = finishCurrent;
                utterance.onerror = finishCurrent;

                speechWatchdog = setTimeout(finishCurrent, 15000);
                window.speechSynthesis.speak(utterance);
            } catch (e) {
                console.warn('TTS error:', e);
                finishCurrent();
            }
        }, 1050);
    }

    // Auto-unlock audio saat klik pertama di mana saja pada layar monitor (selama user belum sengaja mute)
    document.addEventListener('click', function onFirstScreenClick() {
        if (!audioEnabled && !userMuted) {
            enableAudio(true);
        }
    });

    // Update Jam Digital Realtime
    function updateClock() {
        const now = new Date();
        const h = String(now.getHours()).padStart(2, '0');
        const m = String(now.getMinutes()).padStart(2, '0');
        const s = String(now.getSeconds()).padStart(2, '0');
        document.getElementById('tv-digital-clock').textContent = `${h}:${m}:${s} WIB`;
    }
    setInterval(updateClock, 1000);
    updateClock();

    function buildCallObject(room) {
        return {
            ...room.current,
            id_dokter: room.id_dokter,
            nama_dokter: room.nama_dokter,
            spesialisasi: room.spesialisasi,
            spesialisasi_label: room.spesialisasi_label,
            kode_ruangan: room.current.kode_ruangan || room.kode_ruangan,
            nama_ruangan: room.current.nama_ruangan || room.nama_ruangan,
            kode_antrian_display: room.current.kode_antrian_display || ('A-' + String(room.current.nomor_antrian).padStart(3, '0'))
        };
    }

    function escapeHtml(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function renderMainCallBox(activeCalling) {
        const box = document.getElementById('tv-main-call-box');
        const badgeEl = document.getElementById('tv-call-status-badge');
        const numEl = document.getElementById('tv-huge-number');
        const patEl = document.getElementById('tv-patient-name');
        const docEl = document.getElementById('tv-doctor-name');
        const specEl = document.getElementById('tv-room-spec');

        currentDisplayedCall = activeCalling || null;

        if (activeCalling) {
            if (badgeEl) {
                const isExam = activeCalling.status === 'diperiksa';
                badgeEl.innerHTML = isExam
                    ? '<i class="bx bx-clinic"></i> SEDANG DIPERIKSA'
                    : '<i class="bx bx-broadcast"></i> SEDANG DIPANGGIL';
            }
            numEl.textContent = activeCalling.kode_antrian_display;
            patEl.textContent = activeCalling.nama_pasien;
            docEl.textContent = activeCalling.nama_dokter;
            const spLabel = activeCalling.spesialisasi_label || (['Dokter Gigi', 'Umum', ''].includes(activeCalling.spesialisasi || '') ? 'Dokter Gigi' : `Spesialis ${activeCalling.spesialisasi}`);
            specEl.textContent = `${activeCalling.nama_ruangan || ('Ruang ' + spLabel)} • ${spLabel}`;
        } else {
            if (badgeEl) {
                badgeEl.innerHTML = '<i class="bx bx-broadcast"></i> MENUNGGU PANGGILAN';
            }
            numEl.textContent = '--';
            patEl.textContent = 'Menunggu Panggilan Dokter';
            docEl.textContent = 'Klinik Gigi DENTARA';
            specEl.textContent = 'Silakan perhatikan nomor antrean pada layar';
            box.classList.remove('is-calling');
        }
    }

    function renderRoomsStrip(rooms, activeCalling) {
        const strip = document.getElementById('tv-rooms-strip');
        if (!strip) return;
        if (!rooms || rooms.length === 0) {
            strip.innerHTML = '';
            return;
        }
        strip.innerHTML = rooms.map(room => {
            const cur = room.current;
            const isMain = activeCalling && cur && Number(activeCalling.id_antrian) === Number(cur.id_antrian);
            const kodeDisp = cur ? (cur.kode_antrian_display || '-') : '--';
            const patName = cur ? cur.nama_pasien : 'Belum ada panggilan';
            const btnHtml = cur
                ? `<button type="button" class="tv-room-call-btn" onclick="callRoomNow(${Number(room.id_dokter)}, event)" title="Panggil suara ${escapeHtml(kodeDisp)}"><i class="bx bx-volume-full"></i></button>`
                : '';
            return `
                <div class="tv-room-mini ${isMain ? 'is-highlighted' : ''}">
                    <div style="min-width:0;">
                        <div class="tv-room-mini-name">${escapeHtml(room.nama_ruangan || 'Ruang Praktik')}</div>
                        <div class="tv-room-mini-code">${escapeHtml(kodeDisp)}</div>
                        <div class="tv-room-mini-pat">${escapeHtml(patName)}</div>
                    </div>
                    ${btnHtml}
                </div>
            `;
        }).join('');
    }

    // Polling Antrean ke Endpoint JSON
    async function pollTvQueue(forcedIdAntrian = null) {
        try {
            const res = await fetch('<?= base_url('api/antrian_status.php') ?>', { cache: 'no-store' });
            const json = await res.json();
            if (!json.status) return;

            latestRoomsData = json.data || [];
            let activeCalling = null;
            let forcedCallObj = null;
            let allWaiting = [];
            const newlyCalled = [];

            latestRoomsData.forEach(room => {
                if (room.current) {
                    const callObj = buildCallObject(room);
                    const isForced = forcedIdAntrian && Number(callObj.id_antrian) === Number(forcedIdAntrian);
                    if (isForced) {
                        forcedCallObj = callObj;
                    }

                    // Prioritaskan status 'dipanggil' di atas 'diperiksa', lalu waktu_panggil terbaru
                    if (!activeCalling) {
                        activeCalling = callObj;
                    } else {
                        const curRank = callObj.status === 'dipanggil' ? 2 : 1;
                        const actRank = activeCalling.status === 'dipanggil' ? 2 : 1;
                        if (curRank > actRank || (curRank === actRank && (callObj.waktu_panggil || '') > (activeCalling.waktu_panggil || ''))) {
                            activeCalling = callObj;
                        }
                    }

                    // Deteksi panggilan baru / panggil ulang pada setiap ruangan secara independen
                    if (callObj.status === 'dipanggil') {
                        const roomKey = `${callObj.id_antrian}_${callObj.waktu_panggil || ''}`;
                        const prevKey = lastCalledByRoom.get(room.id_dokter);
                        if (prevKey !== roomKey || isForced) {
                            lastCalledByRoom.set(room.id_dokter, roomKey);
                            if (initialPollDone || isForced) {
                                newlyCalled.push(callObj);
                            }
                        }
                    }
                }
                if (room.waiting && room.waiting.length > 0) {
                    room.waiting.forEach(w => {
                        allWaiting.push({
                            ...w,
                            nama_dokter: room.nama_dokter,
                            nama_ruangan: w.nama_ruangan || room.nama_ruangan,
                            kode_antrian_display: w.kode_antrian_display || ('A-' + String(w.nomor_antrian).padStart(3, '0'))
                        });
                    });
                }
            });

            if (forcedCallObj) {
                activeCalling = forcedCallObj;
            }

            // Urutkan antrean menunggu berdasarkan prioritas DESC
            allWaiting.sort((a, b) => b.prioritas - a.prioritas || a.nomor_antrian - b.nomor_antrian);

            // 1. Update Layar Panggilan Utama & Strip Semua Ruang
            renderMainCallBox(activeCalling);
            renderRoomsStrip(latestRoomsData, activeCalling);

            // 2. Umumkan semua panggilan baru secara berurutan jika suara aktif
            if (newlyCalled.length > 0) {
                const box = document.getElementById('tv-main-call-box');
                box.classList.add('is-calling');
                setTimeout(() => { if (!isSpeaking) box.classList.remove('is-calling'); }, 12000);

                if (audioEnabled) {
                    newlyCalled.forEach(c => enqueueAnnouncement(c, false));
                }
            }

            initialPollDone = true;

            // 3. Update Daftar Menunggu
            const waitContainer = document.getElementById('tv-waiting-container');
            document.getElementById('tv-total-waiting-badge').textContent = `${allWaiting.length} Pasien`;

            if (allWaiting.length === 0) {
                waitContainer.innerHTML = '<div style="text-align:center; padding:16px; color:#94A3B8;">Tidak ada antrean menunggu saat ini.</div>';
            } else {
                let html = '';
                allWaiting.slice(0, 6).forEach(w => {
                    const prioText = w.prioritas == 2 ? '<span style="color:#EF4444;">(Darurat)</span>' : (w.prioritas == 1 ? '<span style="color:#F59E0B;">(Prioritas)</span>' : '');
                    html += `
                        <div class="tv-waiting-row">
                            <span class="tv-waiting-number">${escapeHtml(w.kode_antrian_display)}</span>
                            <span style="flex:1; margin-left:16px; font-size:18px;">${escapeHtml(w.nama_pasien)} ${prioText}</span>
                            <div style="text-align:right;">
                                <div style="font-size:14px; color:#64DDBB; font-weight:700;">${escapeHtml(w.nama_dokter)}</div>
                                <div style="font-size:12px; color:#94A3B8;">${escapeHtml(w.nama_ruangan || '-')}</div>
                            </div>
                        </div>
                    `;
                });
                waitContainer.innerHTML = html;
            }

        } catch (err) {
            console.error('TV poll error:', err);
        }
    }

    // Sinkronisasi instan lintas-tab saat Dokter / Resepsionis menekan tombol Panggil
    let lastHandledPingTs = 0;
    function handleCrossTabPing(rawPayload) {
        let payload = rawPayload;
        if (typeof rawPayload === 'string') {
            try { payload = JSON.parse(rawPayload); } catch (_) { payload = { ts: Number(rawPayload) || Date.now() }; }
        }
        const ts = Number(payload && payload.ts ? payload.ts : Date.now());
        if (ts && ts === lastHandledPingTs) return;
        lastHandledPingTs = ts;
        const forcedId = payload && payload.id_antrian ? Number(payload.id_antrian) : null;
        pollTvQueue(forcedId);
    }

    if ('BroadcastChannel' in window) {
        const tvChannel = new BroadcastChannel('dentara_tv_call');
        tvChannel.onmessage = (ev) => handleCrossTabPing(ev.data);
    }
    window.addEventListener('storage', (e) => {
        if (e.key === 'dentara_tv_call_ping' && e.newValue) {
            handleCrossTabPing(e.newValue);
        }
    });

    document.addEventListener('DOMContentLoaded', function() {
        updateAudioUI();
        pollTvQueue();
        setInterval(pollTvQueue, 3000); // Polling cepat setiap 3 detik
    });
    </script>
</body>
</html>

