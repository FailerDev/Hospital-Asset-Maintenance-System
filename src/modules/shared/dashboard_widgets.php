<?php
/**
 * src/modules/shared/dashboard_widgets.php
 *
 * ข้อมูลสำหรับ Dashboard หลัก (public/index.php) — สองฟังก์ชันบริสุทธิ์ที่กรองสิทธิ์ทีละรายการ
 * ด้วย can($code, $userId) เหมือนรูปแบบเดียวกับ navTree() (src/modules/shared/nav.php): ถ้าผู้ใช้
 * ไม่มีสิทธิ์ code ไหน แถวของสิทธิ์นั้นจะไม่ถูกใส่เข้าไปในอาร์เรย์ผลลัพธ์เลย (ไม่ใช่ใส่มาแล้วซ่อน)
 * ทำให้ index.php แค่เช็ค empty() แล้วซ่อนทั้งหมวดได้เลยไม่ต้องรู้เรื่องสิทธิ์อะไรเพิ่ม
 *
 * ไฟล์นี้แค่ "ดึงข้อมูล" เท่านั้น ไม่มี business logic ที่เขียนฐานข้อมูล (read-only ทั้งไฟล์)
 */
require_once __DIR__ . '/permission.php';
require_once __DIR__ . '/fiscal_year.php';
require_once __DIR__ . '/../assets/disposals.php';
require_once __DIR__ . '/../inventory/requisitions.php';
require_once __DIR__ . '/../procurement/requests.php';
require_once __DIR__ . '/../contract/inspections.php';

/**
 * รายการ "ต้องดำเนินการ" — งานที่รอผู้ใช้คนนี้พิจารณา/ดำเนินการอยู่ ข้ามโมดูล
 * คืน [] ถ้าผู้ใช้ไม่มีสิทธิ์ที่เกี่ยวข้องเลยสักตัว (index.php ใช้ empty() ซ่อนทั้งหมวด)
 */
function dashboardPendingWidgets(?int $userId = null): array
{
    global $pdo;
    $widgets = [];

    // ทั้งฟังก์ชันอยู่ใน try เดียว (ตามรูปแบบ listFiscalYears() ใน fiscal_year.php) เพราะนี่คือ
    // ข้อมูลประกอบหน้า Dashboard ล้วน ๆ ไม่ใช่ธุรกรรม — ถ้า DB มีปัญหาระหว่างดึงวิดเจ็ตใดวิดเจ็ตหนึ่ง
    // หน้าแรกทั้งหน้าไม่ควรพังตาม แค่ไม่แสดงวิดเจ็ตที่เหลือไปก่อน (คืนเท่าที่ทันเก็บได้ ไม่ throw ออกไป)
    try {
    // ---- คำขอจำหน่ายพัสดุรอพิจารณา ----
    if (can('asset.disposal.approve', $userId)) {
        $count = 0;
        foreach (assetDisposalList() as $d) {
            if ($d['status'] === 'pending') {
                $count++;
            }
        }
        $widgets[] = [
            'icon'  => 'fa-solid fa-box-archive',
            'color' => 'rose',
            'count' => $count,
            'label' => 'คำขอจำหน่ายพัสดุรอพิจารณา',
            'href'  => publicUrl('pm/asset/disposal'),
        ];
    }

    // ---- ใบเบิกวัสดุรออนุมัติ (ขอบเขตหน่วยงานตามสิทธิ์จริงของผู้ใช้ — เหมือน requisition_approve.php) ----
    if (can('inventory.requisition.approve', $userId)) {
        [$scopeSql, $scopeParams] = scopeFilter('inventory.requisition.approve', 'department_id', 'created_by', $userId);
        $pending = requisitionList([
            'status'       => 'pending',
            'scope_sql'    => $scopeSql,
            'scope_params' => $scopeParams,
        ]);
        $widgets[] = [
            'icon'  => 'fa-solid fa-file-export',
            'color' => 'amber',
            'count' => count($pending),
            'label' => 'ใบเบิกวัสดุรออนุมัติ',
            'href'  => publicUrl('pm/inventory/requisition_approve'),
        ];
    }

    // ---- คำขอซื้อ/จ้างรอดำเนินการ ----
    if (can('procurement.request.approve', $userId)) {
        $pending = procurementRequestList(['status' => 'pending']);
        $widgets[] = [
            'icon'  => 'fa-solid fa-file-circle-plus',
            'color' => 'sky',
            'count' => count($pending),
            'label' => 'คำขอซื้อ/จ้างรอดำเนินการ',
            'href'  => publicUrl('pm/procurement/request'),
        ];
    }

    // ---- งานตรวจรับที่ยังไม่เสร็จ (status='draft' — ดูคอมเมนต์บริบทด้านบนว่าทำไมไม่ใช่ 'pending') ----
    if (can('contract.inspection.perform', $userId)) {
        $draft = inspectionList(['status' => 'draft']);
        $widgets[] = [
            'icon'  => 'fa-solid fa-clipboard-check',
            'color' => 'violet',
            'count' => count($draft),
            'label' => 'งานตรวจรับที่ยังไม่เสร็จ',
            'href'  => publicUrl('pm/contract/inspection'),
        ];
    }

    // ---- งานแจ้งซ่อมค้างดำเนินการ ----
    // เทียบเท่า canManage() (src/init.php) แต่เขียนตรง ๆ ด้วย can() สองตัวแทนการเรียก canManage()
    // เพราะ canManage() นิยามอยู่ใน src/init.php ซึ่งเป็นไฟล์ bootstrap ของหน้าเว็บ (ทำ session_start()/
    // ตรวจ login/redirect) ไม่ปลอดภัยที่จะ require จากสคริปต์ CLI อย่าง tools/verify_dashboard_widgets.php
    // — โมดูลนี้จึงต้องไม่พึ่งพาอะไรจาก init.php เลย เพื่อให้ทดสอบแยกได้จริงตามที่ตั้งใจ
    if (can('repair.repair.manage', $userId) || can('asset.asset.manage', $userId)) {
        $count = (int)$pdo->query("SELECT COUNT(*) FROM repairs WHERE status = 'รอดำเนินการ'")->fetchColumn();
        $widgets[] = [
            'icon'  => 'fa-solid fa-screwdriver-wrench',
            'color' => 'indigo',
            'count' => $count,
            'label' => 'งานแจ้งซ่อมค้างดำเนินการ',
            'href'  => publicUrl('repair_list'),
        ];
    }
    } catch (PDOException $e) {
        error_log('dashboardPendingWidgets: ' . $e->getMessage());
        return $widgets; // คืนเท่าที่เก็บได้ก่อนเกิดปัญหา (อาจว่างถ้าพังตั้งแต่วิดเจ็ตแรก)
    }

    return $widgets;
}

/**
 * KPI tile ของ 4 โมดูลพัสดุหลัก (ครุภัณฑ์/คลังวัสดุ/จัดซื้อจัดจ้าง/สัญญาและตรวจรับ)
 * คืน [] ถ้าผู้ใช้ไม่มีสิทธิ์ที่เกี่ยวข้องเลยสักตัว
 */
function dashboardModuleKpis(?int $userId = null): array
{
    global $pdo;
    $tiles = [];

    // ดูคอมเมนต์เดียวกับใน dashboardPendingWidgets() ว่าทำไมครอบทั้งฟังก์ชันด้วย try เดียว
    try {
    // ---- ครุภัณฑ์ ----
    if (can('asset.asset.view', $userId)) {
        $total = (int)$pdo->query("SELECT COUNT(*) FROM assets WHERE deleted_at IS NULL")->fetchColumn();
        $tiles[] = [
            'icon'  => 'fa-solid fa-boxes-stacked',
            'color' => 'indigo',
            'value' => $total,
            'label' => 'ครุภัณฑ์ทั้งหมด',
            'href'  => publicUrl('asset_list'),
            'warn'  => null,
        ];
    }

    // ---- คลังวัสดุ ----
    if (can('inventory.material.view', $userId)) {
        $total = (int)$pdo->query(
            "SELECT COUNT(*) FROM materials WHERE deleted_at IS NULL AND is_active = 1"
        )->fetchColumn();
        $low = (int)$pdo->query(
            "SELECT COUNT(*) FROM materials WHERE deleted_at IS NULL AND is_active = 1 AND is_low_stock = 1"
        )->fetchColumn();
        $tiles[] = [
            'icon'  => 'fa-solid fa-warehouse',
            'color' => 'emerald',
            'value' => $total,
            'label' => 'รายการวัสดุทั้งหมด',
            'href'  => publicUrl('pm/inventory/materials'),
            'warn'  => $low > 0 ? "{$low} รายการต่ำกว่าจุดสั่งซื้อ" : null,
        ];
    }

    // ---- จัดซื้อจัดจ้าง ----
    if (can('procurement.plan.view', $userId)) {
        $fyId = viewingFiscalYearId();
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM procurement_requests WHERE fiscal_year_id = ?");
        $stmt->execute([$fyId]);
        $total = (int)$stmt->fetchColumn();
        $tiles[] = [
            'icon'  => 'fa-solid fa-cart-shopping',
            'color' => 'sky',
            'value' => $total,
            'label' => 'คำขอซื้อ/จ้างปีนี้',
            'href'  => publicUrl('pm/procurement/request'),
            'warn'  => null,
        ];
    }

    // ---- สัญญาและตรวจรับ ----
    if (can('contract.contract.manage', $userId)) {
        $active = (int)$pdo->query("SELECT COUNT(*) FROM contracts WHERE status = 'active'")->fetchColumn();
        $soon = (int)$pdo->query(
            "SELECT COUNT(*) FROM contracts WHERE status = 'active' AND deadline_date <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)"
        )->fetchColumn();
        $tiles[] = [
            'icon'  => 'fa-solid fa-file-contract',
            'color' => 'amber',
            'value' => $active,
            'label' => 'สัญญาที่ดำเนินอยู่',
            'href'  => publicUrl('pm/contract/contract'),
            'warn'  => $soon > 0 ? "{$soon} ฉบับใกล้ครบกำหนดส่งมอบ (30 วัน)" : null,
        ];
    }
    } catch (PDOException $e) {
        error_log('dashboardModuleKpis: ' . $e->getMessage());
        return $tiles; // คืนเท่าที่เก็บได้ก่อนเกิดปัญหา (อาจว่างถ้าพังตั้งแต่ tile แรก)
    }

    return $tiles;
}
