<?php
// tools/verify_committees.php — verifies committeeCreate()/committeeGet()/committeeList()/
// committeeDissolve() ใน src/modules/procurement/committees.php ครอบคลุม 9 กรณีตาม
// d02-task2-brief.md
//
// สร้างผู้ใช้ทดสอบตรงด้วย SQL (username ขึ้นต้น __cmttest_) ลบข้อมูลทดสอบทั้งก่อนเริ่มและตอนจบ
// เทียบ current_no ของ doc_counters (cmd) ก่อน/หลังการเรียกที่คาดว่าจะถูกปฏิเสธ เหมือนวิธีที่
// tools/verify_asset_disposal.php ทำกับ doc_type='disp'
//
// Run: /c/xampp/php/php.exe tools/verify_committees.php
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/functions.php';
require_once __DIR__ . '/../src/modules/procurement/committees.php';

class VerifyCheckFailed extends RuntimeException {}

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

const USER_PREFIX = '__cmttest_';

/**
 * ลบข้อมูลทดสอบทั้งหมด (username ขึ้นต้น __cmttest_) เรียกทั้งก่อนเริ่มและตอนจบ
 *
 * ลำดับการลบ: หา committee_id ทั้งหมดที่มีสมาชิกเป็นผู้ใช้ทดสอบก่อน แล้วลบ committees
 * (cascade ลบ committee_members ให้อัตโนมัติผ่าน ON DELETE CASCADE) ก่อนค่อยลบ users เอง —
 * fk_committeemember_user เป็น ON DELETE RESTRICT ถ้าลบ users ก่อนจะ fail ทันที
 */
function cleanupCommitteeTestData(PDO $pdo): void {
    $stmt = $pdo->prepare("SELECT id FROM `users` WHERE username LIKE ?");
    $stmt->execute([USER_PREFIX . '%']);
    $userIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if ($userIds) {
        $in = implode(',', array_fill(0, count($userIds), '?'));
        $cStmt = $pdo->prepare("SELECT DISTINCT committee_id FROM `committee_members` WHERE user_id IN ({$in})");
        $cStmt->execute($userIds);
        $committeeIds = $cStmt->fetchAll(PDO::FETCH_COLUMN);

        if ($committeeIds) {
            $inC = implode(',', array_fill(0, count($committeeIds), '?'));
            $pdo->prepare("DELETE FROM `committees` WHERE id IN ({$inC})")->execute($committeeIds);
        }

        $pdo->prepare("DELETE FROM `users` WHERE id IN ({$in})")->execute($userIds);
    }
}

/** สร้างผู้ใช้ทดสอบตรง ๆ ด้วย SQL คืน id */
function makeCommitteeTestUser(PDO $pdo, string $suffix): int {
    $stmt = $pdo->prepare(
        "INSERT INTO `users` (username, password, fullname, position, department, status)
         VALUES (?, ?, ?, ?, ?, 'active')"
    );
    $stmt->execute([
        USER_PREFIX . $suffix,
        password_hash('test1234', PASSWORD_DEFAULT),
        "ผู้ทดสอบคณะกรรมการ {$suffix}",
        "ตำแหน่งทดสอบ {$suffix}",
        'หน่วยทดสอบ',
    ]);
    return (int)$pdo->lastInsertId();
}

function currentDocCounterNo(PDO $pdo, int $fyId, string $code): int {
    $stmt = $pdo->prepare("SELECT current_no FROM doc_counters WHERE fiscal_year_id = ? AND doc_type_code = ?");
    $stmt->execute([$fyId, $code]);
    $v = $stmt->fetchColumn();
    return $v === false ? 0 : (int)$v;
}

// เผื่อรันครั้งก่อนตายกลางคันแล้วเหลือขยะไว้ — เคลียร์ก่อนเริ่มเสมอ
cleanupCommitteeTestData($pdo);

$anyFail = false;

try {
    $fyId = currentFiscalYearId();
    check('setup: มีปีงบประมาณปัจจุบัน', $fyId > 0);

    $cmdType = docTypeByCode('cmd');
    check('setup: doc_types มีชนิดเอกสาร cmd', $cmdType !== null);

    $userA = makeCommitteeTestUser($pdo, 'a');
    $userB = makeCommitteeTestUser($pdo, 'b');
    $userC = makeCommitteeTestUser($pdo, 'c');
    check('setup: สร้างผู้ใช้ทดสอบ 3 คนสำเร็จ', $userA > 0 && $userB > 0 && $userC > 0);

    // -----------------------------------------------------------
    // ข้อ 1: committeeCreate() สร้างสำเร็จพร้อมจ่ายเลขที่เอกสารทันที และมีสมาชิกครบ
    // -----------------------------------------------------------
    $id1 = committeeCreate(
        [
            'committee_type' => 'คณะกรรมการซื้อหรือจ้างโดยวิธีเฉพาะเจาะจง',
            'purpose'        => 'ทดสอบข้อ 1 — จัดซื้อวัสดุสำนักงาน',
            'appointed_date' => date('Y-m-d'),
            'fiscal_year_id' => $fyId,
        ],
        [
            ['user_id' => $userA, 'role_in_committee' => 'ประธานกรรมการ'],
            ['user_id' => $userB, 'role_in_committee' => 'กรรมการและเลขานุการ'],
        ],
        $userA
    );
    check('1. committeeCreate() คืน id > 0', $id1 > 0);

    $c1 = committeeGet($id1);
    check('1. committeeGet() หลังสร้างคืนแถวไม่ null', $c1 !== null);
    echo "    -> doc_no ที่ได้จริง: {$c1['doc_no']}\n";
    check('1. doc_no ขึ้นต้นด้วยคำนำหน้า ' . $cmdType['prefix'], strpos($c1['doc_no'], $cmdType['prefix']) === 0);
    check('1. status เริ่มต้นเป็น active', $c1['status'] === 'active');
    check('1. มีสมาชิกครบ 2 คนตามที่ส่งเข้าไป', count($c1['members']) === 2);

    // -----------------------------------------------------------
    // ข้อ 2: committeeCreate([], []) (ไม่มีสมาชิก) → throw InvalidArgumentException ไม่กินเลขทิ้ง
    // -----------------------------------------------------------
    $counterBefore2 = currentDocCounterNo($pdo, $fyId, 'cmd');
    $threw2 = false;
    try {
        committeeCreate([], []);
    } catch (InvalidArgumentException $e) {
        $threw2 = true;
    }
    $counterAfter2 = currentDocCounterNo($pdo, $fyId, 'cmd');
    check('2. ไม่มีสมาชิก ถูกปฏิเสธด้วย InvalidArgumentException', $threw2);
    check('2. current_no ของ doc_counters (cmd) ไม่ขยับเลย (ไม่กินเลขทิ้ง)', $counterAfter2 === $counterBefore2);
    echo "    -> current_no ก่อน={$counterBefore2} หลัง={$counterAfter2}\n";

    // -----------------------------------------------------------
    // ข้อ 3: สมาชิกที่ user_id ซ้ำกันเอง → throw InvalidArgumentException ("ถูกเพิ่มซ้ำ") ไม่กินเลขทิ้ง
    // -----------------------------------------------------------
    $counterBefore3 = currentDocCounterNo($pdo, $fyId, 'cmd');
    $threw3 = false;
    $exMsg3 = '';
    try {
        committeeCreate(
            [
                'committee_type' => 'คณะกรรมการตรวจรับพัสดุ',
                'purpose'        => 'ทดสอบข้อ 3 — สมาชิกซ้ำ',
                'appointed_date' => date('Y-m-d'),
                'fiscal_year_id' => $fyId,
            ],
            [
                ['user_id' => $userA, 'role_in_committee' => 'ประธานกรรมการ'],
                ['user_id' => $userA, 'role_in_committee' => 'กรรมการ'],
            ]
        );
    } catch (InvalidArgumentException $e) {
        $threw3 = true;
        $exMsg3 = $e->getMessage();
    }
    $counterAfter3 = currentDocCounterNo($pdo, $fyId, 'cmd');
    check('3. user_id ซ้ำกันเอง ถูกปฏิเสธด้วย InvalidArgumentException', $threw3);
    check('3. ข้อความมีคำว่า "ถูกเพิ่มซ้ำ"', strpos($exMsg3, 'ถูกเพิ่มซ้ำ') !== false);
    check('3. current_no ของ doc_counters (cmd) ไม่ขยับเลย', $counterAfter3 === $counterBefore3);
    echo "    -> ข้อความจริง: {$exMsg3}\n";

    // -----------------------------------------------------------
    // ข้อ 4: user_id ที่ไม่มีจริง → throw InvalidArgumentException ไม่กินเลขทิ้ง
    // -----------------------------------------------------------
    $counterBefore4 = currentDocCounterNo($pdo, $fyId, 'cmd');
    $bogusUserId = 999999999;
    $threw4 = false;
    try {
        committeeCreate(
            [
                'committee_type' => 'คณะกรรมการกำหนดราคากลาง',
                'purpose'        => 'ทดสอบข้อ 4 — user_id ไม่มีจริง',
                'appointed_date' => date('Y-m-d'),
                'fiscal_year_id' => $fyId,
            ],
            [
                ['user_id' => $bogusUserId, 'role_in_committee' => 'กรรมการ'],
            ]
        );
    } catch (InvalidArgumentException $e) {
        $threw4 = true;
    }
    $counterAfter4 = currentDocCounterNo($pdo, $fyId, 'cmd');
    check('4. user_id ที่ไม่มีจริง ถูกปฏิเสธด้วย InvalidArgumentException', $threw4);
    check('4. current_no ของ doc_counters (cmd) ไม่ขยับเลย', $counterAfter4 === $counterBefore4);

    // -----------------------------------------------------------
    // ข้อ 5: ไม่ระบุ role_in_committee ของสมาชิกคนใดคนหนึ่ง → throw InvalidArgumentException
    // -----------------------------------------------------------
    $threw5 = false;
    try {
        committeeCreate(
            [
                'committee_type' => 'คณะกรรมการตรวจรับพัสดุ',
                'purpose'        => 'ทดสอบข้อ 5 — ไม่ระบุตำแหน่ง',
                'appointed_date' => date('Y-m-d'),
                'fiscal_year_id' => $fyId,
            ],
            [
                ['user_id' => $userA, 'role_in_committee' => 'ประธานกรรมการ'],
                ['user_id' => $userB, 'role_in_committee' => ''],
            ]
        );
    } catch (InvalidArgumentException $e) {
        $threw5 = true;
    }
    check('5. ไม่ระบุ role_in_committee ถูกปฏิเสธด้วย InvalidArgumentException', $threw5);

    // -----------------------------------------------------------
    // ข้อ 6: committeeGet() คืนสมาชิกครบพร้อม fullname/position ที่ join มาถูกต้อง
    // -----------------------------------------------------------
    $c1again = committeeGet($id1);
    $memberA = null;
    $memberB = null;
    foreach ($c1again['members'] as $m) {
        if ((int)$m['user_id'] === $userA) $memberA = $m;
        if ((int)$m['user_id'] === $userB) $memberB = $m;
    }
    check('6. พบสมาชิก userA ในรายชื่อ', $memberA !== null);
    check('6. พบสมาชิก userB ในรายชื่อ', $memberB !== null);
    check('6. fullname ของ userA join ถูกต้อง', $memberA['fullname'] === 'ผู้ทดสอบคณะกรรมการ a');
    check('6. position ของ userA join ถูกต้อง', $memberA['position'] === 'ตำแหน่งทดสอบ a');
    check('6. role_in_committee ของ userA ตรงตามที่ส่งเข้าไป', $memberA['role_in_committee'] === 'ประธานกรรมการ');
    check('6. fullname ของ userB join ถูกต้อง', $memberB['fullname'] === 'ผู้ทดสอบคณะกรรมการ b');
    check('6. position ของ userB join ถูกต้อง', $memberB['position'] === 'ตำแหน่งทดสอบ b');
    check('6. role_in_committee ของ userB ตรงตามที่ส่งเข้าไป', $memberB['role_in_committee'] === 'กรรมการและเลขานุการ');

    // -----------------------------------------------------------
    // ข้อ 7 + 8: committeeList(status=active) ไม่คืนคณะกรรมการที่ยุบไปแล้ว
    //            committeeDissolve() สำเร็จ → status=dissolved คืน true → เรียกซ้ำคืน false
    // -----------------------------------------------------------
    $id7 = committeeCreate(
        [
            'committee_type' => 'คณะกรรมการซื้อหรือจ้างโดยวิธีเฉพาะเจาะจง',
            'purpose'        => 'ทดสอบข้อ 7/8 — จะยุบชุดนี้',
            'appointed_date' => date('Y-m-d'),
            'fiscal_year_id' => $fyId,
        ],
        [
            ['user_id' => $userC, 'role_in_committee' => 'กรรมการ'],
        ],
        $userA
    );
    check('setup ข้อ 7/8: สร้างคณะกรรมการที่จะยุบสำเร็จ', $id7 > 0);

    $del8a = committeeDissolve($id7, $userA);
    check('8. committeeDissolve() ครั้งแรกคืน true', $del8a === true);

    $c7 = committeeGet($id7);
    check('8. status เป็น dissolved หลังยุบ', $c7['status'] === 'dissolved');

    $del8b = committeeDissolve($id7, $userA);
    check('8. committeeDissolve() เรียกซ้ำคืน false', $del8b === false);

    $activeList = committeeList(['status' => 'active']);
    $activeIds = array_map(fn($r) => (int)$r['id'], $activeList);
    check('7. committeeList(active) มี id1 (ยังเป็น active)', in_array($id1, $activeIds, true));
    check('7. committeeList(active) ไม่มี id7 (ยุบไปแล้ว)', !in_array($id7, $activeIds, true));

    // -----------------------------------------------------------
    // ข้อ 9: zero-trace บนความล้มเหลวกลางทาง — เรียกภายใน transaction ที่ผู้เรียกเปิดเองแล้ว
    // rollBack ทันทีหลังเรียกสำเร็จ
    // -----------------------------------------------------------
    $counterBefore9 = currentDocCounterNo($pdo, $fyId, 'cmd');

    $pdo->beginTransaction();
    $id9 = committeeCreate(
        [
            'committee_type' => 'คณะกรรมการตรวจรับพัสดุ',
            'purpose'        => 'ทดสอบข้อ 9 — rollback',
            'appointed_date' => date('Y-m-d'),
            'fiscal_year_id' => $fyId,
        ],
        [
            ['user_id' => $userA, 'role_in_committee' => 'ประธานกรรมการ'],
            ['user_id' => $userB, 'role_in_committee' => 'กรรมการ'],
        ],
        $userA
    );
    check('setup ข้อ 9: committeeCreate ภายใน transaction ของผู้เรียกสำเร็จ (คืน id)', $id9 > 0);
    $pdo->rollBack();

    $counterAfter9 = currentDocCounterNo($pdo, $fyId, 'cmd');
    $committeeCount9 = (int)$pdo->query("SELECT COUNT(*) FROM committees WHERE id = {$id9}")->fetchColumn();
    $memberCount9 = (int)$pdo->query("SELECT COUNT(*) FROM committee_members WHERE committee_id = {$id9}")->fetchColumn();
    check('9. หลัง rollBack ไม่มีแถวใน committees เหลืออยู่เลย', $committeeCount9 === 0);
    check('9. หลัง rollBack ไม่มีแถวใน committee_members เหลืออยู่เลย', $memberCount9 === 0);
    check('9. current_no ของ doc_counters (cmd) กลับไปเท่าเดิมก่อนเรียก (เลขที่ปลดปล่อยคืนตาม rollback)',
        $counterAfter9 === $counterBefore9);
    echo "    -> current_no ก่อน={$counterBefore9} หลัง rollback={$counterAfter9}\n";

    echo "ALL CHECKS RAN\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
} finally {
    // rollBack ก่อนเสมอถ้ายังมี transaction ค้างอยู่ (เช่น exception กลางคันนอกเหนือจากที่ดักไว้แล้ว)
    // ต้องทำก่อน cleanup ไม่งั้น DELETE ของ cleanup จะกลายเป็นส่วนหนึ่งของ transaction ที่ค้างอยู่นั้นไปด้วย
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    cleanupCommitteeTestData($pdo);

    // ตรวจซ้ำว่าเหลือ 0 แถวจริง
    $leftUsers = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE username LIKE '" . USER_PREFIX . "%'")->fetchColumn();
    echo "cleanup: users(__cmttest_%) เหลือ {$leftUsers} แถว (ต้องเป็น 0)\n";
    if ($leftUsers !== 0) {
        $anyFail = true;
        echo "FAIL - cleanup ไม่สมบูรณ์\n";
    } else {
        echo "PASS - cleanup: ไม่เหลือผู้ใช้ทดสอบ (__cmttest_%) แม้แต่แถวเดียว\n";
    }
}

exit($anyFail ? 1 : 0);
