<?php
// tools/verify_templates.php — verifies createTemplate()/updateTemplateBody()/setTemplateActive()/
// addTemplateField()/removeTemplateField()/templateGet()/templateGetByCode()/templateList()
// ใน src/modules/documents/templates.php ครอบคลุม 14 กรณีตาม
// Doc/superpowers/plans/2026-09-18-F01-document-templates.md (Task 3 Step 2)
//
// doc_templates ไม่มี FK ไปหาตารางธุรกิจใด ๆ นอกจาก users จึงไม่ต้องมี fixture จากโมดูลอื่น
// ลบข้อมูลทดสอบทั้งก่อนและหลัง (code ขึ้นต้นด้วย prefix ทดสอบ __tpltest_)
//
// Run: /c/xampp/php/php.exe tools/verify_templates.php
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/modules/documents/templates.php';

class VerifyCheckFailed extends RuntimeException {}

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

const ITEM_PREFIX = '__tpltest_';

/**
 * ลบข้อมูลทดสอบทั้งหมด (code ขึ้นต้น __tpltest_) เรียกทั้งก่อนเริ่มและตอนจบ
 *
 * ลำดับการลบ: doc_template_fields ถูกลบอัตโนมัติผ่าน FK CASCADE ตอนลบ doc_templates
 * แต่ลบตรงไว้กันเหนียวก่อนลบ doc_templates เอง
 */
function cleanupTemplateTestData(PDO $pdo): void {
    $stmt = $pdo->prepare("SELECT id FROM `doc_templates` WHERE code LIKE ?");
    $stmt->execute([ITEM_PREFIX . '%']);
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $pdo->prepare("DELETE FROM `doc_template_fields` WHERE template_id IN ({$in})")->execute($ids);
        $pdo->prepare("DELETE FROM `doc_templates` WHERE id IN ({$in})")->execute($ids);
    }
}

// เผื่อรันครั้งก่อนตายกลางคันแล้วเหลือขยะไว้ — เคลียร์ก่อนเริ่มเสมอ
cleanupTemplateTestData($pdo);

$anyFail = false;

try {
    $userRow = $pdo->query("SELECT id FROM `users` ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    check('setup: มีผู้ใช้จริงอย่างน้อย 1 คน', $userRow !== false);
    $userA = (int)$userRow['id'];
    echo "    -> ใช้ผู้ใช้จริงทดสอบ: userA={$userA}\n";

    // id ที่ไม่มีอยู่จริงแน่ๆ
    $bogusTemplateId = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) + 999999 FROM `doc_templates`")->fetchColumn();
    $bogusFieldId = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) + 999999 FROM `doc_template_fields`")->fetchColumn();

    // -----------------------------------------------------------
    // ข้อ 1: createTemplate() สร้างสำเร็จ version=1, is_active=1
    // -----------------------------------------------------------
    $tpl1Id = createTemplate([
        'code' => ITEM_PREFIX . 'tpl1',
        'name_th' => ITEM_PREFIX . 'แม่แบบทดสอบหนึ่ง',
        'body_html' => '<p>เนื้อหาเริ่มต้น</p>',
        'paper_size' => 'A4',
    ], $userA);
    check('1. createTemplate คืน id ของ doc_templates ที่สร้าง', $tpl1Id > 0);

    $tpl1 = templateGet($tpl1Id);
    check('1. templateGet พบแม่แบบที่เพิ่งสร้าง', $tpl1 !== null);
    check('1. version = 1', (int)$tpl1['version'] === 1);
    check('1. is_active = 1', (int)$tpl1['is_active'] === 1);

    // -----------------------------------------------------------
    // ข้อ 2: createTemplate() ด้วย code ซ้ำ -> throw InvalidArgumentException
    // -----------------------------------------------------------
    $threw2 = false;
    $exMsg2 = '';
    try {
        createTemplate([
            'code' => ITEM_PREFIX . 'tpl1',
            'name_th' => ITEM_PREFIX . 'ชื่อซ้ำ',
        ], $userA);
    } catch (InvalidArgumentException $e) { $threw2 = true; $exMsg2 = $e->getMessage(); }
    check('2. createTemplate ด้วย code ซ้ำ ถูกปฏิเสธด้วย InvalidArgumentException', $threw2);
    echo "    -> ข้อความจริง: {$exMsg2}\n";

    // -----------------------------------------------------------
    // ข้อ 3: createTemplate() ด้วย code มีตัวพิมพ์ใหญ่/อักขระพิเศษ -> throw InvalidArgumentException
    // -----------------------------------------------------------
    $threw3a = false;
    try {
        createTemplate([
            'code' => ITEM_PREFIX . 'TPL-Upper',
            'name_th' => ITEM_PREFIX . 'พิมพ์ใหญ่',
        ], $userA);
    } catch (InvalidArgumentException $e) { $threw3a = true; }
    check('3a. createTemplate ด้วย code ตัวพิมพ์ใหญ่ ถูกปฏิเสธด้วย InvalidArgumentException', $threw3a);

    $threw3b = false;
    try {
        createTemplate([
            'code' => ITEM_PREFIX . 'tpl#bad',
            'name_th' => ITEM_PREFIX . 'อักขระพิเศษ',
        ], $userA);
    } catch (InvalidArgumentException $e) { $threw3b = true; }
    check('3b. createTemplate ด้วย code มีอักขระพิเศษ ถูกปฏิเสธด้วย InvalidArgumentException', $threw3b);

    // -----------------------------------------------------------
    // ข้อ 4: createTemplate() ด้วย paper_size ไม่ถูกต้อง -> throw InvalidArgumentException
    // -----------------------------------------------------------
    $threw4 = false;
    $exMsg4 = '';
    try {
        createTemplate([
            'code' => ITEM_PREFIX . 'tpl4',
            'name_th' => ITEM_PREFIX . 'กระดาษผิด',
            'paper_size' => 'A3',
        ], $userA);
    } catch (InvalidArgumentException $e) { $threw4 = true; $exMsg4 = $e->getMessage(); }
    check('4. createTemplate ด้วย paper_size ไม่ถูกต้อง ถูกปฏิเสธด้วย InvalidArgumentException', $threw4);
    echo "    -> ข้อความจริง: {$exMsg4}\n";

    // -----------------------------------------------------------
    // ข้อ 5: updateTemplateBody() สำเร็จ -> body_html เปลี่ยน, version เพิ่มขึ้น 1
    // เรียกซ้ำสองครั้งติดกัน ยืนยัน version เป็น 1->2->3
    // -----------------------------------------------------------
    updateTemplateBody($tpl1Id, '<p>เนื้อหาแก้ไขครั้งที่หนึ่ง</p>', $userA);
    $tpl1AfterUpdate1 = templateGet($tpl1Id);
    check('5a. updateTemplateBody ครั้งที่หนึ่ง body_html เปลี่ยนตรงตามที่ส่งเข้าไป',
        $tpl1AfterUpdate1['body_html'] === '<p>เนื้อหาแก้ไขครั้งที่หนึ่ง</p>');
    check('5a. updateTemplateBody ครั้งที่หนึ่ง version เพิ่มจาก 1 เป็น 2', (int)$tpl1AfterUpdate1['version'] === 2);

    updateTemplateBody($tpl1Id, '<p>เนื้อหาแก้ไขครั้งที่สอง</p>', $userA);
    $tpl1AfterUpdate2 = templateGet($tpl1Id);
    check('5b. updateTemplateBody ครั้งที่สอง body_html เปลี่ยนตรงตามที่ส่งเข้าไป',
        $tpl1AfterUpdate2['body_html'] === '<p>เนื้อหาแก้ไขครั้งที่สอง</p>');
    check('5b. updateTemplateBody ครั้งที่สอง version เพิ่มจาก 2 เป็น 3', (int)$tpl1AfterUpdate2['version'] === 3);

    // -----------------------------------------------------------
    // ข้อ 6: updateTemplateBody() บนแม่แบบที่ไม่มีจริง -> throw InvalidArgumentException
    // -----------------------------------------------------------
    $threw6 = false;
    $exMsg6 = '';
    try {
        updateTemplateBody($bogusTemplateId, '<p>ไม่มีทางสำเร็จ</p>', $userA);
    } catch (InvalidArgumentException $e) { $threw6 = true; $exMsg6 = $e->getMessage(); }
    check('6. updateTemplateBody บนแม่แบบที่ไม่มีจริง ถูกปฏิเสธด้วย InvalidArgumentException', $threw6);
    echo "    -> ข้อความจริง: {$exMsg6}\n";

    // -----------------------------------------------------------
    // ข้อ 7: setTemplateActive() สำเร็จทั้งสองทิศทาง (ปิด->เปิด->ปิด)
    // -----------------------------------------------------------
    setTemplateActive($tpl1Id, false);
    $tpl1AfterDeactivate = templateGet($tpl1Id);
    check('7a. setTemplateActive(false) is_active = 0', (int)$tpl1AfterDeactivate['is_active'] === 0);

    setTemplateActive($tpl1Id, true);
    $tpl1AfterActivate = templateGet($tpl1Id);
    check('7b. setTemplateActive(true) is_active = 1', (int)$tpl1AfterActivate['is_active'] === 1);

    setTemplateActive($tpl1Id, false);
    $tpl1AfterDeactivate2 = templateGet($tpl1Id);
    check('7c. setTemplateActive(false) อีกครั้ง is_active = 0', (int)$tpl1AfterDeactivate2['is_active'] === 0);

    // เปิดกลับไว้ใช้ในข้อถัดไป
    setTemplateActive($tpl1Id, true);

    // -----------------------------------------------------------
    // ข้อ 8: addTemplateField() สำเร็จ, sort_order เรียงอัตโนมัติ (เพิ่ม 3 ฟิลด์ ยืนยัน sort_order 1,2,3)
    // -----------------------------------------------------------
    $field1Id = addTemplateField($tpl1Id, ['field_key' => 'name', 'label_th' => 'ชื่อ'], $userA);
    check('8a. addTemplateField ฟิลด์ที่หนึ่งคืน id', $field1Id > 0);

    $field2Id = addTemplateField($tpl1Id, ['field_key' => 'amount', 'label_th' => 'จำนวนเงิน'], $userA);
    check('8b. addTemplateField ฟิลด์ที่สองคืน id', $field2Id > 0);

    $field3Id = addTemplateField($tpl1Id, ['field_key' => 'items', 'label_th' => 'รายการ', 'is_loop' => true], $userA);
    check('8c. addTemplateField ฟิลด์ที่สามคืน id', $field3Id > 0);

    $tpl1WithFields = templateGet($tpl1Id);
    $fieldSortOrders = array_column($tpl1WithFields['fields'], 'sort_order', 'id');
    check('8. sort_order ของฟิลด์ที่หนึ่ง = 1', (int)$fieldSortOrders[$field1Id] === 1);
    check('8. sort_order ของฟิลด์ที่สอง = 2', (int)$fieldSortOrders[$field2Id] === 2);
    check('8. sort_order ของฟิลด์ที่สาม = 3', (int)$fieldSortOrders[$field3Id] === 3);

    // -----------------------------------------------------------
    // ข้อ 9: addTemplateField() ด้วย field_key ซ้ำในแม่แบบเดียวกัน -> throw InvalidArgumentException
    // -----------------------------------------------------------
    $threw9 = false;
    $exMsg9 = '';
    try {
        addTemplateField($tpl1Id, ['field_key' => 'name', 'label_th' => 'ชื่อซ้ำ'], $userA);
    } catch (InvalidArgumentException $e) { $threw9 = true; $exMsg9 = $e->getMessage(); }
    check('9. addTemplateField ด้วย field_key ซ้ำ ถูกปฏิเสธด้วย InvalidArgumentException', $threw9);
    echo "    -> ข้อความจริง: {$exMsg9}\n";

    // -----------------------------------------------------------
    // ข้อ 10: addTemplateField() บนแม่แบบที่ไม่มีจริง -> throw InvalidArgumentException
    // -----------------------------------------------------------
    $threw10 = false;
    $exMsg10 = '';
    try {
        addTemplateField($bogusTemplateId, ['field_key' => 'x', 'label_th' => 'x'], $userA);
    } catch (InvalidArgumentException $e) { $threw10 = true; $exMsg10 = $e->getMessage(); }
    check('10. addTemplateField บนแม่แบบที่ไม่มีจริง ถูกปฏิเสธด้วย InvalidArgumentException', $threw10);
    echo "    -> ข้อความจริง: {$exMsg10}\n";

    // -----------------------------------------------------------
    // ข้อ 11: removeTemplateField() สำเร็จ, ลบรหัสที่ไม่มีจริง -> throw InvalidArgumentException
    // -----------------------------------------------------------
    removeTemplateField($field2Id);
    $tpl1AfterRemove = templateGet($tpl1Id);
    $remainingFieldIds = array_column($tpl1AfterRemove['fields'], 'id');
    check('11a. removeTemplateField สำเร็จ ฟิลด์ที่ลบหายไปจากรายการ', !in_array($field2Id, $remainingFieldIds, true));

    $threw11b = false;
    $exMsg11b = '';
    try {
        removeTemplateField($bogusFieldId);
    } catch (InvalidArgumentException $e) { $threw11b = true; $exMsg11b = $e->getMessage(); }
    check('11b. removeTemplateField ลบรหัสที่ไม่มีจริง ถูกปฏิเสธด้วย InvalidArgumentException', $threw11b);
    echo "    -> ข้อความจริง: {$exMsg11b}\n";

    // -----------------------------------------------------------
    // ข้อ 12: templateGet() คืน fields[] เรียงตาม sort_order ถูกต้อง, คืน null เมื่อไม่พบ
    // -----------------------------------------------------------
    $tpl1Final = templateGet($tpl1Id);
    $finalFieldKeys = array_column($tpl1Final['fields'], 'field_key');
    check('12a. templateGet คืน fields เรียงตาม sort_order ถูกต้อง (name, items)',
        $finalFieldKeys === ['name', 'items']);

    $notFound = templateGet($bogusTemplateId);
    check('12b. templateGet คืน null เมื่อไม่พบแม่แบบ', $notFound === null);

    // -----------------------------------------------------------
    // ข้อ 13: templateGetByCode() คืนเฉพาะแม่แบบที่ is_active=1
    // (สร้างแม่แบบแล้วปิดใช้งาน ยืนยันว่า templateGetByCode() คืน null)
    // -----------------------------------------------------------
    $tpl13Id = createTemplate([
        'code' => ITEM_PREFIX . 'tpl13',
        'name_th' => ITEM_PREFIX . 'แม่แบบทดสอบสิบสาม',
    ], $userA);
    check('setup ข้อ 13: สร้างแม่แบบสำเร็จ', $tpl13Id > 0);

    $foundActive = templateGetByCode(ITEM_PREFIX . 'tpl13');
    check('13a. templateGetByCode คืนแม่แบบที่ is_active=1 ได้ถูกต้อง',
        $foundActive !== null && (int)$foundActive['id'] === $tpl13Id);

    setTemplateActive($tpl13Id, false);
    $notFoundInactive = templateGetByCode(ITEM_PREFIX . 'tpl13');
    check('13b. templateGetByCode คืน null เมื่อแม่แบบ is_active=0', $notFoundInactive === null);

    // -----------------------------------------------------------
    // ข้อ 14: templateList() กรองตาม is_active ถูกต้อง
    // (tpl1Id: is_active=1 (เปิดไว้ในข้อ 7), tpl13Id: is_active=0 (ปิดไว้ในข้อ 13b))
    // -----------------------------------------------------------
    $activeList = templateList(['is_active' => 1]);
    $activeIds = array_column($activeList, 'id');
    check('14a. templateList(is_active=1) มี tpl1 อยู่ในผล', in_array($tpl1Id, $activeIds, true));
    check('14a. templateList(is_active=1) ไม่มี tpl13 (ปิดใช้งานแล้ว) อยู่ในผล', !in_array($tpl13Id, $activeIds, true));

    $inactiveList = templateList(['is_active' => 0]);
    $inactiveIds = array_column($inactiveList, 'id');
    check('14b. templateList(is_active=0) มี tpl13 อยู่ในผล', in_array($tpl13Id, $inactiveIds, true));
    check('14b. templateList(is_active=0) ไม่มี tpl1 (เปิดใช้งานอยู่) อยู่ในผล', !in_array($tpl1Id, $inactiveIds, true));

    $allList = templateList();
    $allIds = array_column($allList, 'id');
    check('14c. templateList() ไม่ระบุ filter คืนทั้งหมด (มีทั้ง tpl1 และ tpl13)',
        in_array($tpl1Id, $allIds, true) && in_array($tpl13Id, $allIds, true));

    echo "ALL CHECKS RAN\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
} finally {
    cleanupTemplateTestData($pdo);

    // ตรวจซ้ำว่าเหลือ 0 แถวจริง
    $leftTemplates = (int)$pdo->query("SELECT COUNT(*) FROM `doc_templates` WHERE code LIKE '" . ITEM_PREFIX . "%'")->fetchColumn();
    $leftFields = (int)$pdo->query("SELECT COUNT(*) FROM `doc_template_fields` df WHERE NOT EXISTS (SELECT 1 FROM `doc_templates` dt WHERE dt.id = df.template_id)")->fetchColumn();
    echo "cleanup: doc_templates เหลือ {$leftTemplates} แถว (ต้องเป็น 0)\n";
    echo "cleanup: doc_template_fields กำพร้าเหลือ {$leftFields} แถว (ต้องเป็น 0)\n";
    if ($leftTemplates !== 0 || $leftFields !== 0) {
        $anyFail = true;
        echo "FAIL - cleanup ไม่สมบูรณ์\n";
    }
}

exit($anyFail ? 1 : 0);
