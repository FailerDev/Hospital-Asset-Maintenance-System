<?php
// =============================================================================
// public/scan_qr.php — สแกนกล้อง QR Code สากล (รองรับทั้งครุภัณฑ์ทุก URL และป้าย QR จุดติดตั้งอาคาร)
// กฎเหล็ก: 0 Unicode Emojis — ใช้เฉพาะ Font Awesome Icons และ FL-CLAIM Semantic Tokens
// =============================================================================
$pageTitle = 'สแกน QR ครุภัณฑ์และจุดติดตั้งอาคาร';
require_once __DIR__ . '/../src/init.php';

if (!isLoggedIn()) {
    header('Location: login');
    exit;
}

include __DIR__ . '/../src/header.php';
?>

<div class="pm-th max-w-2xl mx-auto space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าหลัก', 'href' => 'index'],
        ['label' => 'สแกน QR ครุภัณฑ์และอาคาร'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong flex items-center gap-2">
                <i class="fa-solid fa-qrcode fl-t-brand text-base"></i>
                สแกน QR ครุภัณฑ์ หรือจุดติดตั้งอาคาร
            </h2>
            <p class="text-sm fl-t-sub mt-0.5">ส่องกล้องไปยังสติกเกอร์ QR บนตัวเครื่องมือหรือป้ายหน้าห้อง/อาคาร เพื่อดูข้อมูลประกัน สอบเทียบ หรือแจ้งซ่อมทันที</p>
        </div>
        <div class="fl-segmented self-start sm:self-auto" role="tablist" aria-label="วิธีค้นหา">
            <a href="scan">
                <i class="fa-solid fa-barcode text-xs"></i> พิมพ์/ยิงรหัส
            </a>
            <a href="scan_qr" class="fl-on" aria-current="page">
                <i class="fa-solid fa-qrcode text-xs"></i> สแกนกล้อง QR
            </a>
        </div>
    </div>

    <div id="https-warning" class="hidden fl-toned fl-tone-warn rounded-2xl p-4" role="alert">
        <div class="flex items-start gap-3">
            <i class="fa-solid fa-triangle-exclamation mt-0.5"></i>
            <div class="text-sm">
                <p class="font-semibold">เบราว์เซอร์ไม่อนุญาตให้เปิดกล้องบน HTTP ภายนอก</p>
                <p class="text-xs mt-1">ต้องใช้งานผ่าน <b>HTTPS</b> หรือ <b>localhost</b> เท่านั้น กรุณาใช้วิธีพิมพ์รหัสหรือปืนยิงบาร์โค้ดแทน</p>
                <a href="scan" class="cc-btn cc-btn-primary cc-btn-sm mt-3">
                    <i class="fa-solid fa-barcode text-xs"></i> พิมพ์เลขครุภัณฑ์ / รหัสจุดอาคาร
                </a>
            </div>
        </div>
    </div>

    <div class="fl-box">
        <div class="fl-box-head">
            <span class="text-xs font-semibold fl-t-strong">ปลายทางหลังสแกนสำเร็จ</span>
            <div class="fl-segmented" id="qrModeToggle">
                <button type="button" data-mode="inspect" class="fl-on text-xs">ตรวจสถานะ/ประกันก่อน</button>
                <button type="button" data-mode="repair" class="text-xs">เข้าหน้าแจ้งซ่อมทันที</button>
            </div>
        </div>

        <div id="reader" style="min-height: 320px; background: #000;"></div>

        <div id="scan-status" class="px-5 py-3.5 border-t fl-bd" aria-live="polite">
            <div id="status-idle" class="flex items-center gap-2.5 fl-t-sub text-sm">
                <i class="fa-solid fa-camera"></i>
                <span>กดปุ่ม "เริ่มสแกน" เพื่อเปิดกล้องส่อง QR Code</span>
            </div>
            <div id="status-scanning" class="hidden items-center gap-2.5 fl-t-brand text-sm font-medium">
                <i class="fa-solid fa-circle-notch fa-spin"></i>
                <span>กำลังส่องค้นหา QR Code ครุภัณฑ์หรือจุดติดตั้งอาคาร...</span>
            </div>
            <div id="status-found" class="hidden items-center gap-2.5 text-sm font-medium" style="color: var(--ok-soft-ink);">
                <i class="fa-solid fa-circle-check"></i>
                <span>อ่าน QR สำเร็จ — กำลังพาไปยังรายการที่สแกน...</span>
            </div>
            <div id="status-error" class="hidden items-start gap-2.5 text-sm font-medium" style="color: var(--danger-soft-ink);">
                <i class="fa-solid fa-circle-exclamation mt-0.5"></i>
                <span id="error-msg"></span>
            </div>
        </div>

        <div class="px-5 py-4 border-t fl-bd fl-bg-sunken flex flex-wrap gap-2 justify-center">
            <button type="button" id="btn-start" class="cc-btn cc-btn-primary">
                <i class="fa-solid fa-play text-xs"></i> เริ่มสแกนกล้อง
            </button>
            <button type="button" id="btn-stop" class="hidden cc-btn cc-btn-danger">
                <i class="fa-solid fa-stop text-xs"></i> หยุดกล้อง
            </button>
            <button type="button" id="btn-switch" class="hidden cc-btn cc-btn-ghost">
                <i class="fa-solid fa-camera-rotate text-xs"></i> สลับกล้องหน้า/หลัง
            </button>
        </div>
    </div>
</div>

<script src="assets/js/html5-qrcode.min.js?v=<?php echo file_exists(__DIR__ . '/assets/js/html5-qrcode.min.js') ? filemtime(__DIR__ . '/assets/js/html5-qrcode.min.js') : '1'; ?>"></script>
<script>
(function() {
    var isSecure = window.isSecureContext;
    var btnStart = document.getElementById('btn-start');
    var btnStop  = document.getElementById('btn-stop');
    var btnSwitch = document.getElementById('btn-switch');
    var errorMsg = document.getElementById('error-msg');
    var scanMode = 'inspect';

    document.querySelectorAll('#qrModeToggle button').forEach(function(b) {
        b.addEventListener('click', function() {
            document.querySelectorAll('#qrModeToggle button').forEach(function(x) { x.classList.remove('fl-on'); });
            b.classList.add('fl-on');
            scanMode = b.getAttribute('data-mode') || 'inspect';
        });
    });

    if (!isSecure) {
        var warnEl = document.getElementById('https-warning');
        if (warnEl) warnEl.classList.remove('hidden');
        if (btnStart) {
            btnStart.disabled = true;
            btnStart.title = 'ต้องใช้ HTTPS เพื่อเปิดกล้อง';
        }
    }

    function setStatus(key) {
        ['idle', 'scanning', 'found', 'error'].forEach(function(k) {
            var el = document.getElementById('status-' + k);
            if (el) {
                el.classList.toggle('hidden', k !== key);
                el.classList.toggle('flex', k === key);
            }
        });
    }

    function showError(msg) {
        errorMsg.textContent = msg;
        setStatus('error');
    }

    var html5Qr = null;
    var cameras = [];
    var currentCamIdx = 0;

    async function start() {
        if (!isSecure) return;
        try {
            setStatus('scanning');
            btnStart.classList.add('hidden');
            btnStop.classList.remove('hidden');

            html5Qr = new Html5Qrcode('reader');
            if (!cameras.length) {
                try {
                    cameras = await Html5Qrcode.getCameras();
                } catch (camErr) {
                    cameras = [];
                }
            }
            if (cameras.length > 1) btnSwitch.classList.remove('hidden');

            var camConfig = cameras.length > 0
                ? cameras[currentCamIdx % cameras.length].id
                : { facingMode: 'environment' };

            await html5Qr.start(
                camConfig,
                { fps: 10, qrbox: { width: 250, height: 250 } },
                onScanSuccess,
                function() {}
            );
        } catch (e) {
            var msg = !isSecure
                ? 'ต้องใช้ HTTPS เท่านั้น เบราว์เซอร์ปิดสิทธิ์กล้องบน HTTP'
                : (e && e.message ? e.message : 'เปิดกล้องไม่ได้ กรุณาอนุญาตสิทธิ์การใช้กล้องบนเบราว์เซอร์');
            showError(msg);
            btnStart.classList.remove('hidden');
            btnStop.classList.add('hidden');
        }
    }

    async function stop(keepStatus) {
        try {
            if (html5Qr) {
                await html5Qr.stop();
                await html5Qr.clear();
                html5Qr = null;
            }
        } catch (e) {}
        btnStart.classList.remove('hidden');
        btnStop.classList.add('hidden');
        if (!keepStatus) setStatus('idle');
    }

    function resolveScannedTextToUrl(raw) {
        var txt = String(raw || '').trim();
        if (!txt) return null;
        var goParam = scanMode === 'repair' ? '&go=repair' : '';

        if (/^https?:\/\//i.test(txt)) {
            try {
                var u = new URL(txt);
                var aid = u.searchParams.get('asset_id');
                var loc = u.searchParams.get('loc_token') || u.searchParams.get('loc') || u.searchParams.get('location_code');
                var code = u.searchParams.get('code');
                if (aid && /^\d+$/.test(aid)) {
                    return scanMode === 'repair'
                        ? ('repair?asset_id=' + encodeURIComponent(aid))
                        : ('scan?asset_id=' + encodeURIComponent(aid));
                }
                if (loc) {
                    return scanMode === 'repair'
                        ? ('repair?mode=facility&loc_token=' + encodeURIComponent(loc))
                        : ('scan?loc_token=' + encodeURIComponent(loc));
                }
                if (code) {
                    return 'scan?code=' + encodeURIComponent(code) + goParam;
                }
            } catch (err) {
                return null;
            }
        }

        if (/^[A-Za-z0-9ก-๙\-._\/]{2,80}$/i.test(txt)) {
            return 'scan?code=' + encodeURIComponent(txt) + goParam;
        }
        return null;
    }

    async function onScanSuccess(decodedText) {
        var dest = resolveScannedTextToUrl(decodedText);
        if (!dest) {
            showError('รูปแบบ QR ไม่ใช่รหัสครุภัณฑ์หรือจุดติดตั้งอาคารของระบบนี้');
            return;
        }
        setStatus('found');
        await stop(true);
        window.location.href = dest;
    }

    btnStart.addEventListener('click', start);
    btnStop.addEventListener('click', function() { stop(false); });
    btnSwitch.addEventListener('click', async function() {
        currentCamIdx++;
        await stop(false);
        await start();
    });

    if (isSecure) {
        setTimeout(start, 150);
    }
    window.addEventListener('beforeunload', function() { stop(true); });
})();
</script>

<?php include __DIR__ . '/../src/footer.php'; ?>
