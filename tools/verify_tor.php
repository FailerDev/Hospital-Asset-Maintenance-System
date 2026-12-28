<?php
// tools/verify_tor.php — verifies createTorDocument()/addTorSpec()/finalizeTorDocument()/
// torDocumentGet()/torDocumentList() ใน src/modules/procurement/tor.php ครอบคลุม
// 13 กรณีตาม .superpowers/sdd/d05-task2-brief.md
//
// ต่างจาก D04 (requests) ตรงที่ TOR เป็นรูปแบบ draft -> เพิ่ม/แก้สเปกได้เรื่อย ๆ -> ปิดร่าง
// (finalize) เหมือน B04 (asset_counts/stock_counts) — จ่ายเลขที่เอกสารตอน finalize เท่านั้น
// fixture procurement_requests/committees ต้องสร้างผ่านโมดูลจริง (createProcurementRequest()/
// committeeCreate()) เพราะมี business rule (doc_no, รายการย่อย, สมาชิก) ห้ามใช้ SQL ตรง
//
// Run: /c/xampp/php/php.exe tools/verify_tor.php
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/functions.php';
require_once __DIR__ . '/../src/modules/procurement/tor.php';
require_once __DIR__ . '/../src/modules/procurement/requests.php';
require_once __DIR__ . '/../src/modules/procurement/committees.php';

class VerifyCheckFailed extends RuntimeException {}

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

const ITEM_PREFIX = '__tortest_';

/**
 * ลบข้อมูลทดสอบทั้งหมด (title/purpose ขึ้นต้น __tortest_) เรียกทั้งก่อนเริ่มและตอนจบ
 *
 * ลำดับการลบ (ต้องเรียงแบบนี้เพื่อไม่ชน FOREIGN KEY):
 *   1. tor_specs (ผ่าน CASCADE ตอนลบ tor_documents อยู่แล้ว แต่ลบตรงไว้กันเหนียว)
 *   2. tor_documents — ต้องลบก่อน procurement_requests เสมอ (fk_tor_request เป็น ON DELETE RESTRICT)
 *   3. approvals ของ procurement_requests ทดสอบ (เผื่อมี แม้ในไฟล์นี้ไม่เรียก decideProcurementRequest())
 *   4. procurement_request_items (ผ่าน CASCADE ตอนลบ procurement_requests อยู่แล้ว แต่ลบตรงไว้กันเหนียว)
 *   5. procurement_requests
 *   6. committee_members (ผ่าน CASCADE ตอนลบ committees อยู่แล้ว แต่ลบตรงไว้กันเหนียว)
 *   7. committees
 */
function cleanupTorTestData(PDO $pdo): void {
    $torStmt = $pdo->prepare("SELECT id FROM `tor_documents` WHERE title LIKE ?");
    $torStmt->execute([ITEM_PREFIX . '%']);
    $torIds = $torStmt->fetchAll(PDO::FETCH_COLUMN);
    if ($torIds) {
        $inTor = implode(',', array_fill(0, count($torIds), '?'));
        $pdo->prepare("DELETE FROM `tor_specs` WHERE tor_document_id IN ({$inTor})")->execute($torIds);
        $pdo->prepare("DELETE FROM `tor_documents` WHERE id IN ({$inTor})")->execute($torIds);
    }

    $reqStmt = $pdo->prepare("SELECT id FROM `procurement_requests` WHERE title LIKE ?");
    $reqStmt->execute([ITEM_PREFIX . '%']);
    $reqIds = $reqStmt->fetchAll(PDO::FETCH_COLUMN);
    if ($reqIds) {
        $inReq = implode(',', array_fill(0, count($reqIds), '?'));
        $pdo->prepare("DELETE FROM `approvals` WHERE entity_type = 'procurement_request' AND entity_id IN ({$inReq})")->execute($reqIds);
        $pdo->prepare("DELETE FROM `procurement_request_items` WHERE request_id IN ({$inReq})")->execute($reqIds);
        $pdo->prepare("DELETE FROM `procurement_requests` WHERE id IN ({$inReq})")->execute($reqIds);
    }

    $cmtStmt = $pdo->prepare("SELECT id FROM `committees` WHERE purpose LIKE ? OR committee_type LIKE ?");
    $cmtStmt->execute([ITEM_PREFIX . '%', ITEM_PREFIX . '%']);
    $cmtIds = $cmtStmt->fetchAll(PDO::FETCH_COLUMN);
    if ($cmtIds) {
        $inCmt = implode(',', array_fill(0, count($cmtIds), '?'));
        $pdo->prepare("DELETE FROM `committee_members` WHERE committee_id IN ({$inCmt})")->execute($cmtIds);
        $pdo->prepare("DELETE FROM `committees` WHERE id IN ({$inCmt})")->execute($cmtIds);
    }
}

function currentDocCounterNo(PDO $pdo, int $fyId, string $code): int {
    $stmt = $pdo->prepare("SELECT current_no FROM doc_counters WHERE fiscal_year_id = ? AND doc_type_code = ?");
    $stmt->execute([$fyId, $code]);
    $v = $stmt->fetchColumn();
    return $v === false ? 0 : (int)$v;
}

// เผื่อรันครั้งก่อนตายกลางคันแล้วเหลือขยะไว้ — เคลียร์ก่อนเริ่มเสมอ
cleanupTorTestData($pdo);

$anyFail = false;

try {
    $fyId = currentFiscalYearId();
    check('setup: มีปีงบประมาณปัจจุบัน', $fyId > 0);

    $torType = docTypeByCode('tor');
    check('setup: doc_types มีชนิดเอกสาร tor', $torType !== null);
    $docNoPattern = '/^' . preg_quote($torType['prefix'], '/') . '\d{3}\/\d{4}$/u';

    $userRow = $pdo->query("SELECT id FROM `users` ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    check('setup: มีผู้ใช้จริงอย่างน้อย 1 คน', $userRow !== false);
    $userA = (int)$userRow['id'];
    echo "    -> ใช้ผู้ใช้จริงทดสอบ: userA={$userA}\n";

    $today = date('Y-m-d');

    // fixture: รายงานขอซื้อขอจ้างจริง (ผ่าน createProcurementRequest() ให้ได้ doc_no/รายการย่อยจริง แล้วอนุมัติให้พร้อมทำ TOR)
    $fixtureRequestId = createProcurementRequest(
        ['title' => ITEM_PREFIX . 'fixture request', 'fiscal_year_id' => $fyId],
        [['item_name' => 'เครื่องพิมพ์', 'quantity' => 1, 'unit' => 'เครื่อง', 'estimated_unit_price' => '15000']],
        $userA
    );
    check('setup: สร้างรายงานขอซื้อขอจ้าง fixture สำเร็จ', $fixtureRequestId > 0);

    $threwPendingReq = false;
    try {
        createTorDocument(
            [
                'procurement_request_id' => $fixtureRequestId,
                'title' => ITEM_PREFIX . '0 TOR บน PR ที่ยังไม่อนุมัติ',
                'prepared_date' => $today,
                'fiscal_year_id' => $fyId,
            ],
            $userA
        );
    } catch (InvalidArgumentException $e) {
        $threwPendingReq = true;
    }
    check('setup: รายงานขอซื้อขอจ้างที่ยัง pending ถูกปฏิเสธก่อนอนุมัติจริง', $threwPendingReq);

    $pdo->prepare("UPDATE `procurement_requests` SET status = 'approved' WHERE id = ?")->execute([$fixtureRequestId]);
    $fixtureRequest = procurementRequestGet($fixtureRequestId);
    check('setup: รายงานขอซื้อขอจ้าง fixture มีสถานะ approved พร้อมสร้าง TOR', $fixtureRequest['status'] === 'approved');

    // fixture: คณะกรรมการจริง (ผ่าน committeeCreate() ให้ได้ doc_no/สมาชิกจริงอย่างน้อย 1 คน)
    $fixtureCommitteeId = committeeCreate(
        [
            'committee_type' => ITEM_PREFIX . 'คณะกรรมการจัดทำ TOR',
            'purpose' => ITEM_PREFIX . 'จัดทำขอบเขตของงานเครื่องพิมพ์',
            'appointed_date' => $today,
            'fiscal_year_id' => $fyId,
        ],
        [['user_id' => $userA, 'role_in_committee' => 'ประธานกรรมการ']],
        $userA
    );
    check('setup: สร้างคณะกรรมการ fixture สำเร็จ', $fixtureCommitteeId > 0);
    $fixtureCommittee = committeeGet($fixtureCommitteeId);

    // id ที่ไม่มีอยู่จริงแน่ๆ
    $bogusRequestId = (int)$pdo->query("SELECT MAX(id) + 999999 FROM `procurement_requests`")->fetchColumn();
    $bogusCommitteeId = (int)$pdo->query("SELECT MAX(id) + 999999 FROM `committees`")->fetchColumn();

    // -----------------------------------------------------------
    // ข้อ 1: createTorDocument() สร้างร่างสำเร็จ status='draft', doc_no เป็น NULL
    // -----------------------------------------------------------
    $tor1Id = createTorDocument(
        [
            'procurement_request_id' => $fixtureRequestId,
            'committee_id' => $fixtureCommitteeId,
            'title' => ITEM_PREFIX . '1 TOR เครื่องพิมพ์',
            'prepared_date' => $today,
            'fiscal_year_id' => $fyId,
        ],
        $userA
    );
    check('1. createTorDocument คืน id ของ tor_documents ที่สร้าง', $tor1Id > 0);
    $tor1 = torDocumentGet($tor1Id);
    check('1. torDocumentGet พบร่างที่เพิ่งสร้าง', $tor1 !== null);
    check("1. status = 'draft'", $tor1['status'] === 'draft');
    check('1. doc_no เป็น NULL', $tor1['doc_no'] === null);

    // -----------------------------------------------------------
    // ข้อ 2: createTorDocument() ด้วย procurement_request_id ที่ไม่มีจริง -> InvalidArgumentException
    // -----------------------------------------------------------
    $threw2 = false;
    $exMsg2 = '';
    try {
        createTorDocument(
            [
                'procurement_request_id' => $bogusRequestId,
                'title' => ITEM_PREFIX . '2',
                'prepared_date' => $today,
                'fiscal_year_id' => $fyId,
            ],
            $userA
        );
    } catch (InvalidArgumentException $e) { $threw2 = true; $exMsg2 = $e->getMessage(); }
    check('2. procurement_request_id ที่ไม่มีจริง ถูกปฏิเสธด้วย InvalidArgumentException', $threw2);
    echo "    -> ข้อความจริง: {$exMsg2}\n";

    // -----------------------------------------------------------
    // ข้อ 3: createTorDocument() ด้วย committee_id ที่ไม่มีจริง -> InvalidArgumentException
    // -----------------------------------------------------------
    $threw3 = false;
    $exMsg3 = '';
    try {
        createTorDocument(
            [
                'procurement_request_id' => $fixtureRequestId,
                'committee_id' => $bogusCommitteeId,
                'title' => ITEM_PREFIX . '3',
                'prepared_date' => $today,
                'fiscal_year_id' => $fyId,
            ],
            $userA
        );
    } catch (InvalidArgumentException $e) { $threw3 = true; $exMsg3 = $e->getMessage(); }
    check('3. committee_id ที่ไม่มีจริง ถูกปฏิเสธด้วย InvalidArgumentException', $threw3);
    echo "    -> ข้อความจริง: {$exMsg3}\n";

    // -----------------------------------------------------------
    // ข้อ 4: createTorDocument() ไม่ระบุ committee_id เลย (nullable) -> สร้างสำเร็จ ค่าเป็น NULL
    // (ใช้ร่างนี้สำหรับข้อ 7 ด้วย เพราะยังไม่มีสเปกเลย)
    // -----------------------------------------------------------
    $tor4Id = createTorDocument(
        [
            'procurement_request_id' => $fixtureRequestId,
            'title' => ITEM_PREFIX . '4 ไม่ระบุคณะกรรมการ',
            'prepared_date' => $today,
            'fiscal_year_id' => $fyId,
        ],
        $userA
    );
    $tor4 = torDocumentGet($tor4Id);
    check('4. สร้างสำเร็จโดยไม่ระบุ committee_id', $tor4 !== null);
    check('4. committee_id เป็น NULL', $tor4['committee_id'] === null);

    // -----------------------------------------------------------
    // ข้อ 5: addTorSpec() เพิ่มสำเร็จหลายข้อ spec_no เรียงอัตโนมัติ 1, 2, 3 ถูกต้อง
    // -----------------------------------------------------------
    $specNo1 = addTorSpec($tor1Id, ['description' => 'สเปกข้อที่หนึ่ง', 'quantity' => 1, 'unit' => 'เครื่อง']);
    $specNo2 = addTorSpec($tor1Id, ['description' => 'สเปกข้อที่สอง', 'quantity' => 2, 'unit' => 'ชิ้น', 'note' => 'หมายเหตุ']);
    $specNo3 = addTorSpec($tor1Id, ['description' => 'สเปกข้อที่สาม']);
    check('5. spec_no ข้อแรกเป็น 1', $specNo1 === 1);
    check('5. spec_no ข้อสองเป็น 2', $specNo2 === 2);
    check('5. spec_no ข้อสามเป็น 3', $specNo3 === 3);

    // -----------------------------------------------------------
    // ข้อ 6: addTorSpec() ไม่ระบุ description -> InvalidArgumentException
    // -----------------------------------------------------------
    $threw6 = false;
    try {
        addTorSpec($tor1Id, ['description' => '']);
    } catch (InvalidArgumentException $e) { $threw6 = true; }
    check('6. addTorSpec() ไม่ระบุ description ถูกปฏิเสธด้วย InvalidArgumentException', $threw6);

    // -----------------------------------------------------------
    // ข้อ 7: finalizeTorDocument() ก่อนมีสเปกเลย -> RuntimeException มีคำว่า "ยังไม่มีสเปก"
    // (ใช้ tor4Id ซึ่งยังไม่มี addTorSpec() เรียกเลย)
    // -----------------------------------------------------------
    $threw7 = false;
    $exMsg7 = '';
    try {
        finalizeTorDocument($tor4Id, $userA);
    } catch (RuntimeException $e) { $threw7 = true; $exMsg7 = $e->getMessage(); }
    check('7. finalizeTorDocument() ก่อนมีสเปกเลย ถูกปฏิเสธด้วย RuntimeException', $threw7);
    check('7. ข้อความมีคำว่า "ยังไม่มีสเปก"', strpos($exMsg7, 'ยังไม่มีสเปก') !== false);
    echo "    -> ข้อความจริง: {$exMsg7}\n";
    $tor4AfterFail = torDocumentGet($tor4Id);
    check('7. หลังล้มเหลว tor4 ยังเป็น draft เหมือนเดิม', $tor4AfterFail['status'] === 'draft');

    // -----------------------------------------------------------
    // ข้อ 8: finalizeTorDocument() สำเร็จหลังมีสเปกแล้ว (tor1Id มี 3 สเปกจากข้อ 5)
    // -> status='finalized', doc_no ขึ้นต้นด้วย ทข., finalized_at ไม่เป็น NULL
    // -----------------------------------------------------------
    $result8 = finalizeTorDocument($tor1Id, $userA);
    check('8. finalizeTorDocument คืน array', is_array($result8));
    check('8. spec_count ในผลลัพธ์เท่ากับ 3', $result8['spec_count'] === 3);
    $tor1AfterFinalize = torDocumentGet($tor1Id);
    check("8. status เปลี่ยนเป็น 'finalized'", $tor1AfterFinalize['status'] === 'finalized');
    check('8. doc_no ไม่เป็น NULL และตรงรูปแบบ ' . $torType['prefix'] . 'xxx/ปีงบ',
        $tor1AfterFinalize['doc_no'] !== null && preg_match($docNoPattern, $tor1AfterFinalize['doc_no']) === 1);
    check('8. finalized_at ไม่เป็น NULL', $tor1AfterFinalize['finalized_at'] !== null);
    echo "    -> doc_no ที่ได้จริง: {$tor1AfterFinalize['doc_no']}\n";

    // -----------------------------------------------------------
    // ข้อ 9: addTorSpec() หลัง finalize ไปแล้ว -> RuntimeException มีคำว่า "ปิดร่างไปแล้ว"
    // -----------------------------------------------------------
    $threw9 = false;
    $exMsg9 = '';
    try {
        addTorSpec($tor1Id, ['description' => 'สเปกที่พยายามเพิ่มหลังปิดร่าง']);
    } catch (RuntimeException $e) { $threw9 = true; $exMsg9 = $e->getMessage(); }
    check('9. addTorSpec() หลัง finalize ถูกปฏิเสธด้วย RuntimeException', $threw9);
    check('9. ข้อความมีคำว่า "ปิดร่างไปแล้ว"', strpos($exMsg9, 'ปิดร่างไปแล้ว') !== false);
    echo "    -> ข้อความจริง: {$exMsg9}\n";

    // -----------------------------------------------------------
    // ข้อ 10: finalizeTorDocument() ปิดซ้ำ -> RuntimeException มีคำว่า "ปิดซ้ำไม่ได้"
    // -----------------------------------------------------------
    $threw10 = false;
    $exMsg10 = '';
    try {
        finalizeTorDocument($tor1Id, $userA);
    } catch (RuntimeException $e) { $threw10 = true; $exMsg10 = $e->getMessage(); }
    check('10. finalizeTorDocument() ปิดซ้ำ ถูกปฏิเสธด้วย RuntimeException', $threw10);
    check('10. ข้อความมีคำว่า "ปิดซ้ำไม่ได้"', strpos($exMsg10, 'ปิดซ้ำไม่ได้') !== false);
    echo "    -> ข้อความจริง: {$exMsg10}\n";

    // -----------------------------------------------------------
    // ข้อ 11: torDocumentGet() คืน specs เรียงตาม spec_no, request_title/committee_type join ถูกต้อง
    // -----------------------------------------------------------
    check('11. torDocumentGet: specs มี 3 แถวตรงกับที่เพิ่ม', count($tor1AfterFinalize['specs']) === 3);
    $specNosInOrder = array_column($tor1AfterFinalize['specs'], 'spec_no');
    check('11. torDocumentGet: specs เรียงตาม spec_no (1,2,3)', $specNosInOrder === [1, 2, 3]);
    check('11. torDocumentGet: request_title ตรงกับ procurement_requests.title ของรายงานที่อ้างอิง',
        $tor1AfterFinalize['request_title'] === $fixtureRequest['title']);
    check('11. torDocumentGet: committee_type ตรงกับ committees.committee_type ของคณะกรรมการที่อ้างอิง',
        $tor1AfterFinalize['committee_type'] === $fixtureCommittee['committee_type']);
    $tor4Full = torDocumentGet($tor4Id);
    check('11. torDocumentGet: tor4 (ไม่ได้ระบุคณะกรรมการ) committee_type เป็น NULL',
        $tor4Full['committee_type'] === null);

    // -----------------------------------------------------------
    // ข้อ 12: torDocumentList() กรองตาม status/procurement_request_id ถูกต้อง
    // -----------------------------------------------------------
    $draftList = torDocumentList(['status' => 'draft']);
    $draftIds = array_column($draftList, 'id');
    check('12. torDocumentList(status=draft) มี tor4 (ยัง draft) อยู่ในผล', in_array($tor4Id, $draftIds, true));
    check('12. torDocumentList(status=draft) ไม่มี tor1 (finalized แล้ว) อยู่ในผล', !in_array($tor1Id, $draftIds, true));
    $allStatusDraft = true;
    foreach ($draftList as $row) {
        if ($row['status'] !== 'draft') { $allStatusDraft = false; break; }
    }
    check('12. ทุกแถวที่คืนมามี status = draft จริง', $allStatusDraft);

    $finalizedList = torDocumentList(['status' => 'finalized', 'procurement_request_id' => $fixtureRequestId]);
    $finalizedIds = array_column($finalizedList, 'id');
    check('12. torDocumentList(status=finalized, procurement_request_id) มี tor1 อยู่ในผล', in_array($tor1Id, $finalizedIds, true));
    check('12. torDocumentList(status=finalized, procurement_request_id) ไม่มี tor4 (draft) อยู่ในผล', !in_array($tor4Id, $finalizedIds, true));

    $byRequestList = torDocumentList(['procurement_request_id' => $fixtureRequestId]);
    $byRequestIds = array_column($byRequestList, 'id');
    check('12. torDocumentList(procurement_request_id) มีทั้ง tor1 และ tor4',
        in_array($tor1Id, $byRequestIds, true) && in_array($tor4Id, $byRequestIds, true));

    // -----------------------------------------------------------
    // ข้อ 13: zero-trace บนความล้มเหลวกลางทาง (finalizeTorDocument) — เรียกภายใน transaction
    // ที่ผู้เรียกเปิดเองแล้วสั่ง rollBack() ทันทีหลังเรียกสำเร็จ
    // -----------------------------------------------------------
    $tor13Id = createTorDocument(
        [
            'procurement_request_id' => $fixtureRequestId,
            'title' => ITEM_PREFIX . '13 rollback',
            'prepared_date' => $today,
            'fiscal_year_id' => $fyId,
        ],
        $userA
    );
    addTorSpec($tor13Id, ['description' => 'สเปกเดียวก่อน rollback']);

    $counterBefore13 = currentDocCounterNo($pdo, $fyId, 'tor');

    $pdo->beginTransaction();
    $result13 = finalizeTorDocument($tor13Id, $userA);
    check('setup ข้อ 13: finalizeTorDocument() ภายใน transaction ของผู้เรียกสำเร็จ (คืน array)', is_array($result13));
    $pdo->rollBack();

    $counterAfter13 = currentDocCounterNo($pdo, $fyId, 'tor');
    $tor13AfterRollback = torDocumentGet($tor13Id);
    check('13. หลัง rollBack tor_documents.status ยังเป็น draft', $tor13AfterRollback['status'] === 'draft');
    check('13. หลัง rollBack tor_documents.doc_no ยังเป็น NULL', $tor13AfterRollback['doc_no'] === null);
    check('13. current_no ของ doc_counters (tor) กลับไปเท่าเดิมก่อนเรียก (เลขที่ปลดปล่อยคืนตาม rollback)',
        $counterAfter13 === $counterBefore13);
    echo "    -> current_no ก่อน={$counterBefore13} หลัง rollback={$counterAfter13}\n";

    echo "ALL CHECKS RAN\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
} finally {
    // rollBack ก่อนเสมอถ้ายังมี transaction ค้างอยู่ (เช่น exception กลางคันนอกเหนือจากที่ดักไว้แล้ว)
    // ต้องทำก่อน cleanup ไม่งั้น DELETE ของ cleanup จะกลายเป็นส่วนหนึ่งของ transaction ที่ค้างอยู่นั้นไปด้วย
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    cleanupTorTestData($pdo);

    // ตรวจซ้ำว่าเหลือ 0 แถวจริง
    $leftTorDocs = (int)$pdo->query("SELECT COUNT(*) FROM tor_documents WHERE title LIKE '" . ITEM_PREFIX . "%'")->fetchColumn();
    $leftTorSpecs = (int)$pdo->query("SELECT COUNT(*) FROM tor_specs ts WHERE NOT EXISTS (SELECT 1 FROM tor_documents td WHERE td.id = ts.tor_document_id)")->fetchColumn();
    $leftRequests = (int)$pdo->query("SELECT COUNT(*) FROM procurement_requests WHERE title LIKE '" . ITEM_PREFIX . "%'")->fetchColumn();
    $leftItems = (int)$pdo->query("SELECT COUNT(*) FROM procurement_request_items pri WHERE NOT EXISTS (SELECT 1 FROM procurement_requests pr WHERE pr.id = pri.request_id)")->fetchColumn();
    $leftCommittees = (int)$pdo->query("SELECT COUNT(*) FROM committees WHERE purpose LIKE '" . ITEM_PREFIX . "%' OR committee_type LIKE '" . ITEM_PREFIX . "%'")->fetchColumn();
    $leftMembers = (int)$pdo->query("SELECT COUNT(*) FROM committee_members cm WHERE NOT EXISTS (SELECT 1 FROM committees c WHERE c.id = cm.committee_id)")->fetchColumn();
    echo "cleanup: tor_documents เหลือ {$leftTorDocs} แถว (ต้องเป็น 0)\n";
    echo "cleanup: tor_specs กำพร้าเหลือ {$leftTorSpecs} แถว (ต้องเป็น 0)\n";
    echo "cleanup: procurement_requests fixture เหลือ {$leftRequests} แถว (ต้องเป็น 0)\n";
    echo "cleanup: procurement_request_items กำพร้าเหลือ {$leftItems} แถว (ต้องเป็น 0)\n";
    echo "cleanup: committees fixture เหลือ {$leftCommittees} แถว (ต้องเป็น 0)\n";
    echo "cleanup: committee_members กำพร้าเหลือ {$leftMembers} แถว (ต้องเป็น 0)\n";
    if ($leftTorDocs !== 0 || $leftTorSpecs !== 0 || $leftRequests !== 0 || $leftItems !== 0 || $leftCommittees !== 0 || $leftMembers !== 0) {
        $anyFail = true;
        echo "FAIL - cleanup ไม่สมบูรณ์\n";
    }
}

exit($anyFail ? 1 : 0);
