<?php
$pageTitle = "สแกน QR ครุภัณฑ์";
require_once __DIR__ . '/../src/init.php';

if (!isLoggedIn()) {
    header('Location: login');
    exit;
}

include __DIR__ . '/../src/header.php';
?>

<div class="max-w-2xl mx-auto space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าหลัก', 'href' => 'index'],
        ['label' => 'สแกน QR ครุภัณฑ์'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong flex items-center gap-2">
                <i class="fa-solid fa-qrcode fl-t-brand text-base"></i>
                สแกน QR Code ครุภัณฑ์
            </h2>
            <p class="text-sm fl-t-sub mt-0.5">เปิดกล้องและส่อง QR บนสติกเกอร์ครุภัณฑ์เพื่อแจ้งซ่อม</p>
        </div>
        <div class="fl-segmented self-start sm:self-auto" role="tablist" aria-label="วิธีค้นหาครุภัณฑ์">
            <a href="scan">
                <i class="fa-solid fa-barcode text-xs"></i> พิมพ์รหัส
            </a>
            <a href="scan_qr" class="fl-on" aria-current="page">
                <i class="fa-solid fa-qrcode text-xs"></i> สแกน QR
            </a>
        </div>
    </div>

    <!-- Warning: HTTPS required -->
    <div id="https-warning" class="hidden fl-toned fl-tone-warn rounded-2xl p-4" role="alert">
        <div class="flex items-start gap-3">
            <i class="fa-solid fa-triangle-exclamation mt-0.5"></i>
            <div class="text-sm">
                <p class="font-semibold">เบราว์เซอร์ไม่อนุญาตให้ใช้กล้อง</p>
                <p class="text-xs mt-1">ต้องเป็น <b>HTTPS</b> เท่านั้น (หรือ localhost) — หากใช้บน HTTP ภายนอก เบราว์เซอร์จะปิดสิทธิ์เข้าถึงกล้อง</p>
                <a href="scan" class="cc-btn cc-btn-primary cc-btn-sm mt-3">
                    <i class="fa-solid fa-barcode text-xs"></i> ใช้วิธีพิมพ์เลขครุภัณฑ์แทน
                </a>
            </div>
        </div>
    </div>

    <div class="fl-box">
        <!-- Reader area -->
        <div id="reader" style="min-height: 320px; background: #000;"></div>

        <!-- Status -->
        <div id="scan-status" class="px-5 py-3.5 border-t fl-bd" aria-live="polite">
            <div id="status-idle" class="flex items-center gap-2.5 fl-t-sub text-sm">
                <i class="fa-solid fa-camera"></i>
                <span>กดปุ่ม "เริ่มสแกน" เพื่อเปิดกล้อง</span>
            </div>
            <div id="status-scanning" class="hidden items-center gap-2.5 fl-t-brand text-sm font-medium">
                <i class="fa-solid fa-circle-notch fa-spin"></i>
                <span>กำลังค้นหา QR Code...</span>
            </div>
            <div id="status-found" class="hidden items-center gap-2.5 text-sm font-medium" style="color: var(--ok-soft-ink);">
                <i class="fa-solid fa-circle-check"></i>
                <span>พบ QR แล้ว — กำลังเปิดหน้าแจ้งซ่อม...</span>
            </div>
            <div id="status-error" class="hidden items-start gap-2.5 text-sm font-medium" style="color: var(--danger-soft-ink);">
                <i class="fa-solid fa-circle-exclamation mt-0.5"></i>
                <span id="error-msg"></span>
            </div>
        </div>

        <!-- Controls -->
        <div class="px-5 py-4 border-t fl-bd fl-bg-sunken flex flex-wrap gap-2 justify-center">
            <button type="button" id="btn-start" class="cc-btn cc-btn-primary">
                <i class="fa-solid fa-play text-xs"></i> เริ่มสแกน
            </button>
            <button type="button" id="btn-stop" class="hidden cc-btn cc-btn-danger">
                <i class="fa-solid fa-stop text-xs"></i> หยุด
            </button>
            <button type="button" id="btn-switch" class="hidden cc-btn cc-btn-ghost">
                <i class="fa-solid fa-camera-rotate text-xs"></i> สลับกล้อง
            </button>
        </div>
    </div>
</div>

<script src="assets/js/html5-qrcode.min.js?v=<?php echo file_exists(__DIR__ . '/assets/js/html5-qrcode.min.js') ? filemtime(__DIR__ . '/assets/js/html5-qrcode.min.js') : '1'; ?>"></script>
<script>
(function() {
    const isSecure = window.isSecureContext;
    const btnStart = document.getElementById('btn-start');
    const btnStop  = document.getElementById('btn-stop');
    const btnSwitch = document.getElementById('btn-switch');
    const errorMsg = document.getElementById('error-msg');

    if (!isSecure) {
        document.getElementById('https-warning')?.classList.remove('hidden');
        if (btnStart) {
            btnStart.disabled = true;
            btnStart.title = 'ต้องใช้ HTTPS เพื่อเปิดกล้อง';
        }
    }

    const setStatus = (key) => {
        ['idle','scanning','found','error'].forEach(k => {
            const el = document.getElementById('status-' + k);
            if (el) {
                el.classList.toggle('hidden', k !== key);
                el.classList.toggle('flex', k === key);
            }
        });
    };

    const showError = (msg) => {
        errorMsg.textContent = msg;
        setStatus('error');
    };

    let html5Qr = null;
    let cameras = [];
    let currentCamIdx = 0;

    async function start() {
        try {
            setStatus('scanning');
            btnStart.classList.add('hidden');
            btnStop.classList.remove('hidden');

            if (!cameras.length) {
                cameras = await Html5Qrcode.getCameras();
                if (!cameras.length) throw new Error('ไม่พบกล้องบนอุปกรณ์นี้');
            }
            if (cameras.length > 1) btnSwitch.classList.remove('hidden');

            const camId = cameras[currentCamIdx % cameras.length].id;
            html5Qr = new Html5Qrcode('reader');
            await html5Qr.start(
                camId,
                { fps: 10, qrbox: { width: 250, height: 250 } },
                onScanSuccess,
                () => {}
            );
        } catch (e) {
            console.error(e);
            const msg = !isSecure
                ? 'ต้องใช้ HTTPS เท่านั้น — browser ปิดสิทธิ์กล้องบน HTTP'
                : (e.message || 'เปิดกล้องไม่ได้ — ตรวจสอบสิทธิ์การเข้าถึงกล้อง');
            showError(msg);
            btnStart.classList.remove('hidden');
            btnStop.classList.add('hidden');
        }
    }

    async function stop(keepStatus = false) {
        try {
            if (html5Qr) {
                await html5Qr.stop();
                await html5Qr.clear();
                html5Qr = null;
            }
        } catch (e) { /* ignore */ }
        btnStart.classList.remove('hidden');
        btnStop.classList.add('hidden');
        if (!keepStatus) setStatus('idle');
    }

    async function onScanSuccess(decodedText) {
        setStatus('found');
        await stop(true);

        let target = decodedText.trim();
        if (/^https?:\/\//i.test(target)) {
            try {
                const parsed = new URL(target);
                if (parsed.origin === window.location.origin) {
                    target = parsed.pathname + parsed.search;
                } else {
                    showError('QR นี้ไม่ใช่ของระบบนี้: ' + parsed.origin);
                    setTimeout(() => { setStatus('idle'); btnStart.classList.remove('hidden'); }, 3000);
                    return;
                }
            } catch (e) {
                showError('QR ไม่รู้จัก: ' + decodedText);
                setTimeout(() => { setStatus('idle'); btnStart.classList.remove('hidden'); }, 3000);
                return;
            }
        } else if (/^[A-Za-z0-9ก-๙\-._\/]{2,60}$/i.test(target)) {
            // plain asset_code → ส่งไปที่ scan?code=... เพื่อตรวจสิทธิ์แผนก/สถานะแล้วเปิดหน้าแจ้งซ่อม
            target = 'scan?code=' + encodeURIComponent(target);
        } else {
            showError('QR ไม่รู้จัก: ' + decodedText);
            setTimeout(() => { setStatus('idle'); btnStart.classList.remove('hidden'); }, 3000);
            return;
        }

        if (
            !/\/repair(\.php)?\?(asset_id=\d+|code=[^&]+)/.test(target)
            && !/^repair\?(asset_id=\d+|code=[^&]+)/.test(target)
            && !/^scan\?code=[^&]+$/.test(target)
        ) {
            showError('QR ไม่ใช่ของครุภัณฑ์: ' + decodedText);
            setTimeout(() => { setStatus('idle'); btnStart.classList.remove('hidden'); }, 3000);
            return;
        }

        window.location.href = target;
    }

    btnStart.addEventListener('click', start);
    btnStop.addEventListener('click', () => stop(false));
    btnSwitch.addEventListener('click', async () => {
        currentCamIdx++;
        await stop(false);
        await start();
    });

    window.addEventListener('beforeunload', () => stop(true));
})();
</script>

<?php include __DIR__ . '/../src/footer.php'; ?>
