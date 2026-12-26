<?php
/**
 * src/modules/assets/disposals.php
 *
 * ขอจำหน่ายครุภัณฑ์ + อนุมัติ (asset_disposals / asset_disposal_items) — C03
 *
 * *** ข้อสำคัญของไฟล์นี้ ***
 * นี่คือจุดเดียวในเฟส 2 ที่ตั้งใจแก้ assets.status จริง (เป็น 'จำหน่าย') — เกิดขึ้นเฉพาะตอน
 * decideAssetDisposal() ตัดสินใจ 'approve' เท่านั้น ไม่มีจุดอื่นในไฟล์นี้หรือไฟล์อื่นที่ควรแก้
 * คอลัมน์นี้ (ต่างจาก counts.php ของ C02 ที่ตั้งใจไม่แก้เลย)
 *
 * จ่ายเลขที่เอกสาร (doc_type 'disp') ตอนสร้างคำขอทันที ไม่ใช่ตอนอนุมัติ — เหมือน
 * createRequisition()/decideRequisition() ของ B03 ทุกประการ ใช้ approvals ตารางกลางร่วมกัน
 */
require_once __DIR__ . '/../shared/fiscal_year.php';
require_once __DIR__ . '/../shared/doc_number.php';
require_once __DIR__ . '/../shared/approval.php';
require_once __DIR__ . '/../shared/permission.php';
require_once __DIR__ . '/depreciation.php';

const ASSET_DISPOSAL_TYPES = ['sale', 'donation', 'exchange', 'destroy', 'transfer'];

/**
 * ยื่นขอจำหน่ายครุภัณฑ์ — ตรวจทุกชิ้นให้ผ่านหมดก่อนเขียนอะไรทั้งสิ้น (ยังไม่จำหน่ายจริง แค่ยื่นขอ
 * สถานะเริ่มต้นเป็น 'pending' เสมอ ต้องผ่าน decideAssetDisposal() ก่อนถึงจะจำหน่ายจริง)
 */
function createAssetDisposal(array $header, array $assetIds, ?int $userId = null): int
{
    global $pdo;

    // =================================================================
    // 1. ตรวจก่อนแตะฐานข้อมูล — ทุกอย่างในหัวข้อนี้ต้องผ่านก่อนเรียก nextDocNo() เลย
    // =================================================================
    if (!$assetIds) {
        throw new InvalidArgumentException('ใบจำหน่ายพัสดุต้องมีอย่างน้อยหนึ่งครุภัณฑ์');
    }

    $disposalDate = trim((string)($header['disposal_date'] ?? ''));
    $dt = DateTime::createFromFormat('Y-m-d', $disposalDate);
    if ($disposalDate === '' || !$dt || $dt->format('Y-m-d') !== $disposalDate) {
        throw new InvalidArgumentException('กรุณาระบุวันที่จำหน่าย (disposal_date) ในรูปแบบ YYYY-MM-DD ให้ถูกต้อง');
    }

    $disposalType = (string)($header['disposal_type'] ?? '');
    if (!in_array($disposalType, ASSET_DISPOSAL_TYPES, true)) {
        throw new InvalidArgumentException(
            "disposal_type ไม่ถูกต้อง: \"{$disposalType}\" ต้องเป็นหนึ่งใน " . implode(', ', ASSET_DISPOSAL_TYPES)
        );
    }

    $reason = trim((string)($header['reason'] ?? ''));
    if ($reason === '') {
        throw new InvalidArgumentException('กรุณาระบุเหตุผลการจำหน่าย (reason)');
    }
    if (mb_strlen($reason) > 500) {
        throw new InvalidArgumentException('เหตุผลการจำหน่าย (reason) ต้องยาวไม่เกิน 500 ตัวอักษร');
    }

    $fiscalYearId = (isset($header['fiscal_year_id']) && $header['fiscal_year_id'] !== null && $header['fiscal_year_id'] !== '')
        ? (int)$header['fiscal_year_id']
        : currentFiscalYearId();
    if ($fiscalYearId <= 0) {
        throw new InvalidArgumentException(
            'ไม่พบปีงบประมาณปัจจุบัน กรุณาระบุ fiscal_year_id หรือกำหนดปีงบประมาณปัจจุบันก่อนยื่นขอจำหน่าย'
        );
    }
    $fyChk = $pdo->prepare("SELECT COUNT(*) FROM `fiscal_years` WHERE id = ?");
    $fyChk->execute([$fiscalYearId]);
    if ((int)$fyChk->fetchColumn() === 0) {
        throw new InvalidArgumentException("ไม่พบปีงบประมาณรหัส {$fiscalYearId}");
    }

    $uniqueAssetIds = array_values(array_unique(array_filter(array_map('intval', $assetIds), fn($v) => $v > 0)));
    if (!$uniqueAssetIds) {
        throw new InvalidArgumentException('ใบจำหน่ายพัสดุต้องมีอย่างน้อยหนึ่งครุภัณฑ์');
    }

    // =================================================================
    // 2. ทำทั้งหมดในหนึ่งธุรกรรม — ล็อก assets ด้วย FOR UPDATE ก่อนตรวจและจ่ายเลขที่เอกสาร
    // =================================================================
    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $lockAsset = $pdo->prepare("SELECT status, deleted_at FROM `assets` WHERE id = ? FOR UPDATE");
        $pendingChk = $pdo->prepare(
            "SELECT COUNT(*) FROM asset_disposal_items adi
             JOIN asset_disposals ad ON ad.id = adi.disposal_id
             WHERE adi.asset_id = ? AND ad.status = 'pending'"
        );
        $repairChk = $pdo->prepare(
            "SELECT COUNT(*) FROM repairs WHERE asset_id = ? AND status NOT IN ('ซ่อมเสร็จ', 'ซ่อมไม่ได้', 'ยกเลิก')"
        );

        foreach ($uniqueAssetIds as $assetId) {
            $lockAsset->execute([$assetId]);
            $row = $lockAsset->fetch(PDO::FETCH_ASSOC);
            if ($row === false || $row['deleted_at'] !== null) {
                throw new InvalidArgumentException("ไม่พบครุภัณฑ์รหัส {$assetId} (หรือถูกลบไปแล้ว)");
            }
            if ($row['status'] === 'จำหน่าย') {
                throw new InvalidArgumentException("ครุภัณฑ์รหัส {$assetId} จำหน่ายไปแล้ว ยื่นขอจำหน่ายซ้ำไม่ได้");
            }
            $repairChk->execute([$assetId]);
            if ((int)$repairChk->fetchColumn() > 0) {
                throw new InvalidArgumentException("ครุภัณฑ์รหัส {$assetId} มีรายการซ่อมที่ยังไม่เสร็จ กรุณาปิดงานซ่อมก่อนยื่นขอจำหน่าย");
            }
            $pendingChk->execute([$assetId]);
            if ((int)$pendingChk->fetchColumn() > 0) {
                throw new InvalidArgumentException(
                    "ครุภัณฑ์รหัส {$assetId} มีคำขอจำหน่ายที่รออนุมัติอยู่แล้ว ยื่นซ้ำไม่ได้จนกว่าคำขอเดิมจะได้รับการตัดสินใจ"
                );
            }
        }

        // ---- จ่ายเลขที่เอกสาร — หลังตรวจและล็อกครุภัณฑ์ครบทุกชิ้นแล้วเท่านั้น ----
        $docNo = nextDocNo('disp', $fiscalYearId);

        $insHeader = $pdo->prepare(
            "INSERT INTO `asset_disposals` (doc_no, fiscal_year_id, disposal_date, disposal_type, reason, status, created_by)
             VALUES (?, ?, ?, ?, ?, 'pending', ?)"
        );
        $insHeader->execute([$docNo, $fiscalYearId, $disposalDate, $disposalType, $reason, $userId]);
        $disposalId = (int)$pdo->lastInsertId();

        $insItem = $pdo->prepare(
            "INSERT INTO `asset_disposal_items` (disposal_id, asset_id, book_value_at_disposal)
             VALUES (?, ?, ?)"
        );
        foreach ($uniqueAssetIds as $assetId) {
            // สแนปช็อตมูลค่าทางบัญชี ณ ตอนยื่นขอ อ่านในธุรกรรมเดียวกับการเขียนแถวนี้เสมอ
            $bookValue = assetBookValue($assetId);
            $insItem->execute([$disposalId, $assetId, $bookValue]);
        }

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            logAudit('create_asset_disposal', 'asset_disposal', $disposalId, "ยื่นขอจำหน่ายพัสดุ เลขที่ {$docNo} (" . count($uniqueAssetIds) . " รายการ)");
        }

        return $disposalId;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * อนุมัติหรือไม่อนุมัติคำขอจำหน่าย — ล็อกหัวคำขอด้วย FOR UPDATE ในธุรกรรมเดียว
 * เพื่อกัน double-submit/race condition แล้วปรับ assets.status เป็น 'จำหน่าย' เฉพาะตอน approve
 */
function decideAssetDisposal(int $id, string $decision, ?string $comment, ?int $userId = null): void
{
    global $pdo;

    if (!in_array($decision, ['approve', 'reject'], true)) {
        throw new InvalidArgumentException("decision ต้องเป็น 'approve' หรือ 'reject' เท่านั้น");
    }
    if ($comment !== null && mb_strlen($comment) > 500) {
        throw new InvalidArgumentException('ความเห็นประกอบการพิจารณาต้องยาวไม่เกิน 500 ตัวอักษร');
    }

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $lockStmt = $pdo->prepare("SELECT * FROM `asset_disposals` WHERE id = ? FOR UPDATE");
        $lockStmt->execute([$id]);
        $disposal = $lockStmt->fetch(PDO::FETCH_ASSOC);
        if ($disposal === false) {
            throw new InvalidArgumentException("ไม่พบใบจำหน่ายพัสดุรหัส {$id}");
        }
        if ($disposal['status'] !== 'pending') {
            throw new RuntimeException(
                "ใบจำหน่ายพัสดุนี้มีสถานะ '{$disposal['status']}' อยู่แล้ว ตัดสินใจซ้ำไม่ได้"
            );
        }

        if (!canApprove('asset.disposal.approve', $disposal['created_by'] !== null ? (int)$disposal['created_by'] : null, $userId)) {
            throw new RuntimeException(
                'ไม่สามารถตัดสินใจใบจำหน่ายพัสดุนี้ได้ — คุณอาจไม่มีสิทธิ์อนุมัติการจำหน่ายพัสดุ '
                . '(asset.disposal.approve) หรือเป็นผู้สร้างคำขอฉบับนี้เอง '
                . '(ห้ามอนุมัติหรือไม่อนุมัติเอกสารที่ตนเองสร้าง)'
            );
        }

        $newStatus = ($decision === 'approve') ? 'approved' : 'rejected';
        $upd = $pdo->prepare("UPDATE `asset_disposals` SET status = ? WHERE id = ? AND status = 'pending'");
        $upd->execute([$newStatus, $id]);
        if ($upd->rowCount() !== 1) {
            throw new RuntimeException('ใบจำหน่ายพัสดุนี้ถูกพิจารณาไปแล้วโดยคำขออื่น');
        }

        recordDecision('asset_disposal', $id, 1, $decision, $comment, null, $userId);

        if ($decision === 'approve') {
            $itemStmt = $pdo->prepare("SELECT asset_id FROM `asset_disposal_items` WHERE disposal_id = ?");
            $itemStmt->execute([$id]);
            $assetIds = $itemStmt->fetchAll(PDO::FETCH_COLUMN);
            // *** จุดเดียวในเฟส 2 ที่ตั้งใจแก้ assets.status — ดูคอมเมนต์หัวไฟล์ ***
            $updAsset = $pdo->prepare("UPDATE `assets` SET status = 'จำหน่าย' WHERE id = ?");
            foreach ($assetIds as $aid) {
                $updAsset->execute([(int)$aid]);
            }
        }

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            $verb = $decision === 'approve' ? 'อนุมัติ' : 'ไม่อนุมัติ';
            logAudit('decide_asset_disposal', 'asset_disposal', $id, "{$verb}ใบจำหน่ายพัสดุ เลขที่ {$disposal['doc_no']}");
        }
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * รายการใบจำหน่ายพัสดุทั้งหมด (ล่าสุดก่อน) พร้อมจำนวนครุภัณฑ์ต่อใบและชื่อผู้ยื่น — ใช้แสดงเป็น
 * "กล่องคำขอ" ในหน้า pm/asset/disposal.php โหมดที่ 1 ทั้งสำหรับผู้ยื่น (ดูว่าใบตัวเองค้างอยู่ที่ใคร)
 * และผู้อนุมัติ (หาใบที่ยัง pending เพื่อกดเข้าไปตัดสินใจ) — ไม่มีการกรอง scope ตามหน่วยงานเหมือน
 * requisitionList() ของ B03 เพราะครุภัณฑ์ไม่ได้ผูกกับหน่วยงานผู้ยื่นในแบบเดียวกัน (asset.asset.manage/
 * asset.disposal.approve เป็นสิทธิ์ระดับระบบ ไม่ใช่ระดับหน่วยงาน)
 */
function assetDisposalList(): array
{
    global $pdo;

    $stmt = $pdo->query(
        "SELECT ad.*,
                COALESCE(agg.item_count, 0) AS item_count,
                u.fullname AS creator_name
         FROM `asset_disposals` ad
         LEFT JOIN (
             SELECT disposal_id, COUNT(*) AS item_count
             FROM `asset_disposal_items`
             GROUP BY disposal_id
         ) agg ON agg.disposal_id = ad.id
         LEFT JOIN `users` u ON u.id = ad.created_by
         ORDER BY ad.created_at DESC"
    );
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * ใบจำหน่ายพัสดุหนึ่งฉบับพร้อมรายการครุภัณฑ์และร่องรอยการอนุมัติ หรือ null ถ้าไม่พบ
 */
function assetDisposalGet(int $id): ?array
{
    global $pdo;

    $stmt = $pdo->prepare("SELECT * FROM `asset_disposals` WHERE id = ?");
    $stmt->execute([$id]);
    $disposal = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($disposal === false) {
        return null;
    }

    $itemStmt = $pdo->prepare(
        "SELECT adi.*, a.asset_code, a.name AS asset_name
         FROM `asset_disposal_items` adi
         JOIN `assets` a ON a.id = adi.asset_id
         WHERE adi.disposal_id = ?
         ORDER BY a.asset_code"
    );
    $itemStmt->execute([$id]);
    $disposal['items'] = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

    $disposal['approvals'] = approvalTrail('asset_disposal', $id);

    return $disposal;
}

/**
 * ที่ปรึกษาความคุ้มซ่อม (Beyond Economical Repair — BER / Lemon Asset Advisor)
 * คืนรายการครุภัณฑ์ที่ซ่อมบ่อย (>= $minRepairCount ครั้ง) หรือค่าซ่อมสะสมจริง (อะไหล่คลัง + ซ่อมภายนอก) >= $berThresholdPercent % ของราคาทุน
 * หรือมีใบซ่อมที่ช่างลงความเห็นว่า 'ซ่อมไม่ได้' เพื่อให้เจ้าหน้าที่พัสดุกดส่งเข้าใบขอจำหน่ายได้ทันที
 */
function lemonAssetCandidates(float $berThresholdPercent = 50.0, int $minRepairCount = 5): array
{
    global $pdo;

    $stmt = $pdo->query(
        "SELECT a.id, a.asset_code, a.name, a.category, a.status, a.price, a.received_date,
                a.location, a.responsible_person, d.name AS department_name,
                ac.name_th AS category_name,
                COUNT(r.id) AS repair_count,
                SUM(CASE WHEN r.status = 'ซ่อมไม่ได้' THEN 1 ELSE 0 END) AS unrepairable_count,
                COALESCE(SUM(
                    CASE
                        WHEN (r.external_labor_cost + r.external_parts_cost) > 0 THEN (r.external_labor_cost + r.external_parts_cost)
                        WHEN r.status = 'ซ่อมเสร็จ' THEN COALESCE(r.estimated_cost, 0)
                        ELSE 0
                    END
                ), 0) AS external_repair_cost,
                COALESCE((
                    SELECT SUM((rqi.qty - COALESCE((SELECT SUM(sri.qty) FROM `stock_return_items` sri WHERE sri.requisition_issue_id = rqi.id), 0)) * rqi.unit_cost)
                    FROM `repairs` r2
                    JOIN `requisitions` req ON req.repair_id = r2.id
                    JOIN `requisition_items` reqi ON reqi.requisition_id = req.id
                    JOIN `requisition_issues` rqi ON rqi.requisition_item_id = reqi.id
                    WHERE r2.asset_id = a.id
                ), 0) AS warehouse_parts_cost
         FROM `assets` a
         LEFT JOIN `repairs` r ON r.asset_id = a.id AND r.status != 'ยกเลิก'
         LEFT JOIN `departments` d ON d.id = a.department_id
         LEFT JOIN `asset_categories` ac ON ac.id = a.category_id
         WHERE a.deleted_at IS NULL
           AND a.status != 'จำหน่าย'
           AND NOT EXISTS (
               SELECT 1 FROM `asset_disposal_items` adi
               JOIN `asset_disposals` ad ON ad.id = adi.disposal_id
               WHERE adi.asset_id = a.id AND ad.status = 'pending'
           )
         GROUP BY a.id
         HAVING repair_count > 0 OR a.status = 'ชำรุด'
         ORDER BY unrepairable_count DESC, repair_count DESC, a.id DESC"
    );
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $thresholdStr = number_format($berThresholdPercent, 2, '.', '');
    $candidates   = [];

    foreach ($rows as $r) {
        $extCost   = bcadd((string)$r['external_repair_cost'], '0', 2);
        $partsCost = bcadd((string)$r['warehouse_parts_cost'], '0', 2);
        $tco       = bcadd($extCost, $partsCost, 2);
        $price     = bcadd((string)($r['price'] ?? '0'), '0', 2);
        $berPct    = (bccomp($price, '0.00', 2) > 0)
            ? bcdiv(bcmul($tco, '100', 4), $price, 2)
            : '0.00';

        $repCnt   = (int)$r['repair_count'];
        $unrepCnt = (int)$r['unrepairable_count'];
        $reasons  = [];

        if ($unrepCnt > 0) {
            $reasons[] = 'ช่างวินิจฉัยว่าซ่อมไม่ได้';
        }
        if (bccomp($price, '0.00', 2) > 0 && bccomp($berPct, $thresholdStr, 2) >= 0) {
            $reasons[] = "ค่าซ่อมสะสม {$berPct}% ของราคาทุน (เกินเกณฑ์ {$thresholdStr}%)";
        }
        if ($repCnt >= $minRepairCount) {
            $reasons[] = "ซ่อมซ้ำ {$repCnt} ครั้ง";
        }
        if ($r['status'] === 'ชำรุด' && empty($reasons)) {
            $reasons[] = 'สถานะครุภัณฑ์ชำรุด';
        }

        if (!empty($reasons)) {
            $r['true_tco_cost']  = $tco;
            $r['ber_percent']    = $berPct;
            $r['book_value']     = assetBookValue((int)$r['id']);
            $r['advice_reasons'] = $reasons;
            $candidates[]        = $r;
        }
    }

    return $candidates;
}
