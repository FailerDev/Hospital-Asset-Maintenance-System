<?php
// src/modules/shared/nav.php — เมนูฝั่งซ้ายที่ขับด้วยตาราง nav_items (A07 Task 2)
//
// แทนที่รายการ navItem() ที่ hardcode ไว้ใน src/header.php ทีละหน้า ด้วยตารางที่แก้ไขได้
// โดยแอดมิน — จำเป็นก่อนที่ระบบพัสดุจะเพิ่มอีกราวสามสิบหน้าใน 6 เฟสถัดไป
//
// หมายเหตุ: ไฟล์นี้ยังไม่ถูกเรียกจาก src/header.php (นั่นคือ Task 4 ที่จะทำแยกทีหลัง)
// ที่นี่แค่สร้างและทดสอบ renderNav() แบบเดี่ยว ๆ ให้พร้อมใช้งาน
//
// ต้องมีตัวแปร $pdo อยู่แล้ว (มาจาก src/db_config.php) และต้องโหลด
// src/modules/shared/permission.php มาก่อน เพราะใช้ can() ในการกรองสิทธิ์

/**
 * อ่านตาราง nav_items ทั้งตารางครั้งเดียว แล้วประกอบเป็นต้นไม้เมนูในหน่วยความจำ
 * กรองรายการที่ is_active = 0 และรายการที่ผู้ใช้ไม่มีสิทธิ์ (permission_code) ออก
 *
 * กลุ่มหัวข้อ (แถวที่ url และ permission_code เป็น NULL ทั้งคู่) ที่ไม่เหลือลูกเลย
 * หลังกรอง จะถูกตัดออกด้วย — ไม่แสดงหัวข้อกลุ่มว่างเปล่า เพราะเป็นทั้งบั๊กเชิง UX
 * และการรั่วไหลข้อมูลว่ามีโมดูลอะไรอยู่ให้ผู้ไม่มีสิทธิ์เห็น
 *
 * ประกอบต้นไม้ด้วยการจัดกลุ่มแถวตาม parent_id ในหน่วยความจำ (ไม่ query ซ้ำต่อโหนด)
 *
 * @return array<int,array> รายการระดับบนสุด แต่ละแถวมี key 'children' เพิ่มเข้ามา
 */
function navTree(?int $userId = null): array
{
    global $pdo;

    if (!isset($pdo) || !($pdo instanceof PDO)) {
        return [];
    }

    try {
        $rows = $pdo->query(
            "SELECT id, parent_id, module, label_th, icon, url, permission_code, sort_order, is_active
             FROM nav_items
             ORDER BY sort_order, id"
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('navTree failed: ' . $e->getMessage());
        return [];
    }

    // จัดกลุ่มแถวตาม parent_id (0 แทน NULL/ระดับบนสุด) เพื่อประกอบต้นไม้แบบ O(n) เดียว
    $childrenOf = [];
    foreach ($rows as $r) {
        $pid = $r['parent_id'] !== null ? (int)$r['parent_id'] : 0;
        $childrenOf[$pid][] = $r;
    }

    $build = function (int $parentId) use (&$build, $childrenOf, $userId): array {
        $out = [];
        foreach ($childrenOf[$parentId] ?? [] as $node) {
            if ((int)$node['is_active'] !== 1) {
                continue; // ข้อกำหนดที่ 3: is_active = 0 ตัดออกเสมอ ไม่ว่าสิทธิ์จะเป็นอย่างไร
            }

            $code = $node['permission_code'];
            if ($code !== null && $code !== '' && !can($code, $userId)) {
                continue; // ข้อกำหนดที่ 2: มี permission_code (รองรับ permA|permB แบบ OR ผ่าน can()) แต่ผู้ใช้ไม่มีสิทธิ์นั้น
            }

            $node['children'] = $build((int)$node['id']);

            // กลุ่มหัวข้อ = url และ permission_code เป็น NULL ทั้งคู่ (ตามข้อตกลงของ seed)
            $isGroup = ($node['url'] === null && $node['permission_code'] === null);
            if ($isGroup && empty($node['children'])) {
                continue; // ข้อกำหนดที่ 4: กลุ่มที่ไม่มีลูกเหลือ ต้องถูกตัดออกด้วย
            }

            $out[] = $node;
        }
        return $out;
    };

    return $build(0);
}

/**
 * เรนเดอร์เมนูจาก navTree() เป็น HTML — คืนสตริง ไม่ echo ออกไปเลย เพื่อให้ทดสอบได้
 * (ข้อกำหนดที่ 5) และให้ผู้เรียก (src/header.php ในอนาคต) เลือกวางตำแหน่งเองได้
 *
 * @param string $currentKey ผลจาก currentPageKey() — ใช้เทียบกับคอลัมน์ url เพื่อไฮไลต์
 */
function renderNav(?int $userId = null, string $currentKey = ''): string
{
    return _renderNavNodes(navTree($userId), $currentKey, 0);
}

/**
 * true ถ้าโหนดนี้เอง หรือลูกหลานระดับใดก็ตาม มี url ตรงกับหน้าปัจจุบัน — ใช้ตัดสินใจว่ากลุ่มไหน
 * ควรเปิด (ขยาย) ไว้ให้ตั้งแต่โหลดหน้าแรก แทนที่จะบังคับผู้ใช้กดขยายเองทุกครั้งที่อยู่ในหน้าลูกของ
 * กลุ่มนั้นอยู่แล้ว (ดูคอมเมนต์หัว _renderNavNodes() ว่าทำไมต้องกรองสิทธิ์ก่อนเช็คจุดนี้)
 */
function _navNodeContainsActive(array $node, string $currentKey): bool
{
    if ($currentKey === '') {
        return false;
    }
    if ($node['url'] !== null && (string)$node['url'] === $currentKey) {
        return true;
    }
    foreach ($node['children'] ?? [] as $child) {
        if (_navNodeContainsActive($child, $currentKey)) {
            return true;
        }
    }
    return false;
}

/**
 * เรนเดอร์ nav_items แบบ recursive — แยกจาก renderNav() เพื่อให้เรียกซ้ำกับลูกได้
 *
 * ข้อกำหนดที่ 6: escape ทุกค่าที่มาจากฐานข้อมูลด้วย htmlspecialchars() รวม label_th,
 * icon และ url เพราะเมนูทั้งหมดมาจากตารางที่แอดมินแก้ไขได้ — ถ้าไม่ escape ค่า icon
 * (ซึ่งถูกใส่ลง attribute class ตรง ๆ) จะเป็นช่องฉีด HTML ทันที
 *
 * ข้อกำหนดที่ 8: ห้ามใช้ emoji — ไอคอนมาจากคอลัมน์ icon ซึ่งเก็บ class ของ Font Awesome
 * เท่านั้น ฟังก์ชันนี้ไม่เพิ่มอักขระอื่นใดเข้าไปเอง
 *
 * ทุกกลุ่ม (รวมกลุ่มซ้อนกลุ่ม) เรนเดอร์เป็นปุ่มขยาย/หุบได้ (.pm-nav-toggle) — ปิดไว้เป็นค่าเริ่มต้น
 * ยกเว้นกลุ่มที่มีหน้าปัจจุบันซ้อนอยู่ข้างในจะเปิดไว้ให้เลย (ดู pm-nav-open + JS ใน header.php)
 *
 * $depth ใช้แค่แปะ class .pm-nav-top ให้กลุ่มระดับบนสุด (depth 0) เพื่อให้ CSS ใน header.php
 * ทำหัวข้อหลักกับกลุ่มย่อยที่ซ้อนอยู่ข้างในให้หน้าตาต่างกันชัดเจน (ตัวหนา/ใหญ่กว่า vs เบากว่า) —
 * ไม่กระทบ renderNav() ของเดิมที่เรียกแบบไม่ส่ง depth เลย (ดีฟอลต์ 0 ที่จุดเรียกแรกใน renderNav())
 */
function _renderNavNodes(array $nodes, string $currentKey, int $depth = 0): string
{
    $html = '';
    foreach ($nodes as $node) {
        $label = htmlspecialchars((string)$node['label_th'], ENT_QUOTES, 'UTF-8');
        $icon  = htmlspecialchars((string)$node['icon'], ENT_QUOTES, 'UTF-8');
        $isGroup = ($node['url'] === null && $node['permission_code'] === null);

        if ($isGroup) {
            $groupId  = 'pm-nav-grp-' . (int)$node['id'];
            $hasOpen  = _navNodeContainsActive($node, $currentKey);
            $groupCls = 'pm-nav-group' . ($depth === 0 ? ' pm-nav-top' : '') . ($hasOpen ? ' pm-nav-open' : '');

            $html .= '<div class="' . $groupCls . '" data-nav-id="' . (int)$node['id'] . '" data-nav-key="db-' . (int)$node['id'] . '">';
            $html .= '<button type="button" class="pm-nav-group-label pm-nav-toggle" aria-expanded="' . ($hasOpen ? 'true' : 'false') . '" aria-controls="' . $groupId . '">';
            $html .= '<i class="' . $icon . '"></i><span>' . $label . '</span>';
            $html .= '<i class="fa-solid fa-chevron-down pm-nav-chevron"></i>';
            $html .= '</button>';
            $html .= '<div class="pm-nav-children" id="' . $groupId . '"' . ($hasOpen ? '' : ' hidden') . '>';
            $html .= _renderNavNodes($node['children'] ?? [], $currentKey, $depth + 1);
            $html .= '</div>';
            $html .= '</div>';
            continue;
        }

        $urlRaw   = $node['url'] !== null ? (string)$node['url'] : '#';
        $url      = htmlspecialchars($urlRaw, ENT_QUOTES, 'UTF-8');
        $isActive = ($currentKey !== '' && $urlRaw === $currentKey);
        $cls      = 'pm-nav-item' . ($isActive ? ' pm-nav-active' : '');

        $html .= '<a href="' . $url . '" class="' . $cls . '"' . ($isActive ? ' aria-current="page"' : '') . '>';
        $html .= '<i class="' . $icon . '"></i><span>' . $label . '</span>';
        $html .= '</a>';
    }
    return $html;
}
