<?php
// src/modules/shared/fiscal_year.php — บริบทปีงบประมาณของระบบพัสดุ
//
// ปีงบประมาณไทยเริ่ม 1 ตุลาคมของปีก่อนหน้า จบ 30 กันยายนของปีนั้น
// เช่น ปีงบ 2569 = 1 ต.ค. 2568 ถึง 30 ก.ย. 2569 (ค.ศ. 2025-10-01 ถึง 2026-09-30)
//
// วันที่ในฐานข้อมูลเก็บเป็น ค.ศ. เสมอ แปลงเป็น พ.ศ. เฉพาะตอนแสดงผล
// ถ้าเก็บ พ.ศ. ลงคอลัมน์ DATE การเปรียบเทียบช่วงวันและ index จะใช้ไม่ได้

/** คืนปีงบประมาณ พ.ศ. จากวันที่ ค.ศ. รูปแบบ Y-m-d */
function fiscalYearFromDate(string $date): int
{
    $ts = strtotime($date);
    if ($ts === false) {
        throw new InvalidArgumentException("รูปแบบวันที่ไม่ถูกต้อง: {$date}");
    }
    $y = (int)date('Y', $ts);
    $m = (int)date('n', $ts);
    // เดือน ต.ค. เป็นต้นไปนับเป็นปีงบถัดไป
    return $m >= 10 ? $y + 544 : $y + 543;
}

/** คืนช่วงวันของปีงบประมาณเป็น ค.ศ. */
function fiscalYearRange(int $yearBe): array
{
    $endCe   = $yearBe - 543;
    $startCe = $endCe - 1;
    return [
        'start' => sprintf('%04d-10-01', $startCe),
        'end'   => sprintf('%04d-09-30', $endCe),
    ];
}

/** แถวของปีงบที่ถูกตั้งเป็นปีปัจจุบัน หรือ null เมื่อยังไม่มี */
function currentFiscalYear(): ?array
{
    global $pdo;
    static $cache = null;
    static $loaded = false;

    if ($loaded) {
        return $cache;
    }
    $loaded = true;

    if (!isset($pdo) || !($pdo instanceof PDO)) {
        return $cache = null;
    }
    try {
        $row = $pdo->query("SELECT * FROM fiscal_years WHERE is_current = 1 LIMIT 1")
                   ->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('currentFiscalYear failed: ' . $e->getMessage());
        return $cache = null;
    }
    return $cache = ($row ?: null);
}

/** id ของปีงบปัจจุบัน หรือ 0 เมื่อยังไม่มี */
function currentFiscalYearId(): int
{
    $fy = currentFiscalYear();
    return $fy ? (int)$fy['id'] : 0;
}

/**
 * ปีงบที่ผู้ใช้กำลังดูอยู่
 *
 * ผู้ใช้เปิดดูปีเก่าได้โดยไม่เปลี่ยนปีปัจจุบันของระบบ ค่าที่เลือกอยู่ใน session
 * ส่วน is_current ในตารางเป็นค่าระดับระบบที่ผู้ดูแลเท่านั้นที่เปลี่ยน
 */
function viewingFiscalYearId(): int
{
    $sessionFy = isset($_SESSION['viewing_fiscal_year_id'])
        ? (int)$_SESSION['viewing_fiscal_year_id'] : 0;
    return $sessionFy > 0 ? $sessionFy : currentFiscalYearId();
}

/** เปลี่ยนปีที่ผู้ใช้กำลังดู คืนเท็จเมื่อปีนั้นไม่มีอยู่จริง */
function setViewingFiscalYear(int $fiscalYearId): bool
{
    global $pdo;
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM fiscal_years WHERE id = ?");
        $stmt->execute([$fiscalYearId]);
        if ((int)$stmt->fetchColumn() === 0) {
            return false;
        }
    } catch (PDOException $e) {
        error_log('setViewingFiscalYear failed: ' . $e->getMessage());
        return false;
    }
    $_SESSION['viewing_fiscal_year_id'] = $fiscalYearId;
    return true;
}

/** ทุกปีงบ เรียงจากใหม่ไปเก่า */
function listFiscalYears(): array
{
    global $pdo;
    try {
        return $pdo->query("SELECT * FROM fiscal_years ORDER BY year_be DESC")
                   ->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('listFiscalYears failed: ' . $e->getMessage());
        return [];
    }
}

/** ป้ายภาษาไทยของสถานะปีงบ — ใช้ทั้งฝั่งแสดงผล (master.php แท็บปีงบประมาณ) และข้อความ
 *  แจ้งผลของ fiscal_year.php (POST handler) จึงย้ายมาไว้ที่โมดูลนี้แทนที่จะประกาศซ้ำสองที่ */
function fyStatusLabel(string $status): string
{
    switch ($status) {
        case 'open':     return 'เปิด';
        case 'closed':   return 'ปิด';
        case 'archived': return 'เก็บถาวร';
        default:         return $status;
    }
}

/**
 * เพิ่มปีงบประมาณใหม่ กรอกแค่ปี พ.ศ. — ช่วงวันคำนวณจาก fiscalYearRange() เสมอ
 * ห้ามให้ผู้เรียกกำหนดช่วงวันเอง เพราะช่วงวันที่ไม่ตรงสูตรจะทำให้เอกสารตกปีงบผิด
 * และ tools/verify_schema_phase0.php จะ FAIL คืน id ที่สร้าง
 */
function createFiscalYear(int $yearBe, string $note = ''): int
{
    global $pdo;

    if ($yearBe < 2500 || $yearBe > 2700) {
        throw new InvalidArgumentException("ปีงบประมาณ {$yearBe} อยู่นอกช่วงที่สมเหตุสมผล");
    }

    $dupChk = $pdo->prepare("SELECT COUNT(*) FROM fiscal_years WHERE year_be = ?");
    $dupChk->execute([$yearBe]);
    if ((int)$dupChk->fetchColumn() > 0) {
        throw new RuntimeException("ปีงบประมาณ {$yearBe} มีอยู่ในระบบแล้ว");
    }

    $range = fiscalYearRange($yearBe);

    $stmt = $pdo->prepare(
        "INSERT INTO fiscal_years (year_be, date_start, date_end, status, is_current, note)
         VALUES (?, ?, ?, 'open', 0, ?)"
    );
    $stmt->execute([$yearBe, $range['start'], $range['end'], $note !== '' ? $note : null]);

    $id = (int)$pdo->lastInsertId();
    if (function_exists('logAudit')) {
        logAudit('fiscal_year_create', 'fiscal_year', $id, "เพิ่มปีงบประมาณ {$yearBe}");
    }
    return $id;
}

/**
 * เปลี่ยนสถานะปีงบ open/closed/archived
 *
 * ปิด (หรือเก็บถาวร) ปีที่กำลังเป็นปีปัจจุบันไม่ได้โดยเจตนา — ถ้าไม่มีปีที่เปิดอยู่เป็น
 * ปีปัจจุบันเลย nextDocNo() (src/modules/shared/doc_number.php) จะโยน RuntimeException
 * ทันทีที่มีใครพยายามออกเอกสารใหม่ ระบบทั้งระบบจะออกเลขที่เอกสารไม่ได้เลย ผู้ดูแลต้องย้าย
 * ธงปีปัจจุบันไปปีอื่นก่อนด้วย setCurrentFiscalYear() เสมอ
 */
function setFiscalYearStatus(int $yearBe, string $status): void
{
    global $pdo;

    if (!in_array($status, ['open', 'closed', 'archived'], true)) {
        throw new InvalidArgumentException("สถานะปีงบประมาณไม่ถูกต้อง: {$status}");
    }

    $stmt = $pdo->prepare("SELECT is_current FROM fiscal_years WHERE year_be = ?");
    $stmt->execute([$yearBe]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        throw new InvalidArgumentException("ไม่พบปีงบประมาณ {$yearBe} ในระบบ");
    }

    if ($status !== 'open' && (int)$row['is_current'] === 1) {
        throw new InvalidArgumentException(
            "ปิดหรือเก็บถาวรปีงบประมาณ {$yearBe} ไม่ได้ เพราะเป็นปีปัจจุบันอยู่ "
            . "กรุณาตั้งปีอื่นเป็นปีปัจจุบันก่อน ไม่เช่นนั้นระบบจะไม่มีปีให้ออกเลขที่เอกสารเลย"
        );
    }

    $upd = $pdo->prepare("UPDATE fiscal_years SET status = ? WHERE year_be = ?");
    $upd->execute([$status, $yearBe]);
    if (function_exists('logAudit')) {
        logAudit('fiscal_year_status', 'fiscal_year', null, "เปลี่ยนสถานะปีงบประมาณ {$yearBe} เป็น {$status}");
    }
}

/**
 * ย้ายธงปีปัจจุบันไปยังปีที่ระบุ
 * ทำใน transaction เพราะต้องมีปีที่ is_current = 1 ได้เพียงปีเดียวเสมอ
 */
function setCurrentFiscalYear(int $yearBe): void
{
    global $pdo;

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }
    try {
        $stmt = $pdo->prepare("SELECT id FROM fiscal_years WHERE year_be = ?");
        $stmt->execute([$yearBe]);
        $id = $stmt->fetchColumn();
        if ($id === false) {
            throw new InvalidArgumentException("ไม่พบปีงบประมาณ {$yearBe} ในระบบ");
        }
        $pdo->exec("UPDATE fiscal_years SET is_current = 0 WHERE is_current = 1");
        $upd = $pdo->prepare("UPDATE fiscal_years SET is_current = 1 WHERE id = ?");
        $upd->execute([(int)$id]);

        if ($owns) {
            $pdo->commit();
        }
        if (function_exists('logAudit')) {
            logAudit('fiscal_year_set_current', 'fiscal_year', (int)$id, "ตั้งปีงบประมาณ {$yearBe} เป็นปีปัจจุบัน");
        }
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
