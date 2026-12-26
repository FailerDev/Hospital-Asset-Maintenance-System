<?php
// src/modules/shared/doc_number.php — จ่ายเลขที่เอกสารราชการ
//
// เลขที่เอกสารแยกตามปีงบประมาณและชนิดเอกสาร เริ่มนับ 1 ใหม่ทุกปีงบ
//
// ความถูกต้องเมื่อมีคนกดพร้อมกันคือเหตุผลที่ไฟล์นี้มีอยู่
// ถ้าอ่านค่าแล้วบวกหนึ่งแล้วเขียนกลับโดยไม่ล็อก ผู้ใช้สองคนที่กดบันทึกพร้อมกัน
// จะได้เลขเดียวกัน และเอกสารราชการที่เลขซ้ำแก้ย้อนหลังไม่ได้
// จึงใช้ SELECT ... FOR UPDATE ซึ่งล็อกแถวไว้จนกว่า transaction จะจบ

require_once __DIR__ . '/fiscal_year.php';

/** แถวชนิดเอกสาร หรือ null เมื่อไม่มีรหัสนี้ */
function docTypeByCode(string $code): ?array
{
    global $pdo;
    static $cache = [];

    if (array_key_exists($code, $cache)) {
        return $cache[$code];
    }
    try {
        $stmt = $pdo->prepare("SELECT * FROM doc_types WHERE code = ?");
        $stmt->execute([$code]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('docTypeByCode failed: ' . $e->getMessage());
        return null;
    }
    return $cache[$code] = ($row ?: null);
}

/**
 * ประกอบเลขที่เอกสารตามรูปแบบที่กำหนดไว้ในตาราง
 *
 * ถ้า format_pattern ไม่มี {no} เลย strtr() จะไม่มีอะไรให้แทนที่ตรงนั้น ตัวนับภายในยังบวก
 * ถูกต้อง แต่เลขที่พิมพ์ออกมาจะซ้ำกันทุกฉบับของชนิดเอกสารนั้น จึงต้องเช็คก่อนเสมอ —
 * ส่วน {prefix} และ {year} ที่หายไปไม่ทำให้เลขซ้ำ แค่ทำให้เลขข้อมูลน้อยลงเท่านั้น
 * จึงไม่บังคับสองตัวนี้
 */
function formatDocNo(array $docType, int $no, int $yearBe): string
{
    if (strpos($docType['format_pattern'], '{no}') === false) {
        throw new InvalidArgumentException(
            "รูปแบบเลขที่เอกสารของชนิด {$docType['code']} ไม่มี {no}: {$docType['format_pattern']}"
        );
    }
    $padded = str_pad((string)$no, (int)$docType['number_padding'], '0', STR_PAD_LEFT);
    return strtr($docType['format_pattern'], [
        '{prefix}' => $docType['prefix'],
        '{no}'     => $padded,
        '{year}'   => (string)$yearBe,
    ]);
}

/**
 * เลขถัดไปโดยไม่กินเลข — ใช้แสดงตัวอย่างในฟอร์มก่อนผู้ใช้กดบันทึก
 *
 * ค่าที่ได้อาจไม่ใช่เลขที่ได้จริงตอนบันทึก ถ้ามีคนอื่นบันทึกก่อน
 * จึงห้ามนำไปเก็บลงฐานข้อมูล ให้เรียก nextDocNo() ตอนบันทึกเสมอ
 */
function peekDocNo(string $code, ?int $fiscalYearId = null): string
{
    global $pdo;

    $docType = docTypeByCode($code);
    if ($docType === null) {
        throw new InvalidArgumentException("ไม่พบชนิดเอกสารรหัส {$code}");
    }
    $fyId = $fiscalYearId ?? currentFiscalYearId();
    if ($fyId <= 0) {
        throw new RuntimeException('ยังไม่ได้กำหนดปีงบประมาณปัจจุบัน');
    }

    $stmt = $pdo->prepare("SELECT year_be FROM fiscal_years WHERE id = ?");
    $stmt->execute([$fyId]);
    $yearBeRaw = $stmt->fetchColumn();
    if ($yearBeRaw === false) {
        throw new InvalidArgumentException("ไม่พบปีงบประมาณรหัส {$fyId}");
    }
    $yearBe = (int)$yearBeRaw;

    $stmt = $pdo->prepare(
        "SELECT current_no FROM doc_counters WHERE fiscal_year_id = ? AND doc_type_code = ?"
    );
    $stmt->execute([$fyId, $code]);
    $current = (int)$stmt->fetchColumn();

    return formatDocNo($docType, $current + 1, $yearBe);
}

/**
 * จ่ายเลขถัดไปและกินเลขนั้นไป — เรียกตอนบันทึกเอกสารจริงเท่านั้น
 *
 * ถ้าผู้เรียกเปิด transaction ไว้แล้ว จะทำงานในนั้นเลย เพื่อให้เลขที่จ่ายกับ
 * ตัวเอกสารถูกบันทึกหรือถูกยกเลิกไปด้วยกัน ไม่เกิดเลขหายเมื่อการบันทึกล้มเหลว
 */
function nextDocNo(string $code, ?int $fiscalYearId = null): string
{
    global $pdo;

    $docType = docTypeByCode($code);
    if ($docType === null) {
        throw new InvalidArgumentException("ไม่พบชนิดเอกสารรหัส {$code}");
    }
    $fyId = $fiscalYearId ?? currentFiscalYearId();
    if ($fyId <= 0) {
        throw new RuntimeException('ยังไม่ได้กำหนดปีงบประมาณปัจจุบัน');
    }

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        // ต้องเช็คว่าปีงบประมาณนี้มีอยู่จริงก่อนแตะ doc_counters เสมอ ไม่งั้นแถวตัวนับที่
        // INSERT ด้านล่างจะถูกสร้างขึ้นผูกกับปีงบที่ไม่มีจริง (ละเมิด FK) ก่อนที่เราจะรู้ตัว
        $fy = $pdo->prepare("SELECT year_be FROM fiscal_years WHERE id = ?");
        $fy->execute([$fyId]);
        $yearBeRaw = $fy->fetchColumn();
        if ($yearBeRaw === false) {
            throw new InvalidArgumentException("ไม่พบปีงบประมาณรหัส {$fyId}");
        }
        $yearBe = (int)$yearBeRaw;

        // สร้างแถวตัวนับถ้ายังไม่มี ต้องทำก่อนล็อก เพราะ FOR UPDATE ล็อกแถวที่ไม่มีอยู่ไม่ได้
        // ใช้ ON DUPLICATE KEY UPDATE แทน INSERT IGNORE: จุดประสงค์เดิมคือรองรับสองเซสชัน
        // แข่งกันสร้างแถวเดียวกัน (ชนที่ unique key) เท่านั้น ไม่ใช่กลืนข้อผิดพลาดอื่นทั้งหมด
        // — INSERT IGNORE จะเงียบแม้ FK ละเมิดด้วย (นี่คือรากของช่องโหว่ข้อ 2) ตอนนี้ fyId
        // ผ่านการตรวจแล้วด้านบน โครงสร้างนี้จึงชนได้เฉพาะกรณี unique key ชนกันจริงตามที่ตั้งใจ
        $ins = $pdo->prepare(
            "INSERT INTO doc_counters (fiscal_year_id, doc_type_code, current_no) VALUES (?, ?, 0)
             ON DUPLICATE KEY UPDATE current_no = current_no"
        );
        $ins->execute([$fyId, $code]);

        // ล็อกแถวตัวนับ ผู้เรียกรายอื่นจะรอที่บรรทัดนี้จนกว่าเราจะ commit
        $sel = $pdo->prepare(
            "SELECT current_no FROM doc_counters
             WHERE fiscal_year_id = ? AND doc_type_code = ? FOR UPDATE"
        );
        $sel->execute([$fyId, $code]);
        $current = (int)$sel->fetchColumn();
        $next = $current + 1;

        $upd = $pdo->prepare(
            "UPDATE doc_counters SET current_no = ? WHERE fiscal_year_id = ? AND doc_type_code = ?"
        );
        $upd->execute([$next, $fyId, $code]);

        if ($owns) {
            $pdo->commit();
        }
        return formatDocNo($docType, $next, $yearBe);
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
