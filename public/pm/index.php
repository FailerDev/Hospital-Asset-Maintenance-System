<?php
// =============================================================================
// public/pm/index.php — หน้าแรกระบบพัสดุ (Executive Bento Workspace)
// ศูนย์บัญชาการคลังวัสดุ ครุภัณฑ์ จัดซื้อจัดจ้าง สัญญา ตรวจรับ และชุดตรวจ สตง./ว.804
// กฎเหล็ก: 0 Unicode Emojis / 0 Unicode Arrows — ใช้เฉพาะ Font Awesome และ FL-CLAIM Tokens
// =============================================================================
$pageTitle = 'หน้าแรกระบบพัสดุ';
require __DIR__ . '/../../src/init.php';

// กันซ้ำอีกชั้นนอกเหนือจาก checkPageAccess() ใน src/init.php
requirePermission('core.index.view');

require_once __DIR__ . '/../../src/modules/shared/fiscal_year.php';
require_once __DIR__ . '/../../src/modules/shared/nav.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

// ---------------------------------------------------------------------------
// POST: สลับปีงบประมาณที่ "กำลังดู" — ไม่แตะปีปัจจุบันของระบบ
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'switch_fy') {
    if (!verifyCsrfToken()) {
        $_SESSION['pm_home_error'] = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
    } else {
        $fyId = (int)($_POST['fiscal_year_id'] ?? 0);
        if (!setViewingFiscalYear($fyId)) {
            $_SESSION['pm_home_error'] = 'ไม่พบปีงบประมาณที่เลือก';
        }
    }
    header('Location: ' . publicUrl('pm/index'));
    exit;
}

$errorMsg = $_SESSION['pm_home_error'] ?? null;
unset($_SESSION['pm_home_error']);

// ---------------------------------------------------------------------------
// บริบทปีงบประมาณ — แยก "ปีปัจจุบันของระบบ" ออกจาก "ปีที่ผู้ใช้กำลังดู" เสมอ
// ---------------------------------------------------------------------------
$fyList      = listFiscalYears();
$currentFy   = currentFiscalYear();
$currentFyId = currentFiscalYearId();
$viewingFyId = viewingFiscalYearId();
$viewingFy   = null;
foreach ($fyList as $fy) {
    if ((int)$fy['id'] === $viewingFyId) {
        $viewingFy = $fy;
        break;
    }
}
$isOtherYear      = ($currentFyId > 0 && $viewingFyId !== $currentFyId);
$viewingYearLabel = $viewingFy !== null ? (string)$viewingFy['year_be'] : ($currentFy !== null ? (string)$currentFy['year_be'] : '-');

// ---------------------------------------------------------------------------
// สิทธิ์ระดับสายงานสำหรับกรอง SQL และ Bento Cards (ป้องกันรั่วไหล KPI ข้ามสิทธิ์)
// ---------------------------------------------------------------------------
$canExecDash   = can('report.dashboard.view') || can('report.cost.view');
$canPlanView   = can('procurement.plan.view') || can('procurement.plan.approve') || $canExecDash;
$canPrMetrics  = can('procurement.plan.view') || can('procurement.request.approve') || $canExecDash
                 || permissionScope('procurement.request.create') === 'all';
$canPrView     = can('procurement.request.create') || can('procurement.request.approve') || $canPlanView;
$canTorView    = can('document.generate') || $canPlanView;
$canConView    = can('contract.contract.view|contract.contract.manage') || $canExecDash;
$canConManage  = can('contract.contract.manage');
$canInspView   = can('contract.inspection.perform') || $canConView;
$canInvView    = can('inventory.material.view') || $canExecDash;
$canAssetView  = can('asset.asset.view') || $canExecDash;
$canAuditView  = can('report.audit.view') || can('report.audit.manage') || $canExecDash;
$canSysManage  = can('system.settings.manage');
$canDocTpl     = can('document.template.manage');

// ---------------------------------------------------------------------------
// ข้อมูลความพร้อมระบบและตัวเลขจริงทุกสายงานพัสดุ (อ่านเฉพาะสายงานที่มีสิทธิ์)
// ---------------------------------------------------------------------------
$docTypeCount     = 0;
$templateCount    = 0;
$materialCatCount = 0;
$unitCount        = 0;
$fundingCount     = 0;
$emptySignatories = 0;

$planStats = ['total' => 0, 'approved' => 0, 'pending' => 0, 'budget' => 0.0];
$prStats   = ['total' => 0, 'approved' => 0, 'pending' => 0, 'amount' => 0.0];
$torStats  = ['total' => 0, 'finalized' => 0, 'draft' => 0];
$conStats  = ['total' => 0, 'active' => 0, 'completed' => 0, 'amount' => 0.0, 'held_guarantees' => 0];
$inspStats = ['total' => 0, 'finalized' => 0, 'draft' => 0, 'disb_count' => 0, 'disb_net' => 0.0];
$invStats  = [
    'warehouses'    => 0,
    'materials'     => 0,
    'low_stock'     => 0,
    'stock_value'   => 0.0,
    'req_total'     => 0,
    'req_pending'   => 0,
    'req_issued'    => 0,
    'disp_pending'  => 0,
];
$astStats  = [
    'total'         => 0,
    'working'       => 0,
    'issues'        => 0,
    'capital_value' => 0.0,
    'pending_docs'  => 0,
    'active_loans'  => 0,
];
$audStats  = ['total' => 0, 'checked' => 0, 'passed' => 0, 'failed' => 0];

try {
    if ($canSysManage || $canDocTpl) {
        $docTypeCount  = (int)$pdo->query("SELECT COUNT(*) FROM doc_types")->fetchColumn();
        $templateCount = (int)$pdo->query("SELECT COUNT(*) FROM doc_templates WHERE is_active = 1")->fetchColumn();
    }
    if ($canSysManage || $canInvView) {
        $materialCatCount = (int)$pdo->query("SELECT COUNT(*) FROM material_categories")->fetchColumn();
        $unitCount        = (int)$pdo->query("SELECT COUNT(*) FROM units")->fetchColumn();
        $fundingCount     = (int)$pdo->query("SELECT COUNT(*) FROM funding_sources")->fetchColumn();
    }
    if ($canSysManage) {
        $emptySignatories = (int)$pdo->query(
            "SELECT COUNT(*) FROM org_signatories WHERE fullname IS NULL OR fullname = ''"
        )->fetchColumn();
    }

    $fyParam = $viewingFyId > 0 ? [$viewingFyId] : [];
    $fySql   = $viewingFyId > 0 ? 'WHERE fiscal_year_id = ?' : '';

    // 1. แผนจัดซื้อจัดจ้างประจำปี
    if ($canPlanView) {
        $st = $pdo->prepare(
            "SELECT COUNT(*) AS total,
                    SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) AS approved,
                    SUM(CASE WHEN status = 'pending'  THEN 1 ELSE 0 END) AS pending,
                    COALESCE(SUM(budget_amount), 0) AS budget
             FROM procurement_plans {$fySql}"
        );
        $st->execute($fyParam);
        if ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            $planStats = [
                'total'    => (int)$r['total'],
                'approved' => (int)$r['approved'],
                'pending'  => (int)$r['pending'],
                'budget'   => (float)$r['budget'],
            ];
        }
    }

    // 2. รายงานขอซื้อขอจ้าง (PR)
    if ($canPrMetrics) {
        $st = $pdo->prepare(
            "SELECT COUNT(*) AS total,
                    SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) AS approved,
                    SUM(CASE WHEN status = 'pending'  THEN 1 ELSE 0 END) AS pending,
                    COALESCE(SUM(total_amount), 0) AS amount
             FROM procurement_requests {$fySql}"
        );
        $st->execute($fyParam);
        if ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            $prStats = [
                'total'    => (int)$r['total'],
                'approved' => (int)$r['approved'],
                'pending'  => (int)$r['pending'],
                'amount'   => (float)$r['amount'],
            ];
        }
    }

    // 3. ขอบเขตของงาน (TOR)
    if ($canTorView) {
        $st = $pdo->prepare(
            "SELECT COUNT(*) AS total,
                    SUM(CASE WHEN status = 'finalized' THEN 1 ELSE 0 END) AS finalized,
                    SUM(CASE WHEN status = 'draft'     THEN 1 ELSE 0 END) AS draft
             FROM tor_documents {$fySql}"
        );
        $st->execute($fyParam);
        if ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            $torStats = [
                'total'     => (int)$r['total'],
                'finalized' => (int)$r['finalized'],
                'draft'     => (int)$r['draft'],
            ];
        }
    }

    // 4. สัญญาและหลักประกัน
    if ($canConView) {
        $st = $pdo->prepare(
            "SELECT COUNT(*) AS total,
                    SUM(CASE WHEN status = 'active'    THEN 1 ELSE 0 END) AS active_cnt,
                    SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS completed_cnt,
                    COALESCE(SUM(amount), 0) AS amount
             FROM contracts {$fySql}"
        );
        $st->execute($fyParam);
        $heldGuar = (int)$pdo->query("SELECT COUNT(*) FROM contract_guarantees WHERE status = 'held'")->fetchColumn();
        if ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            $conStats = [
                'total'           => (int)$r['total'],
                'active'          => (int)$r['active_cnt'],
                'completed'       => (int)$r['completed_cnt'],
                'amount'          => (float)$r['amount'],
                'held_guarantees' => $heldGuar,
            ];
        }
    }

    // 5. ตรวจรับพัสดุและตั้งเบิก
    if ($canInspView) {
        $st = $pdo->prepare(
            "SELECT COUNT(*) AS total,
                    SUM(CASE WHEN status = 'finalized' THEN 1 ELSE 0 END) AS finalized,
                    SUM(CASE WHEN status = 'draft'     THEN 1 ELSE 0 END) AS draft
             FROM inspections {$fySql}"
        );
        $st->execute($fyParam);
        $rInsp = $st->fetch(PDO::FETCH_ASSOC) ?: [];

        $disbSql = $viewingFyId > 0
            ? "SELECT COUNT(*) AS cnt, COALESCE(SUM(d.net_amount), 0) AS net
               FROM disbursements d INNER JOIN contracts c ON c.id = d.contract_id
               WHERE c.fiscal_year_id = ?"
            : "SELECT COUNT(*) AS cnt, COALESCE(SUM(net_amount), 0) AS net FROM disbursements";
        $stDisb = $pdo->prepare($disbSql);
        $stDisb->execute($fyParam);
        $rDisb = $stDisb->fetch(PDO::FETCH_ASSOC) ?: [];

        $inspStats = [
            'total'      => (int)($rInsp['total'] ?? 0),
            'finalized'  => (int)($rInsp['finalized'] ?? 0),
            'draft'      => (int)($rInsp['draft'] ?? 0),
            'disb_count' => (int)($rDisb['cnt'] ?? 0),
            'disb_net'   => (float)($rDisb['net'] ?? 0),
        ];
    }

    // 6. คลังวัสดุหลายคลังและใบเบิก
    if ($canInvView) {
        $whCnt  = (int)$pdo->query("SELECT COUNT(*) FROM warehouses WHERE is_active = 1")->fetchColumn();
        $matRow = $pdo->query(
            "SELECT COUNT(*) AS total,
                    SUM(CASE WHEN is_low_stock = 1 THEN 1 ELSE 0 END) AS low_cnt
             FROM materials WHERE deleted_at IS NULL AND is_active = 1"
        )->fetch(PDO::FETCH_ASSOC) ?: [];
        $stkVal = (float)$pdo->query(
            "SELECT COALESCE(SUM(ml.qty_remaining * ml.unit_cost), 0)
             FROM material_lots ml
             INNER JOIN materials m ON m.id = ml.material_id
             WHERE m.deleted_at IS NULL AND ml.qty_remaining > 0"
        )->fetchColumn();

        $stReq = $pdo->prepare(
            "SELECT COUNT(*) AS total,
                    SUM(CASE WHEN status IN ('pending', 'approved', 'partially_issued') THEN 1 ELSE 0 END) AS open_cnt,
                    SUM(CASE WHEN status = 'issued' THEN 1 ELSE 0 END) AS issued_cnt
             FROM requisitions {$fySql}"
        );
        $stReq->execute($fyParam);
        $rReq = $stReq->fetch(PDO::FETCH_ASSOC) ?: [];
        $dispPend = (int)$pdo->query("SELECT COUNT(*) FROM stock_disposals WHERE status = 'pending'")->fetchColumn();

        $invStats = [
            'warehouses'   => $whCnt,
            'materials'    => (int)($matRow['total'] ?? 0),
            'low_stock'    => (int)($matRow['low_cnt'] ?? 0),
            'stock_value'  => $stkVal,
            'req_total'    => (int)($rReq['total'] ?? 0),
            'req_pending'  => (int)($rReq['open_cnt'] ?? 0),
            'req_issued'   => (int)($rReq['issued_cnt'] ?? 0),
            'disp_pending' => $dispPend,
        ];
    }

    // 7. ทะเบียนครุภัณฑ์โรงพยาบาล
    if ($canAssetView) {
        $aRow = $pdo->query(
            "SELECT COUNT(*) AS total,
                    SUM(CASE WHEN status = 'ใช้งานได้' THEN 1 ELSE 0 END) AS working,
                    SUM(CASE WHEN status IN ('ส่งซ่อม', 'ชำรุด') THEN 1 ELSE 0 END) AS issues,
                    COALESCE(SUM(CASE WHEN status != 'จำหน่าย' THEN COALESCE(price, 0) ELSE 0 END), 0) AS cap_val
             FROM assets WHERE deleted_at IS NULL"
        )->fetch(PDO::FETCH_ASSOC) ?: [];
        $pendTrn  = (int)$pdo->query("SELECT COUNT(*) FROM asset_transfers WHERE status = 'pending'")->fetchColumn();
        $pendDisp = (int)$pdo->query("SELECT COUNT(*) FROM asset_disposals WHERE status = 'pending'")->fetchColumn();
        $actLoan  = (int)$pdo->query("SELECT COUNT(*) FROM asset_loans WHERE status = 'active'")->fetchColumn();

        $astStats = [
            'total'         => (int)($aRow['total'] ?? 0),
            'working'       => (int)($aRow['working'] ?? 0),
            'issues'        => (int)($aRow['issues'] ?? 0),
            'capital_value' => (float)($aRow['cap_val'] ?? 0),
            'pending_docs'  => $pendTrn + $pendDisp,
            'active_loans'  => $actLoan,
        ];
    }

    // 8. ชุดตรวจ สตง. และ ว.804
    if ($canAuditView) {
        $audTot = (int)$pdo->query("SELECT COUNT(*) FROM audit_checklist WHERE is_active = 1")->fetchColumn();
        if ($viewingFyId > 0) {
            $stAud = $pdo->prepare(
                "SELECT COUNT(*) AS checked,
                        SUM(CASE WHEN result IN ('ผ่าน', 'ไม่เกี่ยวข้อง') THEN 1 ELSE 0 END) AS passed,
                        SUM(CASE WHEN result = 'ไม่ผ่าน' THEN 1 ELSE 0 END) AS failed
                 FROM audit_checklist_results WHERE fiscal_year_id = ?"
            );
            $stAud->execute([$viewingFyId]);
            $rAud = $stAud->fetch(PDO::FETCH_ASSOC) ?: [];
        } else {
            $rAud = [];
        }
        $audStats = [
            'total'   => $audTot,
            'checked' => (int)($rAud['checked'] ?? 0),
            'passed'  => (int)($rAud['passed'] ?? 0),
            'failed'  => (int)($rAud['failed'] ?? 0),
        ];
    }
} catch (Throwable $e) {
    error_log('PM index metrics load error: ' . $e->getMessage());
}

// ---------------------------------------------------------------------------
// ลิงก์ไปยังหน้าที่เปิดใช้งานแล้ว — อ่านจาก navTree() เท่านั้น (กรอง RBAC + is_active แล้ว)
// ---------------------------------------------------------------------------
function pmFlattenLinks(array $nodes): array
{
    $out = [];
    foreach ($nodes as $node) {
        if ($node['url'] !== null) {
            $out[] = $node;
        }
        if (!empty($node['children'])) {
            $out = array_merge($out, pmFlattenLinks($node['children']));
        }
    }
    return $out;
}
$enabledLinks = pmFlattenLinks(navTree());

$moduleLabels = [
    'core'        => 'ระบบพัสดุ',
    'inventory'   => 'คลังวัสดุ',
    'asset'       => 'ครุภัณฑ์',
    'procurement' => 'จัดซื้อจัดจ้าง',
    'contract'    => 'สัญญาและตรวจรับ',
    'document'    => 'เอกสารและรายงาน',
    'report'      => 'รายงานและชุดตรวจ',
    'system'      => 'ตั้งค่าระบบพัสดุ',
    'settings'    => 'ตั้งค่าระบบพัสดุ',
];

// ---------------------------------------------------------------------------
// ชุดข้อมูลสายงานหลักสำหรับตาราง Interactive ด้านซ้าย + กราฟแท่งด้านขวา (เฉพาะสายงานที่มีสิทธิ์)
// ---------------------------------------------------------------------------
$calcPct = static function (int $done, int $total, int $emptyFallback = 100): int {
    if ($total <= 0) {
        return $emptyFallback;
    }
    return (int)max(0, min(100, round(($done * 100) / $total)));
};

$pmDomains = [];
if ($canPlanView) {
    $pmDomains[] = [
        'slug'        => 'plan',
        'group'       => 'procurement',
        'label'       => 'แผนจัดซื้อจัดจ้าง (ผจ.)',
        'short_label' => 'แผนจัดซื้อ',
        'icon'        => 'fa-list-check',
        'count'       => $planStats['total'],
        'pending'     => $planStats['pending'],
        'amount'      => round($planStats['budget'], 2),
        'ready_pct'   => $calcPct($planStats['approved'], $planStats['total'], 0),
        'badge_text'  => $planStats['pending'] > 0
            ? ('รออนุมัติ ' . number_format($planStats['pending']))
            : ($planStats['total'] > 0 ? ('อนุมัติ ' . number_format($planStats['approved'])) : 'พร้อมสร้างแผน'),
        'badge_soft'  => $planStats['total'] > 0 && $planStats['pending'] === 0,
        'url'         => publicUrl('pm/procurement/plan'),
    ];
}
if ($canPrMetrics) {
    $pmDomains[] = [
        'slug'        => 'pr',
        'group'       => 'procurement',
        'label'       => 'รายงานขอซื้อขอจ้าง (จจ.)',
        'short_label' => 'ขอซื้อ PR',
        'icon'        => 'fa-file-circle-plus',
        'count'       => $prStats['total'],
        'pending'     => $prStats['pending'],
        'amount'      => round($prStats['amount'], 2),
        'ready_pct'   => $calcPct($prStats['approved'], $prStats['total'], 0),
        'badge_text'  => $prStats['pending'] > 0
            ? ('รออนุมัติ ' . number_format($prStats['pending']))
            : ($prStats['total'] > 0 ? ('อนุมัติ ' . number_format($prStats['approved'])) : 'พร้อมขอซื้อ'),
        'badge_soft'  => $prStats['total'] > 0 && $prStats['pending'] === 0,
        'url'         => $canPrView ? publicUrl('pm/procurement/request') : null,
    ];
}
if ($canTorView) {
    $pmDomains[] = [
        'slug'        => 'tor',
        'group'       => 'procurement',
        'label'       => 'ขอบเขตของงาน TOR (ทข.)',
        'short_label' => 'TOR',
        'icon'        => 'fa-file-contract',
        'count'       => $torStats['total'],
        'pending'     => $torStats['draft'],
        'amount'      => 0.0,
        'ready_pct'   => $calcPct($torStats['finalized'], $torStats['total'], 0),
        'badge_text'  => $torStats['draft'] > 0
            ? ('ฉบับร่าง ' . number_format($torStats['draft']))
            : ($torStats['total'] > 0 ? ('ปิดร่าง ' . number_format($torStats['finalized'])) : 'พร้อมร่าง TOR'),
        'badge_soft'  => $torStats['total'] > 0 && $torStats['draft'] === 0,
        'url'         => can('document.generate') ? publicUrl('pm/procurement/tor') : null,
    ];
}
if ($canConView) {
    $pmDomains[] = [
        'slug'        => 'contract',
        'group'       => 'procurement',
        'label'       => 'สัญญาและหลักประกัน (สญ.)',
        'short_label' => 'สัญญา',
        'icon'        => 'fa-file-signature',
        'count'       => $conStats['total'],
        'pending'     => $conStats['active'],
        'amount'      => round($conStats['amount'], 2),
        'ready_pct'   => $calcPct($conStats['completed'] + $conStats['active'], max(1, $conStats['total']), 0),
        'badge_text'  => $conStats['active'] > 0
            ? ('ดำเนินการ ' . number_format($conStats['active']))
            : ($conStats['total'] > 0 ? ('เสร็จสิ้น ' . number_format($conStats['completed'])) : 'หลักประกัน ' . number_format($conStats['held_guarantees'])),
        'badge_soft'  => $conStats['total'] > 0,
        'url'         => publicUrl('pm/contract/contract'),
    ];
}
if ($canInspView) {
    $pmDomains[] = [
        'slug'        => 'inspection',
        'group'       => 'procurement',
        'label'       => 'ตรวจรับและตั้งเบิก (ตร./บก.)',
        'short_label' => 'ตรวจรับ',
        'icon'        => 'fa-square-check',
        'count'       => $inspStats['total'] + $inspStats['disb_count'],
        'pending'     => $inspStats['draft'],
        'amount'      => round($inspStats['disb_net'], 2),
        'ready_pct'   => $calcPct($inspStats['finalized'], $inspStats['total'], 0),
        'badge_text'  => $inspStats['draft'] > 0
            ? ('รอลงนาม ' . number_format($inspStats['draft']))
            : ('ตั้งเบิก ' . number_format($inspStats['disb_count']) . ' ใบ'),
        'badge_soft'  => ($inspStats['total'] + $inspStats['disb_count']) > 0 && $inspStats['draft'] === 0,
        'url'         => publicUrl('pm/contract/inspection'),
    ];
}
if ($canInvView) {
    $pmDomains[] = [
        'slug'        => 'inventory',
        'group'       => 'stock_asset',
        'label'       => 'คลังวัสดุและเบิกจ่าย (' . number_format($invStats['warehouses']) . ' คลัง)',
        'short_label' => 'คลังวัสดุ',
        'icon'        => 'fa-boxes-stacked',
        'count'       => $invStats['materials'],
        'pending'     => $invStats['req_pending'] + $invStats['disp_pending'] + $invStats['low_stock'],
        'amount'      => round($invStats['stock_value'], 2),
        'ready_pct'   => $invStats['materials'] > 0
            ? $calcPct(max(0, $invStats['materials'] - $invStats['low_stock']), $invStats['materials'], 100)
            : 100,
        'badge_text'  => ($invStats['req_pending'] > 0)
            ? ('รอจ่าย/อนุมัติ ' . number_format($invStats['req_pending']))
            : ($invStats['low_stock'] > 0 ? ('ใกล้หมด ' . number_format($invStats['low_stock'])) : 'สต็อกปกติ'),
        'badge_soft'  => $invStats['low_stock'] === 0 && $invStats['req_pending'] === 0,
        'url'         => publicUrl('pm/inventory/index'),
    ];
}
if ($canAssetView) {
    $pmDomains[] = [
        'slug'        => 'asset',
        'group'       => 'stock_asset',
        'label'       => 'ทะเบียนครุภัณฑ์และค่าเสื่อม',
        'short_label' => 'ครุภัณฑ์',
        'icon'        => 'fa-desktop',
        'count'       => $astStats['total'],
        'pending'     => $astStats['pending_docs'] + $astStats['issues'],
        'amount'      => round($astStats['capital_value'], 2),
        'ready_pct'   => $calcPct($astStats['working'], max(1, $astStats['working'] + $astStats['issues']), 0),
        'badge_text'  => $astStats['pending_docs'] > 0
            ? ('รออนุมัติ ' . number_format($astStats['pending_docs']))
            : ('พร้อมใช้ ' . number_format($astStats['working'])),
        'badge_soft'  => $astStats['total'] > 0,
        'url'         => publicUrl('asset_list'),
    ];
}
if ($canAuditView) {
    $pmDomains[] = [
        'slug'        => 'audit',
        'group'       => 'governance',
        'label'       => 'ชุดตรวจ สตง. และระเบียบ ว.804',
        'short_label' => 'ชุดตรวจ สตง.',
        'icon'        => 'fa-magnifying-glass-chart',
        'count'       => $audStats['total'],
        'pending'     => max(0, $audStats['total'] - $audStats['checked']) + $audStats['failed'],
        'amount'      => 0.0,
        'ready_pct'   => $calcPct($audStats['passed'], max(1, $audStats['total']), 0),
        'badge_text'  => $audStats['checked'] > 0
            ? ('ตรวจแล้ว ' . number_format($audStats['checked']) . '/' . number_format($audStats['total']))
            : ('รอประเมิน ' . number_format($audStats['total']) . ' ข้อ'),
        'badge_soft'  => $audStats['total'] > 0 && $audStats['checked'] >= $audStats['total'] && $audStats['failed'] === 0,
        'url'         => publicUrl('pm/report/audit'),
    ];
}

$totalDomainItems   = 0;
$procGroupCount     = 0;
$stockAssetCount    = 0;
$pendingActionCount = 0;
foreach ($pmDomains as $d) {
    $totalDomainItems += (int)$d['count'];
    if ($d['group'] === 'procurement') {
        $procGroupCount += (int)$d['count'];
    } elseif ($d['group'] === 'stock_asset') {
        $stockAssetCount += (int)$d['count'];
    }
    $pendingActionCount += (int)$d['pending'];
}

$formatBahtShort = static function (float $val): string {
    if ($val >= 1000000) {
        return number_format($val / 1000000, 2) . ' ลบ.';
    }
    return number_format($val, 0) . ' บ.';
};

$procDocCount = $planStats['total'] + $prStats['total'] + $torStats['total'];
$procPending  = $planStats['pending'] + $prStats['pending'] + $torStats['draft'];

$topKpis = [];
if ($canPlanView || $canPrMetrics || $canTorView) {
    $topKpis[] = [
        'hero'  => false,
        'title' => 'แผนและขอซื้อขอจ้าง (ปีงบ ' . $viewingYearLabel . ')',
        'value' => number_format($procDocCount),
        'sub'   => 'แผน ' . number_format($planStats['total']) . ' · PR ' . number_format($prStats['total']) . ' · รอดำเนินการ ' . number_format($procPending),
        'href'  => $canPrView ? publicUrl('pm/procurement/request') : ($canPlanView ? publicUrl('pm/procurement/plan') : null),
    ];
}
if ($canConView || $canInspView) {
    $topKpis[] = [
        'hero'  => false,
        'title' => 'สัญญาและตรวจรับพัสดุ',
        'value' => number_format($conStats['total'] + $inspStats['total']),
        'sub'   => 'สัญญา ' . number_format($conStats['total']) . ' (' . $formatBahtShort($conStats['amount']) . ') · ตรวจรับ ' . number_format($inspStats['total']),
        'href'  => $canConView ? publicUrl('pm/contract/contract') : publicUrl('pm/contract/inspection'),
    ];
}
if ($canAssetView) {
    $topKpis[] = [
        'hero'  => false,
        'title' => 'ทะเบียนครุภัณฑ์โรงพยาบาล',
        'value' => number_format($astStats['total']),
        'sub'   => 'พร้อมใช้ ' . number_format($astStats['working']) . ' · ยืมใช้งาน ' . number_format($astStats['active_loans']) . ' ชิ้น',
        'href'  => publicUrl('asset_list'),
    ];
}
if ($canInvView) {
    $topKpis[] = [
        'hero'  => false,
        'title' => 'คลังวัสดุและเบิกจ่าย',
        'value' => number_format($invStats['warehouses']) . ' คลัง',
        'sub'   => 'วัสดุ ' . number_format($invStats['materials']) . ' รายการ · รอจ่าย/อนุมัติ ' . number_format($invStats['req_pending']),
        'href'  => publicUrl('pm/inventory/index'),
    ];
}
if (!empty($topKpis)) {
    $topKpis[0]['hero'] = true;
}

$opsTiles = [];
if ($canSysManage || $canDocTpl) {
    $opsTiles[] = [
        'icon'  => 'fa-solid fa-file-shield',
        'title' => 'ชนิดเอกสารราชการและแม่แบบ',
        'sub'   => number_format($docTypeCount) . ' ชนิดเอกสาร · ' . number_format($templateCount) . ' แม่แบบพิมพ์',
        'href'  => $canDocTpl ? publicUrl('pm/document/form') : ($canSysManage ? publicUrl('pm/settings/master') : null),
    ];
}
if ($canSysManage || $canInvView) {
    $opsTiles[] = [
        'icon'  => 'fa-solid fa-database',
        'title' => 'หมวดวัสดุ หน่วยนับ และแหล่งเงิน',
        'sub'   => number_format($materialCatCount) . ' หมวด · ' . number_format($unitCount) . ' หน่วย · ' . number_format($fundingCount) . ' แหล่งเงิน',
        'href'  => $canSysManage ? publicUrl('pm/settings/master') : ($canInvView ? publicUrl('pm/inventory/materials') : null),
    ];
}
if ($canSysManage) {
    $opsTiles[] = [
        'icon'  => 'fa-solid fa-signature',
        'title' => 'ผู้ลงนามในเอกสารราชการ',
        'sub'   => $emptySignatories > 0
            ? ('รอกรอกชื่อผู้ลงนาม ' . number_format($emptySignatories) . ' ตำแหน่ง')
            : 'ตั้งค่าผู้ลงนามครบทั้ง 4 ตำแหน่งแล้ว',
        'href'  => publicUrl('pm/settings/master?set=org_signatories'),
    ];
}
if ($canAuditView) {
    $opsTiles[] = [
        'icon'  => 'fa-solid fa-magnifying-glass-chart',
        'title' => 'ชุดตรวจ สตง. และ ว.804',
        'sub'   => 'ประเมินแล้ว ' . number_format($audStats['checked']) . ' จาก ' . number_format($audStats['total']) . ' ข้อตรวจ',
        'href'  => publicUrl('pm/report/audit'),
    ];
}
$hasExecBento = !empty($topKpis) || !empty($pmDomains) || !empty($opsTiles);

// จัดหมวดหมู่ลิงก์ที่เปิดใช้งานจาก navTree() สำหรับตัวกรองด้านล่าง
$enabledModuleCounts = ['all' => count($enabledLinks)];
foreach ($enabledLinks as $lnk) {
    $mk = (string)($lnk['module'] ?? 'core');
    $enabledModuleCounts[$mk] = ($enabledModuleCounts[$mk] ?? 0) + 1;
}

include __DIR__ . '/../../src/header.php';
?>

<style>
/* ===== Executive Bento Workspace (Light & Dark Adaptive via FL-CLAIM Tokens) ===== */
.dash-exec-bento {
    --fl-accent: var(--from);
    --fl-accent-2: var(--to);
    --fl-surface: var(--surface);
    --fl-sunken: var(--sunken);
    --fl-border: var(--border);
    --fl-text: var(--ink-strong);
    --fl-text-body: var(--ink);
    --fl-text-sub: var(--ink-subtle);

    border-radius: 22px;
    border: 1px solid var(--fl-border);
    background: var(--fl-surface);
    box-shadow: var(--shadow-card);
    overflow: hidden;
}

.dash-ne-arrow {
    display: inline-block;
    transform: rotate(-45deg);
    font-size: 11px;
    transition: transform 0.18s ease;
}

/* 1) Top 4-Card KPI Bento Strip */
.dash-kpi-strip {
    display: grid;
    grid-template-columns: 1fr;
    border-bottom: 1px solid var(--fl-border);
}
@media (min-width: 600px) {
    .dash-kpi-strip { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (min-width: 1120px) {
    .dash-kpi-strip { grid-template-columns: repeat(4, minmax(0, 1fr)); }
}

.dash-kpi-cell {
    position: relative;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    gap: 26px;
    min-height: 146px;
    min-width: 0;
    padding: 22px 24px;
    background: var(--fl-surface);
    color: var(--fl-text);
    text-decoration: none;
    border-bottom: 1px solid var(--fl-border);
    transition: background-color 0.18s ease;
}
.dash-kpi-cell:last-child { border-bottom: 0; }
@media (min-width: 600px) and (max-width: 1119px) {
    .dash-kpi-cell:nth-child(odd) { border-right: 1px solid var(--fl-border); }
    .dash-kpi-cell:nth-child(n+3) { border-bottom: 0; }
}
@media (min-width: 1120px) {
    .dash-kpi-cell {
        border-bottom: 0;
        border-right: 1px solid var(--fl-border);
    }
    .dash-kpi-cell:last-child { border-right: 0; }
}
a.dash-kpi-cell:hover:not(.is-hero) {
    background: color-mix(in srgb, var(--fl-sunken) 46%, var(--fl-surface));
}
a.dash-kpi-cell:hover .dash-ne-arrow {
    transform: rotate(-45deg) translate(1.5px, -1.5px);
}

/* Hero Card 1 — Soft Ambient Theme-Accent Glow */
.dash-kpi-cell.is-hero {
    background:
        radial-gradient(125% 115% at 96% 100%, color-mix(in srgb, var(--fl-accent) 26%, transparent) 0%, color-mix(in srgb, var(--fl-accent-2) 12%, transparent) 48%, transparent 80%),
        linear-gradient(145deg, var(--fl-surface) 14%, color-mix(in srgb, var(--t-brand) 78%, var(--fl-surface)) 100%);
}
.dark .dash-kpi-cell.is-hero {
    background:
        radial-gradient(130% 120% at 96% 100%, color-mix(in srgb, var(--fl-accent) 46%, transparent) 0%, color-mix(in srgb, var(--fl-accent-2) 22%, transparent) 50%, transparent 82%),
        linear-gradient(148deg, var(--fl-surface) 10%, color-mix(in srgb, var(--fl-accent) 25%, var(--fl-surface)) 100%);
}

.dash-kpi-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    min-width: 0;
}
.dash-kpi-title {
    font-size: 13px;
    font-weight: 500;
    color: var(--fl-text-body);
    letter-spacing: -0.005em;
    min-width: 0;
}
.dash-kpi-cell.is-hero .dash-kpi-title {
    color: var(--fl-text);
    font-weight: 600;
}

.dash-arrow-circle {
    width: 34px;
    height: 34px;
    border-radius: 999px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    border: 1px solid var(--fl-border);
    background: color-mix(in srgb, var(--fl-sunken) 52%, var(--fl-surface));
    color: var(--fl-text);
    transition: background-color 0.16s ease, border-color 0.16s ease, transform 0.16s ease;
}
a.dash-kpi-cell:hover .dash-arrow-circle:not(.is-solid) {
    border-color: color-mix(in srgb, var(--fl-accent) 45%, var(--fl-border));
    background: color-mix(in srgb, var(--fl-accent) 12%, var(--fl-surface));
}
.dash-arrow-circle.is-solid {
    background: var(--fl-text);
    border-color: var(--fl-text);
    color: var(--fl-surface);
    box-shadow: 0 6px 16px -6px rgba(0, 0, 0, 0.28);
}

.dash-kpi-metric {
    display: flex;
    align-items: baseline;
    flex-wrap: wrap;
    gap: 8px 10px;
    min-width: 0;
}
.dash-kpi-num {
    font-size: 40px;
    font-weight: 600;
    line-height: 1;
    letter-spacing: -0.035em;
    color: var(--fl-text);
}
.dash-kpi-sub {
    font-size: 12px;
    font-weight: 500;
    color: var(--fl-text-sub);
    line-height: 1.35;
}
.dash-kpi-cell.is-hero .dash-kpi-sub {
    color: var(--fl-text-body);
}

/* 2) Lower 2-Column Executive Workspace (Left 6 / Right 6) */
.dash-main-workspace {
    display: grid;
    grid-template-columns: 1fr;
}
.dash-left-col,
.dash-right-col {
    min-width: 0;
}
@media (min-width: 1024px) {
    .dash-main-workspace {
        grid-template-columns: repeat(12, minmax(0, 1fr));
    }
    .dash-left-col {
        grid-column: span 6 / span 6;
        border-right: 1px solid var(--fl-border);
    }
    .dash-right-col {
        grid-column: span 6 / span 6;
    }
}
@media (max-width: 1023px) {
    .dash-left-col {
        border-bottom: 1px solid var(--fl-border);
    }
}

.dash-panel-pad {
    padding: 22px 24px;
}
@media (max-width: 480px) {
    .dash-panel-pad {
        padding: 18px 16px;
    }
    .dash-kpi-cell {
        padding: 18px 18px;
    }
}

.dash-panel-hdr {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
}
.dash-panel-title {
    margin: 0;
    font-size: 17px;
    font-weight: 600;
    color: var(--fl-text);
    letter-spacing: -0.01em;
}

/* Rounded Pill Select / Button */
.dash-pill-select,
.dash-pill-link {
    height: 34px;
    max-width: 100%;
    border-radius: 999px;
    border: 1px solid var(--border);
    background: color-mix(in srgb, var(--sunken) 52%, var(--surface));
    color: var(--ink-strong);
    font-size: 12px;
    font-weight: 500;
    font-family: inherit;
    transition: border-color 0.15s ease, background-color 0.15s ease;
}
.dash-pill-select {
    padding: 0 28px 0 13px;
    cursor: pointer;
    outline: none;
}
.dash-pill-select:hover,
.dash-pill-select:focus,
.dash-pill-link:hover {
    border-color: color-mix(in srgb, var(--from) 48%, var(--border));
    background: color-mix(in srgb, var(--from) 10%, var(--surface));
}
.dash-pill-link {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 0 13px;
    text-decoration: none;
}

/* Segmented Status Filter Pills with Circular Count Badges */
.dash-status-pills {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 7px;
    margin-top: 16px;
}
.dash-filter-pill {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    height: 34px;
    padding: 0 5px 0 13px;
    border-radius: 999px;
    border: 1px solid var(--border);
    background: transparent;
    color: var(--ink);
    font-size: 12.5px;
    font-weight: 500;
    font-family: inherit;
    cursor: pointer;
    transition: all 0.16s ease;
    user-select: none;
}
.dash-filter-pill:hover:not(.is-active) {
    border-color: color-mix(in srgb, var(--from) 42%, var(--border));
    background: color-mix(in srgb, var(--sunken) 60%, transparent);
    color: var(--ink-strong);
}
.dash-filter-badge {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 24px;
    height: 24px;
    padding: 0 6px;
    border-radius: 999px;
    background: color-mix(in srgb, var(--from) 14%, var(--sunken));
    color: var(--ink-strong);
    font-size: 11px;
    font-weight: 700;
    line-height: 1;
    transition: all 0.16s ease;
}
.dark .dash-filter-badge {
    background: var(--ink-strong);
    color: var(--page);
}
.dash-filter-pill.is-active {
    background: var(--ink-strong);
    border-color: var(--ink-strong);
    color: var(--surface);
    font-weight: 600;
    box-shadow: 0 6px 16px -8px rgba(0, 0, 0, 0.32);
}
.dash-filter-pill.is-active .dash-filter-badge {
    background: var(--surface);
    color: var(--ink-strong);
}
.dark .dash-filter-pill.is-active .dash-filter-badge {
    background: var(--page);
    color: var(--ink-strong);
}

/* Minimalist Supply-Chain Domain Table */
.dash-cat-head {
    display: grid;
    grid-template-columns: minmax(0, 1.85fr) 88px 64px 104px;
    align-items: center;
    gap: 10px;
    padding: 16px 12px 10px;
    border-bottom: 1px solid color-mix(in srgb, var(--fl-border) 75%, transparent);
    font-size: 11.5px;
    font-weight: 500;
    color: var(--fl-text-sub);
}
.dash-cat-rows {
    max-height: 452px;
    overflow-y: auto;
    padding-top: 4px;
}
.dash-cat-row {
    display: grid;
    grid-template-columns: minmax(0, 1.85fr) 88px 64px 104px;
    align-items: center;
    gap: 10px;
    padding: 10px 12px;
    margin: 2px 0;
    border-radius: 13px;
    border: 1px solid transparent;
    border-bottom-color: color-mix(in srgb, var(--fl-border) 52%, transparent);
    color: var(--fl-text);
    text-decoration: none;
    transition: background 0.16s ease, border-color 0.16s ease, box-shadow 0.16s ease;
}
.dash-cat-row:last-child {
    border-bottom-color: transparent;
}
.dash-cat-row:hover,
.dash-cat-row.is-active {
    background: linear-gradient(90deg,
        color-mix(in srgb, var(--fl-accent) 7%, var(--fl-surface)) 0%,
        color-mix(in srgb, var(--fl-accent) 20%, var(--fl-surface)) 54%,
        color-mix(in srgb, var(--fl-accent) 11%, var(--fl-surface)) 100%);
    border-color: color-mix(in srgb, var(--fl-accent) 30%, transparent);
    box-shadow: 0 8px 20px -12px color-mix(in srgb, var(--fl-accent) 42%, transparent);
}
.dark .dash-cat-row:hover,
.dark .dash-cat-row.is-active {
    background: linear-gradient(90deg,
        color-mix(in srgb, var(--fl-accent) 10%, var(--fl-surface)) 0%,
        color-mix(in srgb, var(--fl-accent) 28%, var(--fl-surface)) 55%,
        color-mix(in srgb, var(--fl-accent) 16%, var(--fl-surface)) 100%);
    border-color: color-mix(in srgb, var(--fl-accent) 36%, transparent);
}

.dash-cat-icon {
    width: 30px;
    height: 30px;
    border-radius: 9px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    font-size: 12px;
    background: color-mix(in srgb, var(--fl-accent) 11%, var(--fl-sunken));
    color: var(--heading, var(--fl-accent));
    border: 1px solid color-mix(in srgb, var(--fl-accent) 18%, transparent);
}
.dash-cat-row.is-active .dash-cat-icon,
.dash-cat-row:hover .dash-cat-icon {
    background: color-mix(in srgb, var(--fl-accent) 22%, var(--fl-surface));
    border-color: color-mix(in srgb, var(--fl-accent) 38%, transparent);
}

.dash-slim-track {
    width: 36px;
    height: 4px;
    border-radius: 999px;
    background: color-mix(in srgb, var(--fl-border) 88%, transparent);
    overflow: hidden;
    flex-shrink: 0;
}
.dash-slim-fill {
    height: 100%;
    border-radius: 999px;
    background: var(--fl-accent);
}

.dash-state-pill {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    height: 27px;
    max-width: 100%;
    padding: 0 9px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 600;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.dash-state-pill.is-soft {
    background: color-mix(in srgb, var(--fl-accent) 20%, var(--fl-surface));
    color: var(--fl-text);
    border: 1px solid color-mix(in srgb, var(--fl-accent) 34%, transparent);
}
.dark .dash-state-pill.is-soft {
    background: color-mix(in srgb, var(--fl-accent) 34%, var(--fl-surface));
    color: var(--fl-text);
    border-color: color-mix(in srgb, var(--fl-accent) 48%, transparent);
}
.dash-state-pill.is-quiet {
    background: color-mix(in srgb, var(--fl-sunken) 78%, var(--fl-surface));
    color: var(--fl-text-body);
    border: 1px solid var(--fl-border);
}

@media (max-width: 639px) {
    .dash-cat-head,
    .dash-cat-row {
        grid-template-columns: minmax(0, 1.65fr) 44px 46px 86px;
        gap: 6px;
        padding-left: 8px;
        padding-right: 8px;
    }
    .dash-slim-track { display: none; }
}

/* Right Top Panel — Ambient Vertical Column Chart */
.dash-chart-surface {
    padding: 22px 24px 18px;
    border-bottom: 1px solid var(--fl-border);
    background:
        radial-gradient(95% 92% at 68% 100%, color-mix(in srgb, var(--fl-accent) 22%, transparent) 0%, color-mix(in srgb, var(--fl-accent-2) 10%, transparent) 54%, transparent 84%),
        linear-gradient(180deg, var(--fl-surface) 0%, color-mix(in srgb, var(--t-brand) 52%, var(--fl-surface)) 100%);
}
.dark .dash-chart-surface {
    background:
        radial-gradient(96% 94% at 68% 100%, color-mix(in srgb, var(--fl-accent) 40%, transparent) 0%, color-mix(in srgb, var(--fl-accent-2) 18%, transparent) 55%, transparent 85%),
        linear-gradient(180deg, var(--fl-surface) 0%, color-mix(in srgb, var(--fl-accent) 19%, var(--fl-surface)) 100%);
}
@media (max-width: 480px) {
    .dash-chart-surface {
        padding: 18px 16px 14px;
    }
}

.pm-chart-stage {
    position: relative;
    width: 100%;
    height: 268px;
}
.pm-chart-empty {
    position: absolute;
    inset: 0;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    text-align: center;
    padding: 16px;
    border-radius: 14px;
    background: color-mix(in srgb, var(--fl-surface) 78%, transparent);
    backdrop-filter: blur(4px);
}
.pm-chart-empty[hidden] {
    display: none;
}

/* Right Bottom Panel — 2x2 Minimalist Operations & Readiness Grid */
.dash-ops-surface {
    padding: 20px 24px 22px;
    background: var(--fl-surface);
}
@media (max-width: 480px) {
    .dash-ops-surface {
        padding: 18px 16px 20px;
    }
}
.dash-ops-grid {
    display: grid;
    grid-template-columns: 1fr;
    gap: 4px 24px;
    margin-top: 12px;
}
@media (min-width: 600px) {
    .dash-ops-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}
.dash-ops-item {
    display: flex;
    align-items: center;
    gap: 12px;
    min-width: 0;
    padding: 12px 6px;
    border-bottom: 1px solid color-mix(in srgb, var(--fl-border) 68%, transparent);
    color: var(--fl-text);
    text-decoration: none;
    transition: background-color 0.15s ease, border-color 0.15s ease;
    border-radius: 10px 10px 0 0;
}
a.dash-ops-item:hover {
    background: color-mix(in srgb, var(--fl-sunken) 48%, transparent);
}
a.dash-ops-item:hover .dash-ne-arrow {
    transform: rotate(-45deg) translate(1.5px, -1.5px);
}
.dash-ops-avatar {
    width: 38px;
    height: 38px;
    border-radius: 999px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    background: color-mix(in srgb, var(--fl-accent) 13%, var(--fl-sunken));
    border: 1px solid color-mix(in srgb, var(--fl-accent) 22%, var(--fl-border));
    color: var(--heading, var(--fl-accent));
    font-size: 13px;
}

/* Section 2 — Accessible Modules Bento Directory (from navTree()) */
.pm-dir-bento {
    border-radius: 20px;
    border: 1px solid var(--border);
    background: var(--surface);
    box-shadow: var(--shadow-card);
    overflow: hidden;
}
.pm-dir-head {
    padding: 18px 24px 14px;
    border-bottom: 1px solid var(--border);
}
.pm-dir-grid {
    display: grid;
    grid-template-columns: 1fr;
}
@media (min-width: 640px) {
    .pm-dir-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (min-width: 1024px) {
    .pm-dir-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
}
.pm-dir-item {
    display: flex;
    align-items: center;
    gap: 12px;
    min-width: 0;
    padding: 15px 22px;
    color: var(--ink-strong);
    text-decoration: none;
    border-bottom: 1px solid color-mix(in srgb, var(--border) 72%, transparent);
    border-right: 1px solid color-mix(in srgb, var(--border) 72%, transparent);
    transition: background-color 0.16s ease;
}
.pm-dir-item[hidden] {
    display: none;
}
.pm-dir-item:hover {
    background: color-mix(in srgb, var(--from) 8%, var(--surface));
}
.pm-dir-item:hover .dash-ne-arrow {
    transform: rotate(-45deg) translate(1.5px, -1.5px);
}
@media (max-width: 480px) {
    .pm-dir-head { padding: 16px; }
    .pm-dir-item { padding: 14px 16px; border-right: 0; }
}
</style>

<div class="pm-th space-y-6 max-w-7xl mx-auto">
    <!-- Top Bar: Clean Breadcrumb + Compact Fiscal Year Switcher & Thai BE Timestamp -->
    <div class="flex flex-wrap items-center justify-between gap-2">
        <?php echo renderBreadcrumb([
            ['label' => 'หน้าแรก', 'href' => publicUrl('index')],
            ['label' => 'ระบบพัสดุ'],
        ]); ?>

        <div class="flex flex-wrap items-center gap-2.5 min-w-0">
            <form method="POST" action="<?php echo h(publicUrl('pm/index')); ?>" class="inline-flex items-center gap-2 min-w-0" onsubmit="var s=this.querySelector('select'); if(s) s.classList.add('opacity-70');">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="switch_fy">
                <label for="pmFyPicker" class="text-xs fl-t-sub whitespace-nowrap">ปีงบที่ดู</label>
                <select name="fiscal_year_id" id="pmFyPicker" onchange="this.form.submit()" class="dash-pill-select pm-num">
                    <?php foreach ($fyList as $fy): ?>
                    <option value="<?php echo (int)$fy['id']; ?>" <?php echo ((int)$fy['id'] === $viewingFyId) ? 'selected' : ''; ?>>
                        ปีงบ <?php echo h((string)$fy['year_be']); ?><?php echo ((int)$fy['is_current'] === 1) ? ' (ปัจจุบัน)' : ''; ?>
                    </option>
                    <?php endforeach; ?>
                </select>
                <noscript><button type="submit" class="dash-pill-link">เปลี่ยน</button></noscript>
            </form>
            <span class="text-xs fl-t-sub pm-num hidden sm:inline">
                ข้อมูล ณ <?php echo h(thaiDate(date('Y-m-d H:i:s'), true)); ?>
            </span>
        </div>
    </div>

    <?php if ($isOtherYear): ?>
    <div class="fl-flash fl-flash-warn" role="alert">
        <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
        <div>
            <p class="font-semibold">
                กำลังดูข้อมูลปีงบประมาณ <span class="pm-num"><?php echo $viewingFy !== null ? h((string)$viewingFy['year_be']) : '-'; ?></span>
                ซึ่งไม่ใช่ปีปัจจุบันของระบบ
                (<span class="pm-num"><?php echo $currentFy !== null ? h((string)$currentFy['year_be']) : '-'; ?></span>)
            </p>
            <p class="text-sm mt-0.5">ข้อมูลที่บันทึกใหม่จะยังคงอ้างอิงปีงบประมาณปัจจุบันของระบบตามปกติ หน้านี้เปลี่ยนเฉพาะมุมมองการแสดงผลของคุณ</p>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($errorMsg !== null): ?>
        <?php echo renderFlash('bad', $errorMsg); ?>
    <?php endif; ?>

    <?php if ($hasExecBento): ?>
    <!-- SECTION 1 — Executive Procurement, Contract, Asset & Inventory Bento Workspace -->
    <section class="dash-exec-bento" aria-label="ภาพรวมระบบพัสดุ จัดซื้อจัดจ้าง สัญญา คลังวัสดุ และครุภัณฑ์">
        <?php if (!empty($topKpis)): ?>
        <!-- Top Executive KPI Strip -->
        <div class="dash-kpi-strip">
            <?php foreach ($topKpis as $kpi):
                $kTag  = $kpi['href'] !== null ? 'a' : 'div';
                $kAttr = $kpi['href'] !== null ? (' href="' . h($kpi['href']) . '"') : '';
                $kCls  = 'dash-kpi-cell' . ($kpi['hero'] ? ' is-hero' : '');
            ?>
            <<?php echo $kTag . $kAttr; ?> class="<?php echo $kCls; ?>">
                <div class="dash-kpi-top">
                    <span class="dash-kpi-title"><?php echo h($kpi['title']); ?></span>
                    <span class="dash-arrow-circle<?php echo $kpi['hero'] ? ' is-solid' : ''; ?>" aria-hidden="true">
                        <i class="fa-solid fa-arrow-right dash-ne-arrow"></i>
                    </span>
                </div>
                <div class="dash-kpi-metric">
                    <strong class="dash-kpi-num pm-num"><?php echo h($kpi['value']); ?></strong>
                    <span class="dash-kpi-sub pm-num"><?php echo h($kpi['sub']); ?></span>
                </div>
            </<?php echo $kTag; ?>>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <?php if (!empty($pmDomains) || !empty($opsTiles)): ?>
        <!-- Main 2-Column Executive Workspace (Left 6 Cols / Right 6 Cols) -->
        <div class="dash-main-workspace">
            <?php if (!empty($pmDomains)): ?>
            <!-- Left Panel: Interactive Supply-Chain Pipeline & Domains -->
            <div class="dash-left-col dash-panel-pad">
                <div class="dash-panel-hdr">
                    <h2 class="dash-panel-title">ภาพรวมงานพัสดุแยกตามสายงาน</h2>
                    <div>
                        <label for="pmDomainSort" class="sr-only">เรียงลำดับสายงานพัสดุ</label>
                        <select id="pmDomainSort" class="dash-pill-select">
                            <option value="workflow">เรียงตามลำดับสายงาน</option>
                            <option value="count_desc">จำนวนรายการมากสุด</option>
                            <option value="pending_desc">รอดำเนินการสูงสุด</option>
                        </select>
                    </div>
                </div>

                <div class="dash-status-pills" id="pmDomainPills" role="tablist" aria-label="กรองตามกลุ่มสายงานพัสดุ">
                    <button type="button" class="dash-filter-pill is-active" data-group-key="all" role="tab" aria-selected="true">
                        <span>ทั้งหมด</span>
                        <span class="dash-filter-badge pm-num"><?php echo count($pmDomains); ?></span>
                    </button>
                    <button type="button" class="dash-filter-pill" data-group-key="procurement" role="tab" aria-selected="false">
                        <span>จัดซื้อและสัญญา</span>
                        <span class="dash-filter-badge pm-num"><?php echo number_format($procGroupCount); ?></span>
                    </button>
                    <button type="button" class="dash-filter-pill" data-group-key="stock_asset" role="tab" aria-selected="false">
                        <span>คลังและครุภัณฑ์</span>
                        <span class="dash-filter-badge pm-num"><?php echo number_format($stockAssetCount); ?></span>
                    </button>
                    <button type="button" class="dash-filter-pill" data-group-key="has_pending" role="tab" aria-selected="false">
                        <span>รอดำเนินการ</span>
                        <span class="dash-filter-badge pm-num"><?php echo number_format($pendingActionCount); ?></span>
                    </button>
                </div>

                <div class="dash-cat-head">
                    <span>สายงานพัสดุ</span>
                    <span>ความคืบหน้า</span>
                    <span class="text-right" id="pmColCountLabel">รายการ</span>
                    <span class="text-right">สถานะเด่น</span>
                </div>
                <div id="pmDomainRows" class="dash-cat-rows scroll-clean"></div>
            </div>
            <?php endif; ?>

            <!-- Right Column: Single-Accent Vertical Gradient Column Chart + 2x2 Readiness & Quick-Actions Grid -->
            <div class="dash-right-col flex flex-col justify-between">
                <?php if (!empty($pmDomains)): ?>
                <!-- Right Top: Single-Accent Vertical Column Chart -->
                <div class="dash-chart-surface">
                    <div class="dash-panel-hdr mb-2">
                        <div>
                            <h2 class="dash-panel-title">กราฟปริมาณงานพัสดุรายสายงาน</h2>
                            <p class="text-xs fl-t-sub mt-0.5 pm-num" id="pmChartCaption">
                                ปีงบประมาณ <?php echo h($viewingYearLabel); ?> · รวม <?php echo number_format($totalDomainItems); ?> รายการ
                            </p>
                        </div>
                        <div>
                            <label for="pmChartMetric" class="sr-only">ตัวชี้วัดบนกราฟ</label>
                            <select id="pmChartMetric" class="dash-pill-select">
                                <option value="count">จำนวนรายการ</option>
                                <option value="amount">มูลค่า/วงเงิน (บาท)</option>
                                <option value="ready_pct">% ความพร้อม/คืบหน้า</option>
                            </select>
                        </div>
                    </div>

                    <div class="pm-chart-stage">
                        <canvas id="pmDomainChart" aria-label="กราฟแท่งแนวตั้งแสดงปริมาณงานและงบประมาณรายสายงานพัสดุ" role="img"></canvas>
                        <div id="pmChartEmptyOverlay" class="pm-chart-empty" hidden>
                            <i class="fa-solid fa-chart-simple text-xl fl-t-sub mb-2"></i>
                            <p class="text-xs font-semibold fl-t-strong" id="pmChartEmptyTitle">ยังไม่มีตัวเลขในมุมมองนี้สำหรับปีงบที่เลือก</p>
                            <button type="button" id="pmChartResetBtn" class="dash-pill-link mt-2.5 cursor-pointer">
                                <span>สลับดูตามจำนวนรายการ</span>
                            </button>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <?php if (!empty($opsTiles)): ?>
                <!-- Right Bottom: 2x2 Minimalist Readiness & Governance Grid -->
                <div class="dash-ops-surface">
                    <div class="dash-panel-hdr">
                        <h3 class="dash-panel-title">ความพร้อมข้อมูลหลัก &amp; ธรรมาภิบาล</h3>
                        <?php if ($canSysManage): ?>
                        <a href="<?php echo h(publicUrl('pm/settings/master')); ?>" class="dash-pill-link">
                            <span>จัดการข้อมูลหลัก</span>
                            <i class="fa-solid fa-arrow-right dash-ne-arrow" aria-hidden="true"></i>
                        </a>
                        <?php elseif ($canAuditView): ?>
                        <a href="<?php echo h(publicUrl('pm/report/audit')); ?>" class="dash-pill-link">
                            <span>ชุดตรวจ สตง.</span>
                            <i class="fa-solid fa-arrow-right dash-ne-arrow" aria-hidden="true"></i>
                        </a>
                        <?php endif; ?>
                    </div>

                    <div class="dash-ops-grid">
                        <?php foreach ($opsTiles as $tile):
                            $tTag  = $tile['href'] !== null ? 'a' : 'div';
                            $tAttr = $tile['href'] !== null ? (' href="' . h($tile['href']) . '"') : '';
                        ?>
                        <<?php echo $tTag . $tAttr; ?> class="dash-ops-item">
                            <span class="dash-ops-avatar" aria-hidden="true">
                                <i class="<?php echo h($tile['icon']); ?>"></i>
                            </span>
                            <div class="flex-1 min-w-0">
                                <p class="text-xs font-semibold fl-t-strong truncate"><?php echo h($tile['title']); ?></p>
                                <p class="text-xs fl-t-sub truncate pm-num mt-0.5"><?php echo h($tile['sub']); ?></p>
                            </div>
                            <i class="fa-solid fa-arrow-right dash-ne-arrow fl-t-sub flex-shrink-0" aria-hidden="true"></i>
                        </<?php echo $tTag; ?>>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <!-- SECTION 2 — Accessible Modules Directory (Strictly RBAC-filtered via navTree()) -->
    <section class="pm-dir-bento" aria-label="เมนูระบบพัสดุที่เปิดใช้งานตามสิทธิ์ของคุณ">
        <div class="pm-dir-head">
            <div class="dash-panel-hdr">
                <div>
                    <h2 class="dash-panel-title">ทางลัดเข้าสู่ระบบงานพัสดุตามสิทธิ์</h2>
                    <p class="text-xs fl-t-sub mt-0.5 pm-num">
                        เปิดใช้งาน <?php echo number_format(count($enabledLinks)); ?> หน้า · <?php echo h($GLOBALS['hospitalName'] ?? ''); ?>
                    </p>
                </div>
            </div>

            <?php if (!empty($enabledLinks)): ?>
            <div class="dash-status-pills" id="pmNavFilterPills" role="tablist" aria-label="กรองเมนูตามหมวดระบบงาน">
                <button type="button" class="dash-filter-pill is-active" data-mod-filter="all" role="tab" aria-selected="true">
                    <span>ทั้งหมด</span>
                    <span class="dash-filter-badge pm-num"><?php echo number_format($enabledModuleCounts['all']); ?></span>
                </button>
                <?php foreach (['inventory', 'asset', 'procurement', 'contract', 'document', 'report', 'system'] as $modKey):
                    if (empty($enabledModuleCounts[$modKey])) continue;
                ?>
                <button type="button" class="dash-filter-pill" data-mod-filter="<?php echo h($modKey); ?>" role="tab" aria-selected="false">
                    <span><?php echo h($moduleLabels[$modKey] ?? $modKey); ?></span>
                    <span class="dash-filter-badge pm-num"><?php echo number_format($enabledModuleCounts[$modKey]); ?></span>
                </button>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>

        <?php if (empty($enabledLinks)): ?>
        <div class="fl-empty py-10 text-center">
            <i class="fa-solid fa-circle-info text-2xl fl-t-sub mb-2 block"></i>
            <p class="text-sm font-semibold fl-t-strong">ยังไม่มีหน้าที่เข้าถึงได้</p>
            <p class="text-xs fl-t-sub mt-1">ยังไม่มีหน้าใดในระบบพัสดุที่บัญชีของคุณมีสิทธิ์เข้าถึงในขณะนี้</p>
        </div>
        <?php else: ?>
        <div class="pm-dir-grid" id="pmNavDirectoryGrid">
            <?php foreach ($enabledLinks as $link):
                $modKey  = (string)($link['module'] ?? 'core');
                $modTh   = $moduleLabels[$modKey] ?? $modKey;
                $linkUrl = publicUrl((string)$link['url']);
            ?>
            <a href="<?php echo h($linkUrl); ?>" class="pm-dir-item" data-mod="<?php echo h($modKey); ?>">
                <span class="dash-ops-avatar" aria-hidden="true">
                    <i class="<?php echo h((string)$link['icon']); ?>"></i>
                </span>
                <div class="flex-1 min-w-0">
                    <p class="text-sm font-semibold fl-t-strong truncate"><?php echo h((string)$link['label_th']); ?></p>
                    <p class="text-xs fl-t-sub truncate mt-0.5"><?php echo h($modTh); ?></p>
                </div>
                <i class="fa-solid fa-arrow-right dash-ne-arrow fl-t-sub flex-shrink-0" aria-hidden="true"></i>
            </a>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </section>
</div>

<script src="<?php echo h(publicUrl('assets/js/chart.umd.min.js')); ?>?v=<?php echo file_exists(__DIR__ . '/../assets/js/chart.umd.min.js') ? filemtime(__DIR__ . '/../assets/js/chart.umd.min.js') : '1'; ?>"></script>
<script>
(function() {
    var rawItems = <?php echo json_encode($pmDomains, JSON_UNESCAPED_UNICODE); ?>;
    var viewingYearLabel = <?php echo json_encode($viewingYearLabel, JSON_UNESCAPED_UNICODE); ?>;
    if (!rawItems || !rawItems.length) return;

    var activeGroupKey = 'all';
    var activeSortMode = 'workflow';
    var activeMetric   = 'count';
    var activeSlug     = '';
    var visibleItems   = rawItems.slice();
    var domainChart    = null;

    function escHtml(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function parseRgbTuple(colorStr) {
        var s = String(colorStr || '').trim();
        var hex6 = s.match(/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i);
        if (hex6) {
            return [parseInt(hex6[1], 16), parseInt(hex6[2], 16), parseInt(hex6[3], 16)];
        }
        var hex3 = s.match(/^#([0-9a-f])([0-9a-f])([0-9a-f])$/i);
        if (hex3) {
            return [parseInt(hex3[1] + hex3[1], 16), parseInt(hex3[2] + hex3[2], 16), parseInt(hex3[3] + hex3[3], 16)];
        }
        var rgbm = s.match(/rgba?\(\s*(\d+)[\s,]+(\d+)[\s,]+(\d+)/i);
        if (rgbm) {
            return [parseInt(rgbm[1], 10), parseInt(rgbm[2], 10), parseInt(rgbm[3], 10)];
        }
        return [20, 98, 107];
    }

    function toRgba(rgb, alpha) {
        return 'rgba(' + rgb[0] + ', ' + rgb[1] + ', ' + rgb[2] + ', ' + alpha + ')';
    }

    function readThemeTokens() {
        var isDark = document.documentElement.classList.contains('dark');
        var cs = getComputedStyle(document.documentElement);
        var accent  = (cs.getPropertyValue('--from')       || (isDark ? '#7EC4C8' : '#14626B')).trim();
        var accent2 = (cs.getPropertyValue('--to')         || (isDark ? '#88BBAE' : '#2B6E63')).trim();
        var strong  = (cs.getPropertyValue('--ink-strong') || (isDark ? '#F2FAFA' : '#08292E')).trim();
        var subtle  = (cs.getPropertyValue('--ink-subtle') || (isDark ? '#82A7AB' : '#5D7B82')).trim();
        var border  = (cs.getPropertyValue('--border')     || (isDark ? '#21464F' : '#D5E6E8')).trim();
        var surface = (cs.getPropertyValue('--surface')    || (isDark ? '#0E2227' : '#FFFFFF')).trim();
        return {
            isDark:     isDark,
            accent:     accent,
            accent2:    accent2,
            accentRgb:  parseRgbTuple(accent),
            accent2Rgb: parseRgbTuple(accent2),
            borderRgb:  parseRgbTuple(border),
            inkStrong:  strong,
            inkSubtle:  subtle,
            surface:    surface
        };
    }

    function formatBahtCompact(v) {
        var n = Number(v || 0);
        if (n >= 1000000) return (n / 1000000).toFixed(2) + ' ลบ.';
        if (n >= 1000) return Math.round(n).toLocaleString() + ' บ.';
        return n.toLocaleString() + ' บ.';
    }

    function getMetricValue(item) {
        if (activeMetric === 'amount') return Number(item.amount || 0);
        if (activeMetric === 'ready_pct') return Number(item.ready_pct || 0);
        if (activeGroupKey === 'has_pending') return Number(item.pending || 0);
        return Number(item.count || 0);
    }

    function pickPeakSlug() {
        if (!visibleItems.length) return '';
        var best = visibleItems[0];
        var bestVal = getMetricValue(best);
        for (var i = 1; i < visibleItems.length; i++) {
            var v = getMetricValue(visibleItems[i]);
            if (v > bestVal) {
                bestVal = v;
                best = visibleItems[i];
            }
        }
        return best.slug;
    }

    function filterAndSortItems() {
        var filtered = rawItems.filter(function(it) {
            if (activeGroupKey === 'procurement') return it.group === 'procurement';
            if (activeGroupKey === 'stock_asset') return it.group === 'stock_asset';
            if (activeGroupKey === 'has_pending') return Number(it.pending || 0) > 0;
            return true;
        });
        if (!filtered.length) {
            filtered = rawItems.slice();
        }

        if (activeSortMode === 'count_desc') {
            filtered.sort(function(a, b) {
                var diff = getMetricValue(b) - getMetricValue(a);
                return diff !== 0 ? diff : (b.count - a.count);
            });
        } else if (activeSortMode === 'pending_desc') {
            filtered.sort(function(a, b) {
                if (b.pending !== a.pending) return b.pending - a.pending;
                return b.count - a.count;
            });
        }

        visibleItems = filtered;
        if (!activeSlug || !visibleItems.some(function(x) { return x.slug === activeSlug; })) {
            activeSlug = pickPeakSlug();
        }
    }

    function renderDomainRows() {
        var wrap = document.getElementById('pmDomainRows');
        if (!wrap) return;
        var colLbl = document.getElementById('pmColCountLabel');
        if (colLbl) {
            colLbl.textContent = activeGroupKey === 'has_pending' ? 'รอดำเนินการ' : 'รายการ';
        }

        wrap.innerHTML = visibleItems.map(function(item) {
            var numVal = activeGroupKey === 'has_pending' ? Number(item.pending || 0) : Number(item.count || 0);
            var rPct   = Math.round(Number(item.ready_pct || 0));
            var isAct  = (item.slug === activeSlug);
            var hasUrl = Boolean(item.url);
            var tag    = hasUrl ? 'a' : 'div';
            var hrefAt = hasUrl ? (' href="' + escHtml(item.url) + '"') : '';
            var pillCls = item.badge_soft ? 'is-soft' : 'is-quiet';

            return '<' + tag + hrefAt + ' class="dash-cat-row' + (isAct ? ' is-active' : '') + '" data-slug="' + escHtml(item.slug) + '">'
                + '<div class="flex items-center gap-2.5 min-w-0">'
                +   '<span class="dash-cat-icon" aria-hidden="true"><i class="fa-solid ' + escHtml(item.icon) + '"></i></span>'
                +   '<span class="text-xs font-semibold fl-t-strong truncate" title="' + escHtml(item.label) + '">' + escHtml(item.label) + '</span>'
                + '</div>'
                + '<div class="flex items-center gap-2 pm-num">'
                +   '<span class="dash-slim-track" aria-hidden="true"><span class="dash-slim-fill" style="display:block;width:' + Math.max(4, Math.min(100, rPct)) + '%"></span></span>'
                +   '<span class="text-xs fl-t-sub">' + rPct + '%</span>'
                + '</div>'
                + '<div class="text-right text-xs font-bold fl-t-strong pm-num">' + numVal.toLocaleString() + '</div>'
                + '<div class="text-right min-w-0"><span class="dash-state-pill ' + pillCls + ' pm-num">' + escHtml(item.badge_text) + '</span></div>'
                + '</' + tag + '>';
        }).join('');

        wrap.querySelectorAll('.dash-cat-row').forEach(function(row) {
            row.addEventListener('mouseenter', function() {
                setActiveDomain(row.getAttribute('data-slug') || '');
            });
        });
    }

    function syncRowHighlightOnly() {
        var wrap = document.getElementById('pmDomainRows');
        if (!wrap) return;
        wrap.querySelectorAll('.dash-cat-row').forEach(function(row) {
            row.classList.toggle('is-active', row.getAttribute('data-slug') === activeSlug);
        });
    }

    function setActiveDomain(slug) {
        if (!slug || slug === activeSlug) return;
        activeSlug = slug;
        syncRowHighlightOnly();
        if (domainChart) {
            domainChart.update('none');
        }
    }

    function updateChartCaption() {
        var cap = document.getElementById('pmChartCaption');
        if (!cap) return;
        if (activeMetric === 'amount') {
            var sumAmt = visibleItems.reduce(function(acc, x) { return acc + Number(x.amount || 0); }, 0);
            cap.textContent = 'ปีงบประมาณ ' + viewingYearLabel + ' · มูลค่ารวม ' + formatBahtCompact(sumAmt);
        } else if (activeMetric === 'ready_pct') {
            cap.textContent = 'อัตราความพร้อมและความคืบหน้ารายสายงาน (%)';
        } else {
            var sumCnt = visibleItems.reduce(function(acc, x) { return acc + getMetricValue(x); }, 0);
            cap.textContent = 'ปีงบประมาณ ' + viewingYearLabel + ' · รวม ' + sumCnt.toLocaleString() + ' รายการ';
        }
    }

    var floatingCalloutPlugin = {
        id: 'pmFloatingCallout',
        afterDatasetsDraw: function(chart) {
            var vals = chart.data.datasets[0] ? chart.data.datasets[0].data : [];
            var maxVal = vals.reduce(function(m, v) { return Math.max(m, Number(v || 0)); }, 0);
            if (maxVal <= 0) return;

            var idx = visibleItems.findIndex(function(x) { return x.slug === activeSlug; });
            if (idx < 0) idx = 0;
            var meta = chart.getDatasetMeta(0);
            if (!meta || !meta.data || !meta.data[idx]) return;

            var bar = meta.data[idx];
            var item = visibleItems[idx];
            if (!item) return;

            var val = getMetricValue(item);
            var text = activeMetric === 'amount'
                ? formatBahtCompact(val)
                : (activeMetric === 'ready_pct' ? (Math.round(val) + '% คืบหน้า') : (Number(val).toLocaleString() + ' รายการ'));

            var tk = readThemeTokens();
            var ctx = chart.ctx;
            var area = chart.chartArea;
            ctx.save();

            ctx.font = '600 11.5px "IBM Plex Sans Thai", "Inter", system-ui, sans-serif';
            var textW = ctx.measureText(text).width;
            var padX = 12;
            var pillW = Math.ceil(textW + padX * 2);
            var pillH = 26;
            var radius = 13;
            var triH = 5;

            var tipX = bar.x;
            var pillBottom = Math.max(area.top + pillH + 2, bar.y - 9);
            var pillTop = pillBottom - pillH;
            var halfW = pillW / 2;
            var centerX = Math.max(area.left + halfW + 2, Math.min(area.right - halfW - 2, tipX));
            var leftX = centerX - halfW;

            var pillBg  = tk.isDark ? '#FFFFFF' : tk.inkStrong;
            var pillInk = tk.isDark ? '#071417' : '#FFFFFF';

            ctx.shadowColor = tk.isDark ? 'rgba(0, 0, 0, 0.36)' : 'rgba(8, 41, 46, 0.22)';
            ctx.shadowBlur = 12;
            ctx.shadowOffsetY = 4;
            ctx.fillStyle = pillBg;

            ctx.beginPath();
            ctx.moveTo(leftX + radius, pillTop);
            ctx.lineTo(leftX + pillW - radius, pillTop);
            ctx.quadraticCurveTo(leftX + pillW, pillTop, leftX + pillW, pillTop + radius);
            ctx.lineTo(leftX + pillW, pillBottom - radius);
            ctx.quadraticCurveTo(leftX + pillW, pillBottom, leftX + pillW - radius, pillBottom);

            var triCenter = Math.max(leftX + radius + 5, Math.min(leftX + pillW - radius - 5, tipX));
            ctx.lineTo(triCenter + 5, pillBottom);
            ctx.lineTo(tipX, pillBottom + triH);
            ctx.lineTo(triCenter - 5, pillBottom);

            ctx.lineTo(leftX + radius, pillBottom);
            ctx.quadraticCurveTo(leftX, pillBottom, leftX, pillBottom - radius);
            ctx.lineTo(leftX, pillTop + radius);
            ctx.quadraticCurveTo(leftX, pillTop, leftX + radius, pillTop);
            ctx.closePath();
            ctx.fill();

            ctx.shadowColor = 'transparent';
            ctx.shadowBlur = 0;
            ctx.shadowOffsetY = 0;
            ctx.fillStyle = pillInk;
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            ctx.fillText(text, centerX, pillTop + (pillH / 2) + 0.5);
            ctx.restore();
        }
    };

    function makeBarFill(context) {
        var chart = context.chart;
        var area = chart.chartArea;
        var tk = readThemeTokens();
        var item = visibleItems[context.dataIndex];
        var isActive = item && item.slug === activeSlug;

        if (!area) {
            return isActive ? (tk.isDark ? '#FFFFFF' : tk.accent) : toRgba(tk.accentRgb, 0.36);
        }

        var grad = chart.ctx.createLinearGradient(0, area.top, 0, area.bottom);
        if (isActive) {
            if (tk.isDark) {
                grad.addColorStop(0, '#FFFFFF');
                grad.addColorStop(1, 'rgba(255, 255, 255, 0.90)');
            } else {
                grad.addColorStop(0, tk.accent);
                grad.addColorStop(1, toRgba(tk.accent2Rgb, 0.88));
            }
            return grad;
        }

        if (tk.isDark) {
            grad.addColorStop(0, toRgba(tk.accentRgb, 0.54));
            grad.addColorStop(1, toRgba(tk.accentRgb, 0.16));
        } else {
            grad.addColorStop(0, toRgba(tk.accentRgb, 0.42));
            grad.addColorStop(1, toRgba(tk.accentRgb, 0.13));
        }
        return grad;
    }

    function buildOrUpdateChart() {
        var canvas = document.getElementById('pmDomainChart');
        var emptyEl = document.getElementById('pmChartEmptyOverlay');
        if (!canvas || typeof Chart === 'undefined') return;

        var tk = readThemeTokens();
        var labels = visibleItems.map(function(x) { return x.short_label; });
        var values = visibleItems.map(getMetricValue);
        var maxVal = values.reduce(function(m, v) { return Math.max(m, Number(v || 0)); }, 0);

        updateChartCaption();

        if (emptyEl) {
            emptyEl.hidden = (maxVal > 0);
        }

        if (domainChart) {
            domainChart.data.labels = labels;
            domainChart.data.datasets[0].data = values;
            domainChart.data.datasets[0].backgroundColor = makeBarFill;
            domainChart.options.scales.x.ticks.color = tk.inkSubtle;
            domainChart.options.scales.y.ticks.color = tk.inkSubtle;
            domainChart.options.scales.y.grid.color = toRgba(tk.borderRgb, tk.isDark ? 0.36 : 0.55);
            domainChart.options.scales.y.max = activeMetric === 'ready_pct' ? 100 : undefined;
            domainChart.options.plugins.tooltip.backgroundColor = tk.isDark ? 'rgba(7, 20, 23, 0.95)' : 'rgba(8, 41, 46, 0.95)';
            domainChart.update();
            return;
        }

        domainChart = new Chart(canvas, {
            type: 'bar',
            plugins: [floatingCalloutPlugin],
            data: {
                labels: labels,
                datasets: [{
                    data: values,
                    backgroundColor: makeBarFill,
                    borderRadius: { topLeft: 8, topRight: 8, bottomLeft: 2, bottomRight: 2 },
                    borderSkipped: false,
                    barPercentage: 0.68,
                    categoryPercentage: 0.80,
                    maxBarThickness: 34
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                layout: {
                    padding: { top: 40, right: 6, left: 2, bottom: 0 }
                },
                interaction: { mode: 'index', intersect: false },
                onHover: function(evt, elements) {
                    if (evt && evt.native && evt.native.target) {
                        var hitItem = elements.length ? visibleItems[elements[0].index] : null;
                        evt.native.target.style.cursor = (hitItem && hitItem.url) ? 'pointer' : 'default';
                    }
                    if (elements.length) {
                        var hit = visibleItems[elements[0].index];
                        if (hit) setActiveDomain(hit.slug);
                    }
                },
                onClick: function(evt, elements) {
                    if (!elements.length) return;
                    var item = visibleItems[elements[0].index];
                    if (item && item.url) {
                        window.location.href = item.url;
                    }
                },
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        backgroundColor: tk.isDark ? 'rgba(7, 20, 23, 0.95)' : 'rgba(8, 41, 46, 0.95)',
                        titleColor: '#F8FAFC',
                        bodyColor: '#E2E8F0',
                        footerColor: '#9ED6C8',
                        padding: 11,
                        cornerRadius: 11,
                        displayColors: false,
                        callbacks: {
                            title: function(ctx) {
                                var it = visibleItems[ctx[0].dataIndex];
                                return it ? it.label : ctx[0].label;
                            },
                            label: function(ctx) {
                                var it = visibleItems[ctx.dataIndex];
                                if (!it) return '';
                                var lines = [
                                    'จำนวนรายการ: ' + Number(it.count).toLocaleString() + ' · คืบหน้า ' + Math.round(it.ready_pct) + '%',
                                    'สถานะ: ' + it.badge_text
                                ];
                                if (Number(it.amount || 0) > 0) {
                                    lines.push('มูลค่า/วงเงิน: ' + formatBahtCompact(it.amount));
                                }
                                return lines;
                            },
                            footer: function(ctx) {
                                var it = visibleItems[ctx[0].dataIndex];
                                return (it && it.url) ? 'คลิกแท่งกราฟเพื่อเปิดหน้านี้' : '';
                            }
                        }
                    }
                },
                scales: {
                    x: {
                        grid: { display: false },
                        border: { display: false },
                        ticks: {
                            color: tk.inkSubtle,
                            autoSkip: true,
                            maxRotation: 0,
                            minRotation: 0,
                            font: { size: 11, weight: '500' }
                        }
                    },
                    y: {
                        beginAtZero: true,
                        max: activeMetric === 'ready_pct' ? 100 : undefined,
                        border: { display: false },
                        ticks: {
                            color: tk.inkSubtle,
                            precision: 0,
                            maxTicksLimit: 6,
                            font: { size: 11 },
                            callback: function(val) {
                                if (activeMetric === 'ready_pct') return val + '%';
                                if (activeMetric === 'amount') {
                                    if (val >= 1000000) return (val / 1000000).toFixed(1) + 'M';
                                    if (val >= 1000) return Math.round(val / 1000) + 'k';
                                }
                                return val;
                            }
                        },
                        grid: {
                            color: toRgba(tk.borderRgb, tk.isDark ? 0.36 : 0.55),
                            drawTicks: false
                        }
                    }
                }
            }
        });
    }

    function refreshAll(resetPeak) {
        filterAndSortItems();
        if (resetPeak) {
            activeSlug = pickPeakSlug();
        }
        renderDomainRows();
        buildOrUpdateChart();
    }

    refreshAll(true);

    document.querySelectorAll('#pmDomainPills .dash-filter-pill').forEach(function(pill) {
        pill.addEventListener('click', function() {
            activeGroupKey = pill.getAttribute('data-group-key') || 'all';
            document.querySelectorAll('#pmDomainPills .dash-filter-pill').forEach(function(p) {
                var on = (p === pill);
                p.classList.toggle('is-active', on);
                p.setAttribute('aria-selected', on ? 'true' : 'false');
            });
            refreshAll(true);
        });
    });

    var sortSel = document.getElementById('pmDomainSort');
    if (sortSel) {
        sortSel.addEventListener('change', function() {
            activeSortMode = sortSel.value || 'workflow';
            refreshAll(true);
        });
    }

    var metricSel = document.getElementById('pmChartMetric');
    if (metricSel) {
        metricSel.addEventListener('change', function() {
            activeMetric = metricSel.value || 'count';
            refreshAll(true);
        });
    }

    var resetBtn = document.getElementById('pmChartResetBtn');
    if (resetBtn && metricSel) {
        resetBtn.addEventListener('click', function() {
            activeMetric = 'count';
            metricSel.value = 'count';
            refreshAll(true);
        });
    }

    // Section 2 Module Directory Filter Pills
    document.querySelectorAll('#pmNavFilterPills .dash-filter-pill').forEach(function(pill) {
        pill.addEventListener('click', function() {
            var mod = pill.getAttribute('data-mod-filter') || 'all';
            document.querySelectorAll('#pmNavFilterPills .dash-filter-pill').forEach(function(p) {
                var on = (p === pill);
                p.classList.toggle('is-active', on);
                p.setAttribute('aria-selected', on ? 'true' : 'false');
            });
            document.querySelectorAll('#pmNavDirectoryGrid .pm-dir-item').forEach(function(card) {
                card.hidden = (mod !== 'all' && card.getAttribute('data-mod') !== mod);
            });
        });
    });

    // Live Light / Dark & 5-Palette Theme Observer
    if (typeof MutationObserver !== 'undefined') {
        var themeObs = new MutationObserver(function() {
            buildOrUpdateChart();
        });
        themeObs.observe(document.documentElement, { attributes: true, attributeFilter: ['class', 'data-palette'] });
    }
})();
</script>

<?php include __DIR__ . '/../../src/footer.php'; ?>
