<?php
// public/pm/inventory/_warehouse_bar.php — แถบบริบทคลังวัสดุ (Sticky Warehouse Context Bar)
// ใช้ร่วมกันทุกหน้าใน public/pm/inventory/*.php เพื่อสลับและแสดงกฎประจำคลังที่กำลังปฏิบัติงาน
// กฎเหล็ก: ห้ามมีอักขระ Emoji เด็ดขาด ใช้เฉพาะ Font Awesome Icons และคลาส FL-CLAIM (kit.css)

if (basename((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === '_warehouse_bar.php') {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/../../../src/modules/inventory/warehouses.php';

if (!function_exists('whEsc')) {
    function whEsc(?string $s): string
    {
        return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('resolveDefaultWarehouseId')) {
    function resolveDefaultWarehouseId(?int $userId = null): int
    {
        return defaultWarehouseIdForUser($userId);
    }
}

if (!function_exists('whToneClass')) {
    function whToneClass(?string $tone): string
    {
        $map = [
            'brand'   => 'fl-tone-brand',
            'aqua'    => 'fl-tone-brand',
            'ok'      => 'fl-tone-ok',
            'emerald' => 'fl-tone-ok',
            'green'   => 'fl-tone-ok',
            'info'    => 'fl-tone-info',
            'ocean'   => 'fl-tone-info',
            'blue'    => 'fl-tone-info',
            'violet'  => 'fl-tone-brand',
            'warn'    => 'fl-tone-warn',
            'amber'   => 'fl-tone-warn',
            'bad'     => 'fl-tone-bad',
            'danger'  => 'fl-tone-bad',
            'rose'    => 'fl-tone-bad',
            'neutral' => 'fl-tone-neutral',
            'slate'   => 'fl-tone-neutral',
        ];
        $key = strtolower(trim((string)$tone));
        return $map[$key] ?? 'fl-tone-brand';
    }
}

if (!function_exists('whKindLabel')) {
    function whKindLabel(?string $kind): string
    {
        $map = [
            'main' => 'คลังใหญ่',
            'sub'  => 'คลังย่อยภายใน รพ.',
            'pcu'  => 'รพ.สต. เครือข่าย',
        ];
        return $map[(string)$kind] ?? 'คลังวัสดุ';
    }
}

if (!function_exists('whProfileLabel')) {
    function whProfileLabel(?string $profile): string
    {
        $map = [
            'general'        => 'พัสดุทั่วไป',
            'pharmacy'       => 'คลังยา (GSP / FEFO)',
            'lab'            => 'คลัง Lab (ISO 15189)',
            'medical_supply' => 'เวชภัณฑ์มิใช่ยา / จ่ายกลาง',
            'dental'         => 'วัสดุทันตกรรม',
            'computer'       => 'คอมพิวเตอร์และ IT',
            'maintenance'    => 'ช่างและซ่อมบำรุง',
        ];
        return $map[(string)$profile] ?? (string)$profile;
    }
}

// ---------------------------------------------------------------------------
// ซิงก์ ?switch_wh= (รวมถึง ?wh= / ?warehouse_id=) เข้า $_SESSION['active_warehouse_id'] ทันทีที่โหลดไฟล์นี้
// บังคับตรวจสิทธิ์แบบ Strict RBAC — อนุญาต 'all' เฉพาะผู้ใช้ Global หรือมีสิทธิ์มากกว่า 1 คลัง
// ---------------------------------------------------------------------------
(function (): void {
    $rawSwitch = $_GET['switch_wh'] ?? ($_GET['wh'] ?? ($_GET['warehouse_id'] ?? null));
    if ($rawSwitch === null || $rawSwitch === '') {
        return;
    }
    $val = trim((string)$rawSwitch);
    $uid = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
    if ($val === 'all' || $val === '0') {
        $canSelectAll = hasGlobalWarehouseAccess($uid) || count(userAllowedWarehouses($uid, 'inventory.material.view')) > 1;
        if ($canSelectAll) {
            setActiveWarehouse(0);
        }
    } elseif (ctype_digit($val) && (int)$val > 0) {
        $targetId = (int)$val;
        if (canOnWarehouse('inventory.material.view', $targetId, $uid)) {
            setActiveWarehouse($targetId);
        }
    }
})();

if (!function_exists('renderWarehouseContextBar')) {
    /**
     * เรนเดอร์แถบแสดงบริบทคลังวัสดุปัจจุบันพร้อมตัวสลับคลังและป้ายกติกาประจำคลัง
     *
     * @param array{
     *   allow_all?: bool,
     *   selected_id?: ?int,
     *   perm?: string,
     *   param_name?: string,
     *   action_url?: ?string,
     *   preserve_params?: array<string, scalar>,
     *   label?: string,
     *   show_manage_btn?: bool
     * } $opts
     */
    function renderWarehouseContextBar(array $opts = []): string
    {
        $userId        = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
        $allowAll      = !empty($opts['allow_all']);
        $perm          = (string)($opts['perm'] ?? 'inventory.material.view');
        $paramName     = (string)($opts['param_name'] ?? 'switch_wh');
        $label         = (string)($opts['label'] ?? 'คลังที่กำลังปฏิบัติงาน');
        $showManageBtn = array_key_exists('show_manage_btn', $opts) ? (bool)$opts['show_manage_btn'] : true;
        $preserve      = is_array($opts['preserve_params'] ?? null) ? $opts['preserve_params'] : [];

        $allowed      = userAllowedWarehouses($userId, $perm);
        $isGlobal     = hasGlobalWarehouseAccess($userId);
        $canSelectAll = $allowAll && ($isGlobal || count($allowed) > 1);

        if (array_key_exists('selected_id', $opts)) {
            $selectedId = $opts['selected_id'] !== null && (int)$opts['selected_id'] > 0
                ? (int)$opts['selected_id']
                : ($canSelectAll ? null : activeWarehouseId($userId));
        } else {
            $selectedId = $canSelectAll ? activeWarehouseSelection($userId, false) : activeWarehouseId($userId);
        }

        if (!$canSelectAll && ($selectedId === null || $selectedId <= 0) && !empty($allowed)) {
            $selectedId = (int)$allowed[0]['id'];
        }

        $activeWh = null;
        if ($selectedId !== null && $selectedId > 0) {
            foreach ($allowed as $w) {
                if ((int)$w['id'] === $selectedId) {
                    $activeWh = $w;
                    break;
                }
            }
            if ($activeWh === null && $isGlobal) {
                $activeWh = warehouseGet($selectedId);
            } elseif ($activeWh === null && !$canSelectAll && !empty($allowed)) {
                $activeWh   = $allowed[0];
                $selectedId = (int)$activeWh['id'];
            }
        }

        if (empty($allowed) && !$isGlobal) {
            ob_start();
            ?>
            <section class="fl-box no-print" style="border-left: 4px solid var(--warn-soft-ink);">
                <div class="px-4 py-3 flex items-center gap-3">
                    <div class="fl-tile fl-tone-warn" style="width: 40px; height: 40px; font-size: 16px;">
                        <i class="fa-solid fa-warehouse" aria-hidden="true"></i>
                    </div>
                    <div class="min-w-0">
                        <strong class="text-sm font-bold fl-t-strong block">ยังไม่ได้รับมอบสิทธิ์เข้าถึงคลังวัสดุ</strong>
                        <span class="text-xs fl-t-sub">กรุณาติดต่อผู้ดูแลระบบหรือหัวหน้าพัสดุเพื่อกำหนดสิทธิ์ประจำคลัง</span>
                    </div>
                </div>
            </section>
            <?php
            return (string)ob_get_clean();
        }

        $pageKey = function_exists('currentPageKey') ? currentPageKey() : 'pm/inventory/index.php';
        $cleanRoute = preg_replace('/\.php$/', '', $pageKey);
        $actionUrl = !empty($opts['action_url']) ? (string)$opts['action_url'] : publicUrl((string)$cleanRoute);

        $mainList = [];
        $subList  = [];
        foreach ($allowed as $w) {
            if (($w['warehouse_kind'] ?? 'main') === 'main') {
                $mainList[] = $w;
            } else {
                $subList[] = $w;
            }
        }

        $toneCls = $activeWh !== null ? whToneClass($activeWh['theme_tone'] ?? 'brand') : 'fl-tone-brand';
        $iconCls = $activeWh !== null && !empty($activeWh['icon'])
            ? (string)$activeWh['icon']
            : 'fa-solid fa-layer-group';

        ob_start();
        ?>
        <section class="fl-box no-print" style="border-left: 4px solid var(--from);">
            <div class="px-4 py-3 flex flex-col lg:flex-row lg:items-center lg:justify-between gap-3">
                <div class="flex items-start sm:items-center gap-3 min-w-0">
                    <div class="fl-tile <?php echo whEsc($toneCls); ?>" style="width: 40px; height: 40px; font-size: 16px;">
                        <i class="<?php echo whEsc($iconCls); ?>" aria-hidden="true"></i>
                    </div>
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-1.5">
                            <span class="text-xs font-semibold fl-t-sub"><?php echo whEsc($label); ?>:</span>
                            <?php if ($activeWh !== null): ?>
                                <strong class="text-sm font-bold fl-t-strong"><?php echo whEsc($activeWh['name_th']); ?></strong>
                                <span class="fl-status <?php echo whEsc($toneCls); ?> pm-num"><?php echo whEsc($activeWh['code']); ?></span>
                                <span class="fl-status fl-tone-neutral"><?php echo whEsc(whKindLabel($activeWh['warehouse_kind'] ?? 'main')); ?></span>
                            <?php else: ?>
                                <strong class="text-sm font-bold fl-t-strong">ภาพรวมทุกคลังวัสดุ</strong>
                                <span class="fl-status fl-tone-brand pm-num"><?php echo count($allowed); ?> คลังที่เข้าถึงได้</span>
                            <?php endif; ?>
                        </div>
                        <div class="flex flex-wrap items-center gap-1.5 mt-1">
                            <?php if ($activeWh !== null): ?>
                                <span class="text-xs fl-t-sub">
                                    โปรไฟล์: <strong class="fl-t"><?php echo whEsc(whProfileLabel($activeWh['profile_type'] ?? 'general')); ?></strong>
                                    <?php if (!empty($activeWh['department_name'])): ?>
                                        · หน่วยงานดูแล: <?php echo whEsc($activeWh['department_name']); ?>
                                    <?php endif; ?>
                                </span>
                                <?php if ((int)($activeWh['require_lot_no'] ?? 0) === 1): ?>
                                    <span class="fl-status fl-tone-info"><i class="fa-solid fa-barcode"></i> บังคับเลขล็อต</span>
                                <?php endif; ?>
                                <?php if ((int)($activeWh['require_expiry_date'] ?? 0) === 1): ?>
                                    <span class="fl-status fl-tone-warn"><i class="fa-solid fa-calendar-check"></i> บังคับวันหมดอายุ</span>
                                <?php endif; ?>
                                <?php if ((int)($activeWh['default_quarantine_on_receive'] ?? 0) === 1): ?>
                                    <span class="fl-status fl-tone-bad"><i class="fa-solid fa-flask-vial"></i> กักกันรอ Lot QC (ISO 15189)</span>
                                <?php endif; ?>
                                <?php if ((int)($activeWh['block_expired_issue'] ?? 0) === 1): ?>
                                    <span class="fl-status fl-tone-ok"><i class="fa-solid fa-shield-halved"></i> บล็อกจ่ายของหมดอายุ</span>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="text-xs fl-t-sub">
                                    แสดงข้อมูลรวมข้ามคลัง เลือกคลังเฉพาะเจาะจงทางด้านขวาเพื่อกรองงานประจำคลังและใช้กติกาควบคุมล็อตเฉพาะทาง
                                </span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <form method="GET" action="<?php echo whEsc($actionUrl); ?>" class="flex flex-wrap items-center gap-2 min-w-0 max-w-full w-full lg:w-auto lg:shrink-0">
                    <?php foreach ($preserve as $pk => $pv):
                        if ($pk === $paramName || $pk === 'wh' || $pk === 'warehouse_id' || $pv === '' || $pv === null) {
                            continue;
                        }
                    ?>
                        <input type="hidden" name="<?php echo whEsc((string)$pk); ?>" value="<?php echo whEsc((string)$pv); ?>">
                    <?php endforeach; ?>

                    <label for="whContextSelect" class="sr-only">สลับคลังวัสดุ</label>
                    <select id="whContextSelect" name="<?php echo whEsc($paramName); ?>" onchange="this.form.submit()" class="cc-select" style="flex: 1 1 190px; width: auto; min-width: 0; max-width: 100%;">
                        <?php if ($canSelectAll): ?>
                            <option value="all" <?php echo ($selectedId === null) ? 'selected' : ''; ?>>
                                ทุกคลังวัสดุ (ภาพรวม <?php echo count($allowed); ?> คลัง)
                            </option>
                        <?php endif; ?>
                        <?php if (!empty($mainList)): ?>
                            <optgroup label="คลังใหญ่ (Main Warehouses)">
                                <?php foreach ($mainList as $mw): ?>
                                    <option value="<?php echo (int)$mw['id']; ?>" <?php echo ($selectedId === (int)$mw['id']) ? 'selected' : ''; ?>>
                                        <?php echo whEsc($mw['code'] . ' — ' . $mw['name_th']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endif; ?>
                        <?php if (!empty($subList)): ?>
                            <optgroup label="คลังย่อย / รพ.สต. เครือข่าย">
                                <?php foreach ($subList as $sw): ?>
                                    <option value="<?php echo (int)$sw['id']; ?>" <?php echo ($selectedId === (int)$sw['id']) ? 'selected' : ''; ?>>
                                        <?php echo whEsc($sw['code'] . ' — ' . $sw['name_th']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endif; ?>
                    </select>
                    <noscript>
                        <button type="submit" class="cc-btn cc-btn-primary cc-btn-sm">สลับคลัง</button>
                    </noscript>

                    <?php if ($activeWh !== null): ?>
                        <a href="<?php echo whEsc(publicUrl('pm/inventory/warehouse.php?id=' . (int)$activeWh['id'])); ?>" class="cc-btn cc-btn-ghost cc-btn-sm" title="เปิดพื้นที่ทำงานเฉพาะคลังนี้">
                            <i class="fa-solid fa-door-open"></i> พื้นที่คลังนี้
                        </a>
                    <?php endif; ?>

                    <?php if ($showManageBtn && can('inventory.material.manage') && ($activeWh === null || canOnWarehouse('inventory.material.manage', (int)$activeWh['id'], $userId))): ?>
                        <a href="<?php echo whEsc(publicUrl('pm/inventory/warehouses.php' . ($activeWh !== null ? '?manage_wh=' . (int)$activeWh['id'] : ''))); ?>" class="cc-btn cc-btn-ghost cc-btn-sm" title="ตั้งค่าคลังวัสดุและสิทธิ์ประจำคลัง">
                            <i class="fa-solid fa-warehouse"></i> ตั้งค่าคลัง
                        </a>
                    <?php endif; ?>
                </form>
            </div>
        </section>
        <?php
        return (string)ob_get_clean();
    }
}
