<?php
// tools/verify_renderer.php — verifies src/modules/documents/renderer.php
// (generateDocument()/generatedDocumentGet()/_sourceDataProviderName()) และ data provider 4
// ประเภท (prDocumentData()/committeeDocumentData()/torDocumentData()/contractDocumentData())
// ครอบคลุม 12 กรณีตาม F02 Task 2
// (Doc/superpowers/plans/2026-09-18-F02-document-generation.md)
//
// **นี่คือชุดทดสอบที่สำคัญที่สุดของแผน F02** เพราะพิสูจน์ว่าเอกสารที่พิมพ์แล้ว (snapshot ใน
// generated_document_bodies) เป็นค่าตายตัวจริง — ข้อ 9 พิสูจน์ว่าไม่เปลี่ยนตามข้อมูลต้นทางที่แก้
// ทีหลัง (ไม่ join สด) และข้อ 10 พิสูจน์ว่าไม่เปลี่ยนตามแม่แบบที่แก้ทีหลัง (ไม่ render ใหม่) —
// ข้อ 12 พิสูจน์ zero-trace เมื่อธุรกรรมของผู้เรียกถูก rollback (generateDocument() เข้าร่วม
// transaction ของผู้เรียกแทนที่จะเปิดของตัวเอง)
//
// ยึด pattern เดียวกับ tools/verify_inspections_finalize.php: fixture ผ่านฟังก์ชันจริงทั้งหมด
// (vendorCreate()/createProcurementRequest()/committeeCreate()/createTorDocument()+addTorSpec()+
// finalizeTorDocument()/createContract()/createTemplate()+addTemplateField()+updateTemplateBody()),
// สร้างแม่แบบทดสอบด้วย code ที่ไม่ชนกับแม่แบบจริง 4 แบบที่ยังไม่มีจนกว่าจะถึงแผน F03
// (__test_pr_form/__test_committee_order/__test_tor_form/__test_contract_form) ลบข้อมูลทดสอบ
// ทั้งก่อนและหลัง
//
// Run: /c/xampp/php/php.exe tools/verify_renderer.php
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/functions.php';
require_once __DIR__ . '/../src/modules/documents/renderer.php';
require_once __DIR__ . '/../src/modules/documents/template_engine.php';
require_once __DIR__ . '/../src/modules/documents/templates.php';
require_once __DIR__ . '/../src/modules/procurement/vendors.php';
require_once __DIR__ . '/../src/modules/procurement/requests.php';
require_once __DIR__ . '/../src/modules/procurement/committees.php';
require_once __DIR__ . '/../src/modules/procurement/tor.php';
require_once __DIR__ . '/../src/modules/contract/contracts.php';

class VerifyCheckFailed extends RuntimeException {}

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

const USER_PREFIX      = '__rndrtest_';
const VENDOR_PREFIX     = '__rndrtest_';
const REQUEST_PREFIX    = '__rndrtest_';
const COMMITTEE_PREFIX  = '__rndrtest_';
const TOR_PREFIX        = '__rndrtest_';
const CONTRACT_PREFIX   = '__rndrtest_';

const TEST_TEMPLATE_CODES = [
    '__test_pr_form',
    '__test_committee_order',
    '__test_tor_form',
    '__test_contract_form',
];

/**
 * ลบข้อมูลทดสอบทั้งหมด เรียกทั้งก่อนเริ่มและตอนจบ — ต้องเรียงลำดับตาม FK เสมอ:
 *   1. generated_documents ที่อ้างอิงแม่แบบทดสอบ (generated_document_bodies ลบตาม CASCADE)
 *   2. doc_templates ทดสอบ (doc_template_fields ลบตาม CASCADE)
 *   3. tor_documents fixture (tor_specs ลบตาม CASCADE) — ต้องทำก่อน procurement_requests เพราะ
 *      fk_tor_request เป็น RESTRICT (ไม่มี ON DELETE ระบุ = default RESTRICT)
 *   4. contracts fixture (contract_milestones ลบตาม CASCADE) — ต้องทำก่อน vendors เพราะ
 *      fk_contract_vendor เป็น RESTRICT
 *   5. committees fixture (committee_members ลบตาม CASCADE)
 *   6. procurement_requests fixture (procurement_request_items ลบตาม CASCADE)
 *   7. vendors fixture
 *   8. users ทดสอบ
 */
function cleanupRendererTestData(PDO $pdo): void {
    // 1. generated_documents ที่อ้างอิงแม่แบบทดสอบ
    $in = implode(',', array_fill(0, count(TEST_TEMPLATE_CODES), '?'));
    $tplStmt = $pdo->prepare("SELECT id FROM `doc_templates` WHERE code IN ({$in})");
    $tplStmt->execute(TEST_TEMPLATE_CODES);
    $tplIds = $tplStmt->fetchAll(PDO::FETCH_COLUMN);

    if ($tplIds) {
        $inT = implode(',', array_fill(0, count($tplIds), '?'));
        $pdo->prepare("DELETE FROM `generated_documents` WHERE template_id IN ({$inT})")->execute($tplIds);
    }

    // 2. doc_templates ทดสอบ
    $pdo->prepare("DELETE FROM `doc_templates` WHERE code IN ({$in})")->execute(TEST_TEMPLATE_CODES);

    // 3. tor_documents fixture
    $pdo->prepare("DELETE FROM `tor_documents` WHERE title LIKE ?")->execute([TOR_PREFIX . '%']);

    // 4. contracts fixture
    $pdo->prepare("DELETE FROM `contracts` WHERE title LIKE ?")->execute([CONTRACT_PREFIX . '%']);

    // 5. committees fixture
    $pdo->prepare("DELETE FROM `committees` WHERE purpose LIKE ?")->execute([COMMITTEE_PREFIX . '%']);

    // 6. procurement_requests fixture
    $pdo->prepare("DELETE FROM `procurement_requests` WHERE title LIKE ?")->execute([REQUEST_PREFIX . '%']);

    // 7. vendors fixture
    $pdo->prepare("DELETE FROM `vendors` WHERE vendor_code LIKE ?")->execute([VENDOR_PREFIX . '%']);

    // 8. users ทดสอบ
    $pdo->prepare("DELETE FROM `users` WHERE username LIKE ?")->execute([USER_PREFIX . '%']);
}

/** สร้างผู้ใช้ทดสอบตรง ๆ ด้วย SQL คืน id */
function makeRendererTestUser(PDO $pdo, string $suffix): int {
    $stmt = $pdo->prepare(
        "INSERT INTO `users` (username, password, fullname, position, department, status)
         VALUES (?, ?, ?, ?, ?, 'active')"
    );
    $stmt->execute([
        USER_PREFIX . $suffix,
        password_hash('test1234', PASSWORD_DEFAULT),
        "ผู้ทดสอบออกเอกสาร {$suffix}",
        "ตำแหน่งทดสอบ {$suffix}",
        'หน่วยทดสอบ',
    ]);
    return (int)$pdo->lastInsertId();
}

function generatedDocRow(PDO $pdo, int $id): ?array {
    $stmt = $pdo->prepare("SELECT * FROM `generated_documents` WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

function generatedBodyHtml(PDO $pdo, int $id): ?string {
    $stmt = $pdo->prepare("SELECT body_html FROM `generated_document_bodies` WHERE id = ?");
    $stmt->execute([$id]);
    $v = $stmt->fetchColumn();
    return $v === false ? null : (string)$v;
}

function templateVersion(PDO $pdo, int $id): int {
    $stmt = $pdo->prepare("SELECT version FROM `doc_templates` WHERE id = ?");
    $stmt->execute([$id]);
    return (int)$stmt->fetchColumn();
}

function globalCount(PDO $pdo, string $table): int {
    return (int)$pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
}

// เผื่อรันครั้งก่อนตายกลางคันแล้วเหลือขยะไว้ — เคลียร์ก่อนเริ่มเสมอ
cleanupRendererTestData($pdo);

$anyFail = false;

try {
    $fyId = currentFiscalYearId();
    check('setup: มีปีงบประมาณปัจจุบัน', $fyId > 0);

    $today = date('Y-m-d');

    // ---- ผู้ใช้ทดสอบ ----
    $userA = makeRendererTestUser($pdo, 'a');
    check('setup: สร้างผู้ใช้ทดสอบสำเร็จ', $userA > 0);

    // ---- ผู้ขาย fixture ----
    $vendorId = vendorCreate(
        ['vendor_code' => VENDOR_PREFIX . 'V001', 'name' => VENDOR_PREFIX . 'ผู้ขายทดสอบ'],
        $userA
    );
    check('setup: สร้างผู้ขาย fixture สำเร็จ', $vendorId > 0);

    // ---- procurement_requests fixture (2 รายการ) ----
    $prId = createProcurementRequest(
        [
            'title'              => REQUEST_PREFIX . 'จัดซื้อวัสดุทดสอบ',
            'procurement_method' => 'เฉพาะเจาะจง',
            'reason'             => 'ทดสอบ renderer',
            'vendor_id'          => $vendorId,
            'fiscal_year_id'     => $fyId,
        ],
        [
            ['item_name' => 'กระดาษ A4', 'quantity' => '10', 'unit' => 'รีม', 'estimated_unit_price' => '120.50'],
            ['item_name' => 'หมึกพิมพ์', 'quantity' => '2', 'unit' => 'กล่อง', 'estimated_unit_price' => '850.00'],
        ],
        $userA
    );
    check('setup: สร้างรายงานขอซื้อขอจ้าง fixture สำเร็จ', $prId > 0);
    $pdo->prepare("UPDATE `procurement_requests` SET status = 'approved' WHERE id = ?")->execute([$prId]);
    check('setup: อนุมัติรายงานขอซื้อขอจ้าง fixture สำเร็จ (status = approved)', procurementRequestGet($prId)['status'] === 'approved');

    // ---- committees fixture ----
    $committeeId = committeeCreate(
        [
            'committee_type' => 'คณะกรรมการจัดซื้อจัดจ้าง',
            'purpose'        => COMMITTEE_PREFIX . 'จัดซื้อวัสดุทดสอบ',
            'appointed_date' => $today,
            'fiscal_year_id' => $fyId,
        ],
        [
            ['user_id' => $userA, 'role_in_committee' => 'ประธานกรรมการ'],
        ],
        $userA
    );
    check('setup: สร้างคณะกรรมการ fixture สำเร็จ', $committeeId > 0);

    // ---- tor_documents fixture: finalized ----
    $torId = createTorDocument(
        [
            'procurement_request_id' => $prId,
            'committee_id'           => $committeeId,
            'title'                  => TOR_PREFIX . 'ขอบเขตงานทดสอบ',
            'prepared_date'          => $today,
            'fiscal_year_id'         => $fyId,
        ],
        $userA
    );
    check('setup: สร้างร่าง TOR fixture สำเร็จ', $torId > 0);
    addTorSpec($torId, ['description' => 'สเปกข้อที่หนึ่ง', 'quantity' => '5', 'unit' => 'ชุด']);
    addTorSpec($torId, ['description' => 'สเปกข้อที่สอง', 'quantity' => '1', 'unit' => 'เครื่อง']);
    $torFinalizeResult = finalizeTorDocument($torId, $userA);
    check('setup: ปิดร่าง TOR fixture สำเร็จ (มี doc_no)', $torFinalizeResult['doc_no'] !== null && $torFinalizeResult['doc_no'] !== '');

    // ---- tor_documents fixture: draft (ยังไม่ finalize) สำหรับข้อ 4 ----
    $torDraftId = createTorDocument(
        [
            'procurement_request_id' => $prId,
            'title'                  => TOR_PREFIX . 'ขอบเขตงานทดสอบ (ร่าง)',
            'prepared_date'          => $today,
            'fiscal_year_id'         => $fyId,
        ],
        $userA
    );
    check('setup: สร้างร่าง TOR (draft) fixture สำเร็จ', $torDraftId > 0);

    // ---- contracts fixture (2 งวดงาน) ----
    $contractId = createContract(
        [
            'vendor_id'               => $vendorId,
            'contract_type'           => 'ซื้อขาย',
            'title'                   => CONTRACT_PREFIX . 'สัญญาซื้อวัสดุทดสอบ',
            'amount'                  => '100000',
            'deadline_date'           => date('Y-m-d', strtotime('+60 days')),
            'fiscal_year_id'          => $fyId,
            'procurement_request_id'  => $prId,
            'wht_rate'                => '1',
            'fine_rate'               => '0.1',
            'warranty_months'         => 12,
        ],
        [
            ['percent' => '60', 'due_date' => date('Y-m-d', strtotime('+30 days'))],
            ['percent' => '40', 'due_date' => date('Y-m-d', strtotime('+60 days'))],
        ],
        $userA
    );
    check('setup: สร้างสัญญา fixture สำเร็จ', $contractId > 0);

    // =====================================================================
    // ข้อ 1: prDocumentData() คืนคีย์ครบถูกต้อง (รวม items[])
    // =====================================================================
    $prData = prDocumentData($prId);
    check('1. prDocumentData: doc_no ไม่ว่าง', $prData['doc_no'] !== '');
    check('1. prDocumentData: title ถูกต้อง', $prData['title'] === REQUEST_PREFIX . 'จัดซื้อวัสดุทดสอบ');
    check('1. prDocumentData: procurement_method ถูกต้อง', $prData['procurement_method'] === 'เฉพาะเจาะจง');
    check('1. prDocumentData: total_amount คำนวณถูกต้อง (10*120.50 + 2*850.00 = 2905.00)', $prData['total_amount'] === '2,905.00');
    check('1. prDocumentData: reason ถูกต้อง', $prData['reason'] === 'ทดสอบ renderer');
    check('1. prDocumentData: vendor_name ถูกต้อง', $prData['vendor_name'] === VENDOR_PREFIX . 'ผู้ขายทดสอบ');
    check('1. prDocumentData: request_date ไม่ว่าง', $prData['request_date'] !== '');
    check('1. prDocumentData: items มี 2 รายการ', count($prData['items']) === 2);
    check('1. prDocumentData: items[0].item_name ถูกต้อง', $prData['items'][0]['item_name'] === 'กระดาษ A4');
    check('1. prDocumentData: items[0].quantity format ถูกต้อง', $prData['items'][0]['quantity'] === '10.00');
    check('1. prDocumentData: items[0].estimated_unit_price format ถูกต้อง', $prData['items'][0]['estimated_unit_price'] === '120.50');
    check('1. prDocumentData: items[0].estimated_total ถูกต้อง (10*120.50=1205.00)', $prData['items'][0]['estimated_total'] === '1,205.00');
    check('1. prDocumentData: items[1].item_name ถูกต้อง', $prData['items'][1]['item_name'] === 'หมึกพิมพ์');
    check('1. prDocumentData: items[1].estimated_total ถูกต้อง (2*850.00=1700.00)', $prData['items'][1]['estimated_total'] === '1,700.00');
    check('1. prDocumentData: items[0].row_no = "1"', $prData['items'][0]['row_no'] === '1');
    check('1. prDocumentData: items[1].row_no = "2"', $prData['items'][1]['row_no'] === '2');
    check('1. prDocumentData: มีคีย์ signer_officer_name', array_key_exists('signer_officer_name', $prData));
    check('1. prDocumentData: มีคีย์ signer_officer_position', array_key_exists('signer_officer_position', $prData));
    check('1. prDocumentData: มีคีย์ signer_head_supply_name', array_key_exists('signer_head_supply_name', $prData));
    check('1. prDocumentData: มีคีย์ signer_head_supply_position', array_key_exists('signer_head_supply_position', $prData));

    // =====================================================================
    // ข้อ 2: committeeDocumentData() คืนคีย์ครบถูกต้อง (รวม members[], row_no เรียงถูกต้อง)
    // =====================================================================
    $userB = makeRendererTestUser($pdo, 'b');
    $pdo->prepare("INSERT INTO `committee_members` (committee_id, user_id, role_in_committee) VALUES (?, ?, ?)")
        ->execute([$committeeId, $userB, 'กรรมการและเลขานุการ']);

    $cmData = committeeDocumentData($committeeId);
    check('2. committeeDocumentData: doc_no ไม่ว่าง', $cmData['doc_no'] !== '');
    check('2. committeeDocumentData: committee_type ถูกต้อง', $cmData['committee_type'] === 'คณะกรรมการจัดซื้อจัดจ้าง');
    check('2. committeeDocumentData: purpose ถูกต้อง', $cmData['purpose'] === COMMITTEE_PREFIX . 'จัดซื้อวัสดุทดสอบ');
    check('2. committeeDocumentData: appointed_date ไม่ว่าง', $cmData['appointed_date'] !== '');
    check('2. committeeDocumentData: members มี 2 คน', count($cmData['members']) === 2);
    check('2. committeeDocumentData: members[0].row_no = "1"', $cmData['members'][0]['row_no'] === '1');
    check('2. committeeDocumentData: members[0].role_in_committee ถูกต้อง', $cmData['members'][0]['role_in_committee'] === 'ประธานกรรมการ');
    check('2. committeeDocumentData: members[1].row_no = "2"', $cmData['members'][1]['row_no'] === '2');
    check('2. committeeDocumentData: members[1].role_in_committee ถูกต้อง', $cmData['members'][1]['role_in_committee'] === 'กรรมการและเลขานุการ');
    check('2. committeeDocumentData: มีคีย์ signer_director_name', array_key_exists('signer_director_name', $cmData));
    check('2. committeeDocumentData: มีคีย์ signer_director_position', array_key_exists('signer_director_position', $cmData));

    // =====================================================================
    // ข้อ 3: torDocumentData() คืนคีย์ครบถูกต้องเมื่อ TOR finalize แล้ว
    // =====================================================================
    $torData = torDocumentData($torId);
    check('3. torDocumentData: doc_no ตรงกับที่ finalize ได้', $torData['doc_no'] === $torFinalizeResult['doc_no']);
    check('3. torDocumentData: title ถูกต้อง', $torData['title'] === TOR_PREFIX . 'ขอบเขตงานทดสอบ');
    check('3. torDocumentData: prepared_date ไม่ว่าง', $torData['prepared_date'] !== '');
    check('3. torDocumentData: specs มี 2 ข้อ', count($torData['specs']) === 2);
    check('3. torDocumentData: specs[0].spec_no = "1"', $torData['specs'][0]['spec_no'] === '1');
    check('3. torDocumentData: specs[0].description ถูกต้อง', $torData['specs'][0]['description'] === 'สเปกข้อที่หนึ่ง');
    check('3. torDocumentData: specs[1].spec_no = "2"', $torData['specs'][1]['spec_no'] === '2');
    check('3. torDocumentData: มีคีย์ signer_officer_name', array_key_exists('signer_officer_name', $torData));
    check('3. torDocumentData: มีคีย์ signer_officer_position', array_key_exists('signer_officer_position', $torData));
    check('3. torDocumentData: มีคีย์ signer_head_supply_name', array_key_exists('signer_head_supply_name', $torData));
    check('3. torDocumentData: มีคีย์ signer_head_supply_position', array_key_exists('signer_head_supply_position', $torData));

    // =====================================================================
    // ข้อ 4: torDocumentData() บน TOR ที่ยังเป็น draft -> throw InvalidArgumentException
    // =====================================================================
    $threw4 = false;
    $exClass4 = '';
    try {
        torDocumentData($torDraftId);
    } catch (Throwable $e) {
        $threw4 = true;
        $exClass4 = get_class($e);
    }
    check('4. torDocumentData บน TOR draft: throw exception', $threw4);
    check('4. torDocumentData บน TOR draft: เป็น InvalidArgumentException', $exClass4 === InvalidArgumentException::class);

    // =====================================================================
    // ข้อ 5: contractDocumentData() คืนคีย์ครบถูกต้อง (รวม milestones[])
    // =====================================================================
    $ctData = contractDocumentData($contractId);
    check('5. contractDocumentData: doc_no ไม่ว่าง', $ctData['doc_no'] !== '');
    check('5. contractDocumentData: contract_type ถูกต้อง', $ctData['contract_type'] === 'ซื้อขาย');
    check('5. contractDocumentData: title ถูกต้อง', $ctData['title'] === CONTRACT_PREFIX . 'สัญญาซื้อวัสดุทดสอบ');
    check('5. contractDocumentData: vendor_name ถูกต้อง', $ctData['vendor_name'] === VENDOR_PREFIX . 'ผู้ขายทดสอบ');
    check('5. contractDocumentData: amount ถูกต้อง', $ctData['amount'] === '100,000.00');
    check('5. contractDocumentData: wht_rate ถูกต้อง', $ctData['wht_rate'] === '1.00');
    check('5. contractDocumentData: wht_amount ถูกต้อง (100000*1%=1000.00)', $ctData['wht_amount'] === '1,000.00');
    check('5. contractDocumentData: fine_rate format ถูกต้อง (แสดงเป็นร้อยละ 2 ตำแหน่ง: 0.1 -> 10.00)', $ctData['fine_rate'] === '10.00');
    check('5. contractDocumentData: warranty_months ถูกต้อง', $ctData['warranty_months'] === '12');
    check('5. contractDocumentData: milestones มี 2 งวด', count($ctData['milestones']) === 2);
    check('5. contractDocumentData: milestones[0].milestone_no = "1"', $ctData['milestones'][0]['milestone_no'] === '1');
    check('5. contractDocumentData: milestones[0].percent ถูกต้อง', $ctData['milestones'][0]['percent'] === '60.00');
    check('5. contractDocumentData: milestones[0].amount ถูกต้อง (100000*60%=60000.00)', $ctData['milestones'][0]['amount'] === '60,000.00');
    check('5. contractDocumentData: milestones[1].percent ถูกต้อง', $ctData['milestones'][1]['percent'] === '40.00');
    check('5. contractDocumentData: มีคีย์ signer_head_supply_name', array_key_exists('signer_head_supply_name', $ctData));
    check('5. contractDocumentData: มีคีย์ signer_head_supply_position', array_key_exists('signer_head_supply_position', $ctData));

    // =====================================================================
    // สร้างแม่แบบทดสอบ 4 แม่แบบ — code ไม่ชนกับแม่แบบจริงที่ F03 จะสร้าง
    // ผ่านฟังก์ชันจริง createTemplate()+addTemplateField()+updateTemplateBody()
    // =====================================================================
    $tplPrId = createTemplate(
        ['code' => '__test_pr_form', 'name_th' => '(ทดสอบ) รายงานขอซื้อขอจ้าง', 'paper_size' => 'A4', 'body_html' => '<div>เริ่มต้น</div>'],
        $userA
    );
    addTemplateField($tplPrId, ['field_key' => 'doc_no', 'label_th' => 'เลขที่เอกสาร']);
    addTemplateField($tplPrId, ['field_key' => 'items', 'label_th' => 'รายการ', 'is_loop' => true]);
    updateTemplateBody(
        $tplPrId,
        '<div class="doc">{{doc_no}}|{{title}}|{{procurement_method}}|{{total_amount}}|{{reason}}|{{request_date}}|{{vendor_name}}</div>' .
        '<div class="items">{{#items}}[{{item_name}}/{{quantity}}/{{unit}}/{{estimated_unit_price}}/{{estimated_total}}]{{/items}}</div>',
        $userA
    );

    $tplCommitteeId = createTemplate(
        ['code' => '__test_committee_order', 'name_th' => '(ทดสอบ) คำสั่งแต่งตั้งคณะกรรมการ', 'paper_size' => 'A4', 'body_html' => '<div>เริ่มต้น</div>'],
        $userA
    );
    addTemplateField($tplCommitteeId, ['field_key' => 'doc_no', 'label_th' => 'เลขที่เอกสาร']);
    addTemplateField($tplCommitteeId, ['field_key' => 'members', 'label_th' => 'รายชื่อกรรมการ', 'is_loop' => true]);
    updateTemplateBody(
        $tplCommitteeId,
        '<div class="doc">{{doc_no}}|{{committee_type}}|{{purpose}}|{{appointed_date}}</div>' .
        '<div class="members">{{#members}}[{{row_no}}/{{fullname}}/{{role_in_committee}}]{{/members}}</div>',
        $userA
    );

    $tplTorId = createTemplate(
        ['code' => '__test_tor_form', 'name_th' => '(ทดสอบ) ขอบเขตของงาน TOR', 'paper_size' => 'A4', 'body_html' => '<div>เริ่มต้น</div>'],
        $userA
    );
    addTemplateField($tplTorId, ['field_key' => 'doc_no', 'label_th' => 'เลขที่เอกสาร']);
    addTemplateField($tplTorId, ['field_key' => 'specs', 'label_th' => 'รายการสเปก', 'is_loop' => true]);
    updateTemplateBody(
        $tplTorId,
        '<div class="doc">{{doc_no}}|{{title}}|{{prepared_date}}</div>' .
        '<div class="specs">{{#specs}}[{{spec_no}}/{{description}}/{{quantity}}/{{unit}}]{{/specs}}</div>',
        $userA
    );

    $tplContractId = createTemplate(
        ['code' => '__test_contract_form', 'name_th' => '(ทดสอบ) สัญญา', 'paper_size' => 'A4', 'body_html' => '<div>เริ่มต้น</div>'],
        $userA
    );
    addTemplateField($tplContractId, ['field_key' => 'doc_no', 'label_th' => 'เลขที่เอกสาร']);
    addTemplateField($tplContractId, ['field_key' => 'milestones', 'label_th' => 'งวดงาน', 'is_loop' => true]);
    updateTemplateBody(
        $tplContractId,
        '<div class="doc">{{doc_no}}|{{contract_type}}|{{title}}|{{vendor_name}}|{{amount}}|{{wht_rate}}|{{wht_amount}}|{{fine_rate}}|{{deadline_date}}|{{warranty_months}}</div>' .
        '<div class="milestones">{{#milestones}}[{{milestone_no}}/{{percent}}/{{amount}}/{{due_date}}]{{/milestones}}</div>',
        $userA
    );

    check('setup: สร้างแม่แบบทดสอบ 4 แม่แบบสำเร็จ', $tplPrId > 0 && $tplCommitteeId > 0 && $tplTorId > 0 && $tplContractId > 0);

    // =====================================================================
    // ข้อ 6: generateDocument() สำเร็จเต็ม pipeline สำหรับทั้ง 4 source_type
    // =====================================================================
    $genPrId = generateDocument('__test_pr_form', 'procurement_request', $prId, $userA);
    check('6. generateDocument(pr): คืน id > 0', $genPrId > 0);
    $genPrRow = generatedDocRow($pdo, $genPrId);
    $genPrBody = generatedBodyHtml($pdo, $genPrId);
    check('6. generateDocument(pr): generated_documents/generated_document_bodies ถูกสร้างคู่กัน (id ตรงกัน)', $genPrRow !== null && $genPrBody !== null);
    check('6. generateDocument(pr): content_hash ตรงกับ hash(body_html)', $genPrRow['content_hash'] === hash('sha256', $genPrBody));
    check('6. generateDocument(pr): template_version ตรงกับ doc_templates.version ณ ตอนนั้น', (int)$genPrRow['template_version'] === templateVersion($pdo, $tplPrId));
    check('6. generateDocument(pr): source_type/source_id ถูกต้อง', $genPrRow['source_type'] === 'procurement_request' && (int)$genPrRow['source_id'] === $prId);
    check('6. generateDocument(pr): body_html มีข้อมูลรายการครบ (loop ทำงาน)', strpos($genPrBody, 'กระดาษ A4') !== false && strpos($genPrBody, 'หมึกพิมพ์') !== false);

    $genCommitteeId = generateDocument('__test_committee_order', 'committee', $committeeId, $userA);
    check('6. generateDocument(committee): คืน id > 0', $genCommitteeId > 0);
    $genCommitteeRow = generatedDocRow($pdo, $genCommitteeId);
    $genCommitteeBody = generatedBodyHtml($pdo, $genCommitteeId);
    check('6. generateDocument(committee): content_hash ตรงกับ hash(body_html)', $genCommitteeRow['content_hash'] === hash('sha256', $genCommitteeBody));
    check('6. generateDocument(committee): template_version ตรงกับ doc_templates.version', (int)$genCommitteeRow['template_version'] === templateVersion($pdo, $tplCommitteeId));

    $genTorId = generateDocument('__test_tor_form', 'tor_document', $torId, $userA);
    check('6. generateDocument(tor): คืน id > 0', $genTorId > 0);
    $genTorRow = generatedDocRow($pdo, $genTorId);
    $genTorBody = generatedBodyHtml($pdo, $genTorId);
    check('6. generateDocument(tor): content_hash ตรงกับ hash(body_html)', $genTorRow['content_hash'] === hash('sha256', $genTorBody));
    check('6. generateDocument(tor): template_version ตรงกับ doc_templates.version', (int)$genTorRow['template_version'] === templateVersion($pdo, $tplTorId));

    $genContractId = generateDocument('__test_contract_form', 'contract', $contractId, $userA);
    check('6. generateDocument(contract): คืน id > 0', $genContractId > 0);
    $genContractRow = generatedDocRow($pdo, $genContractId);
    $genContractBody = generatedBodyHtml($pdo, $genContractId);
    check('6. generateDocument(contract): content_hash ตรงกับ hash(body_html)', $genContractRow['content_hash'] === hash('sha256', $genContractBody));
    check('6. generateDocument(contract): template_version ตรงกับ doc_templates.version', (int)$genContractRow['template_version'] === templateVersion($pdo, $tplContractId));

    // =====================================================================
    // ข้อ 7: generateDocument() ด้วย templateCode ที่ไม่มีจริง หรือ is_active=0 -> throw,
    // ไม่มีแถวใหม่ในทั้งสองตาราง
    // =====================================================================
    $countGenBefore7 = globalCount($pdo, 'generated_documents');

    $threw7a = false;
    $exClass7a = '';
    try {
        generateDocument('__test_ghost_code_not_exist', 'procurement_request', $prId, $userA);
    } catch (Throwable $e) {
        $threw7a = true;
        $exClass7a = get_class($e);
    }
    check('7a. generateDocument กับ templateCode ที่ไม่มีจริง: throw exception', $threw7a);
    check('7a. generateDocument กับ templateCode ที่ไม่มีจริง: เป็น InvalidArgumentException', $exClass7a === InvalidArgumentException::class);

    setTemplateActive($tplPrId, false);
    $threw7b = false;
    $exClass7b = '';
    try {
        generateDocument('__test_pr_form', 'procurement_request', $prId, $userA);
    } catch (Throwable $e) {
        $threw7b = true;
        $exClass7b = get_class($e);
    }
    check('7b. generateDocument กับแม่แบบ is_active=0: throw exception', $threw7b);
    check('7b. generateDocument กับแม่แบบ is_active=0: เป็น InvalidArgumentException', $exClass7b === InvalidArgumentException::class);
    setTemplateActive($tplPrId, true);

    check('7. ไม่มีแถวใหม่ใน generated_documents หลังทั้งสอง error', globalCount($pdo, 'generated_documents') === $countGenBefore7);

    // =====================================================================
    // ข้อ 8: generateDocument() ด้วย sourceType ที่ไม่รู้จัก -> throw InvalidArgumentException
    // =====================================================================
    $countGenBefore8 = globalCount($pdo, 'generated_documents');
    $threw8 = false;
    $exClass8 = '';
    try {
        generateDocument('__test_pr_form', 'unknown_source_type', $prId, $userA);
    } catch (Throwable $e) {
        $threw8 = true;
        $exClass8 = get_class($e);
    }
    check('8. generateDocument กับ sourceType ที่ไม่รู้จัก: throw exception', $threw8);
    check('8. generateDocument กับ sourceType ที่ไม่รู้จัก: เป็น InvalidArgumentException', $exClass8 === InvalidArgumentException::class);
    check('8. ไม่มีแถวใหม่ใน generated_documents', globalCount($pdo, 'generated_documents') === $countGenBefore8);

    // =====================================================================
    // ข้อ 9: พิสูจน์ snapshot ไม่เปลี่ยนตามข้อมูลต้นทาง — แก้ procurement_requests.title ตรง ๆ
    // แล้วอ่าน generated_document_bodies.body_html ของเอกสารเดิมซ้ำ ต้องยังเป็นค่าเดิม
    // =====================================================================
    $bodyBefore9 = generatedBodyHtml($pdo, $genPrId);
    check('9. body_html ก่อนแก้ไข มีชื่อเรื่องเดิม', strpos($bodyBefore9, REQUEST_PREFIX . 'จัดซื้อวัสดุทดสอบ') !== false);

    $pdo->prepare("UPDATE `procurement_requests` SET title = ? WHERE id = ?")
        ->execute([REQUEST_PREFIX . 'ชื่อเรื่องที่ถูกแก้ไขภายหลัง', $prId]);

    $bodyAfter9 = generatedBodyHtml($pdo, $genPrId);
    check('9. snapshot ไม่เปลี่ยนตามข้อมูลต้นทางที่แก้ทีหลัง (เนื้อหาเดิมเป๊ะ)', $bodyAfter9 === $bodyBefore9);
    check('9. snapshot ยังมีชื่อเรื่องเดิม ไม่ใช่ชื่อเรื่องใหม่', strpos($bodyAfter9, REQUEST_PREFIX . 'จัดซื้อวัสดุทดสอบ') !== false);
    check('9. snapshot ไม่มีชื่อเรื่องใหม่ที่เพิ่งแก้ปนอยู่', strpos($bodyAfter9, 'ชื่อเรื่องที่ถูกแก้ไขภายหลัง') === false);

    // =====================================================================
    // ข้อ 10: พิสูจน์ snapshot ไม่เปลี่ยนตามแม่แบบที่แก้ทีหลัง — เรียก updateTemplateBody()
    // เปลี่ยนเนื้อหาแม่แบบของ __test_committee_order แล้วอ่าน generated_document_bodies.body_html
    // ของเอกสารเดิม (genCommitteeId) ซ้ำ ต้องยังเป็นค่าเดิม (ไม่ render ใหม่)
    // =====================================================================
    $bodyBefore10 = generatedBodyHtml($pdo, $genCommitteeId);
    check('10. body_html ก่อนแก้แม่แบบ มีเนื้อหาเดิม', strpos($bodyBefore10, 'class="doc"') !== false);

    updateTemplateBody($tplCommitteeId, '<div class="แก้ไขแล้วทั้งหมด">{{doc_no}}</div>', $userA);

    $bodyAfter10 = generatedBodyHtml($pdo, $genCommitteeId);
    check('10. snapshot ไม่เปลี่ยนตามแม่แบบที่แก้ทีหลัง (เนื้อหาเดิมเป๊ะ)', $bodyAfter10 === $bodyBefore10);
    check('10. snapshot ไม่มี markup ของแม่แบบใหม่ปนอยู่', strpos($bodyAfter10, 'แก้ไขแล้วทั้งหมด') === false);

    // =====================================================================
    // ข้อ 11: generatedDocumentGet() join ครบทุกคอลัมน์, คืน null เมื่อไม่พบ
    // =====================================================================
    $fullDoc = generatedDocumentGet($genContractId);
    check('11. generatedDocumentGet: ไม่เป็น null', $fullDoc !== null);
    check('11. generatedDocumentGet: มี body_html', isset($fullDoc['body_html']) && $fullDoc['body_html'] !== '');
    check('11. generatedDocumentGet: template_name ถูกต้อง', $fullDoc['template_name'] === '(ทดสอบ) สัญญา');
    check('11. generatedDocumentGet: paper_size ถูกต้อง', $fullDoc['paper_size'] === 'A4');
    check('11. generatedDocumentGet: generated_by_name ถูกต้อง', $fullDoc['generated_by_name'] === "ผู้ทดสอบออกเอกสาร a");
    check('11. generatedDocumentGet: source_type/source_id ถูกต้อง', $fullDoc['source_type'] === 'contract' && (int)$fullDoc['source_id'] === $contractId);

    $notFound = generatedDocumentGet(999999999);
    check('11. generatedDocumentGet: คืน null เมื่อไม่พบ', $notFound === null);

    // =====================================================================
    // ข้อ 12: zero-trace บนความล้มเหลวกลางทาง — เรียก generateDocument() ภายใน transaction
    // ที่ผู้เรียกเปิดเองแล้วสั่ง rollBack() ทันที ต้องไม่มีแถวเหลือในทั้งสองตาราง
    // =====================================================================
    $countGenBefore12 = globalCount($pdo, 'generated_documents');
    $countBodyBefore12 = globalCount($pdo, 'generated_document_bodies');

    $pdo->beginTransaction();
    $genId12 = generateDocument('__test_tor_form', 'tor_document', $torId, $userA);
    check('12. generateDocument ภายใน transaction ของผู้เรียก: คืน id > 0 (ยังไม่ commit)', $genId12 > 0);
    check('12. ก่อน rollback: แถวมีอยู่จริงในธุรกรรมปัจจุบัน', generatedDocRow($pdo, $genId12) !== null);
    $pdo->rollBack();

    check('12. หลัง rollback: ไม่มีแถวเหลือใน generated_documents (zero-trace)', generatedDocRow($pdo, $genId12) === null);
    check('12. หลัง rollback: ไม่มีแถวเหลือใน generated_document_bodies (zero-trace)', generatedBodyHtml($pdo, $genId12) === null);
    check('12. หลัง rollback: จำนวนแถว generated_documents ไม่เปลี่ยน', globalCount($pdo, 'generated_documents') === $countGenBefore12);
    check('12. หลัง rollback: จำนวนแถว generated_document_bodies ไม่เปลี่ยน', globalCount($pdo, 'generated_document_bodies') === $countBodyBefore12);

    // =====================================================================
    // ข้อ 13: signatoryFields() คืนค่าจริงถูกต้องเมื่อมีการตั้งชื่อ — แก้ org_signatories ตรง ๆ
    // ชั่วคราว แล้วคืนค่าเดิมกลับก่อนจบเทสต์เสมอ (ห้ามทิ้งการเปลี่ยนแปลงค้างไว้ในข้อมูลจริง)
    // =====================================================================
    $origOfficerStmt = $pdo->prepare("SELECT fullname, position_title FROM `org_signatories` WHERE role_code = 'officer'");
    $origOfficerStmt->execute();
    $origOfficer = $origOfficerStmt->fetch(PDO::FETCH_ASSOC);
    check('13. setup: พบแถว org_signatories role_code=officer', $origOfficer !== false);

    $origOfficerFullname = (string)$origOfficer['fullname'];
    $origOfficerPosition = (string)$origOfficer['position_title'];

    try {
        $pdo->prepare("UPDATE `org_signatories` SET fullname = ?, position_title = ? WHERE role_code = 'officer'")
            ->execute(['นายทดสอบ ระบบเอกสาร', 'ตำแหน่งทดสอบชั่วคราว']);

        $sigFields13 = signatoryFields('officer', 'test_prefix');
        check('13. signatoryFields: คืนชื่อที่เพิ่งตั้งถูกต้อง', $sigFields13['test_prefix_name'] === 'นายทดสอบ ระบบเอกสาร');
        check('13. signatoryFields: คืนตำแหน่งที่เพิ่งตั้งถูกต้อง', $sigFields13['test_prefix_position'] === 'ตำแหน่งทดสอบชั่วคราว');
    } finally {
        // คืนค่าเดิมกลับเสมอ แม้ check() ด้านบนจะ throw กลางคัน
        $pdo->prepare("UPDATE `org_signatories` SET fullname = ?, position_title = ? WHERE role_code = 'officer'")
            ->execute([$origOfficerFullname, $origOfficerPosition]);
    }

    $restoredOfficerStmt = $pdo->prepare("SELECT fullname, position_title FROM `org_signatories` WHERE role_code = 'officer'");
    $restoredOfficerStmt->execute();
    $restoredOfficer = $restoredOfficerStmt->fetch(PDO::FETCH_ASSOC);
    check('13. คืนค่าเดิมกลับสำเร็จ: fullname ตรงกับก่อนทดสอบ', (string)$restoredOfficer['fullname'] === $origOfficerFullname);
    check('13. คืนค่าเดิมกลับสำเร็จ: position_title ตรงกับก่อนทดสอบ', (string)$restoredOfficer['position_title'] === $origOfficerPosition);

    // =====================================================================
    // ข้อ 14: signatoryFields() คืนสตริงว่างเมื่อ role_code ไม่มีจริง (ไม่ throw)
    // =====================================================================
    $threw14 = false;
    $sigFields14 = [];
    try {
        $sigFields14 = signatoryFields('__role_code_not_exist__', 'ghost');
    } catch (Throwable $e) {
        $threw14 = true;
    }
    check('14. signatoryFields กับ role_code ที่ไม่มีจริง: ไม่ throw', !$threw14);
    check('14. signatoryFields กับ role_code ที่ไม่มีจริง: ghost_name เป็นสตริงว่าง', ($sigFields14['ghost_name'] ?? null) === '');
    check('14. signatoryFields กับ role_code ที่ไม่มีจริง: ghost_position เป็นสตริงว่าง', ($sigFields14['ghost_position'] ?? null) === '');

    // =====================================================================
    // ข้อ 15: sourceRecordDocNo() คืน doc_no ที่ถูกต้องสำหรับทั้ง 4 source_type เทียบกับ fixture
    // =====================================================================
    check(
        '15. sourceRecordDocNo(procurement_request): ตรงกับ doc_no จริง',
        sourceRecordDocNo('procurement_request', $prId) === $prData['doc_no']
    );
    check(
        '15. sourceRecordDocNo(committee): ตรงกับ doc_no จริง',
        sourceRecordDocNo('committee', $committeeId) === $cmData['doc_no']
    );
    check(
        '15. sourceRecordDocNo(tor_document): ตรงกับ doc_no จริง',
        sourceRecordDocNo('tor_document', $torId) === $torData['doc_no']
    );
    check(
        '15. sourceRecordDocNo(contract): ตรงกับ doc_no จริง',
        sourceRecordDocNo('contract', $contractId) === $ctData['doc_no']
    );

    // =====================================================================
    // ข้อ 16: sourceRecordDocNo() คืน null เมื่อ source_type ไม่รู้จัก
    // =====================================================================
    check(
        '16. sourceRecordDocNo กับ source_type ที่ไม่รู้จัก: คืน null',
        sourceRecordDocNo('__unknown_source_type__', $prId) === null
    );

    echo "ALL CHECKS RAN\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
} finally {
    // rollBack ก่อนเสมอถ้ายังมี transaction ค้างอยู่ (เช่น exception กลางคันนอกเหนือจากที่ดักไว้แล้ว)
    // ต้องทำก่อน cleanup ไม่งั้น DELETE ของ cleanup จะกลายเป็นส่วนหนึ่งของ transaction ที่ค้างอยู่นั้นไปด้วย
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    cleanupRendererTestData($pdo);

    // ตรวจซ้ำว่าเหลือ 0 แถวจริงทุกตารางที่แผนนี้แตะ
    $leftUsers      = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE username LIKE '" . USER_PREFIX . "%'")->fetchColumn();
    $leftVendors    = (int)$pdo->query("SELECT COUNT(*) FROM vendors WHERE vendor_code LIKE '" . VENDOR_PREFIX . "%'")->fetchColumn();
    $leftRequests   = (int)$pdo->query("SELECT COUNT(*) FROM procurement_requests WHERE title LIKE '" . REQUEST_PREFIX . "%'")->fetchColumn();
    $leftCommittees = (int)$pdo->query("SELECT COUNT(*) FROM committees WHERE purpose LIKE '" . COMMITTEE_PREFIX . "%'")->fetchColumn();
    $leftTor        = (int)$pdo->query("SELECT COUNT(*) FROM tor_documents WHERE title LIKE '" . TOR_PREFIX . "%'")->fetchColumn();
    $leftContracts  = (int)$pdo->query("SELECT COUNT(*) FROM contracts WHERE title LIKE '" . CONTRACT_PREFIX . "%'")->fetchColumn();

    $inCodes = implode(',', array_fill(0, count(TEST_TEMPLATE_CODES), '?'));
    $tplStmt = $pdo->prepare("SELECT COUNT(*) FROM doc_templates WHERE code IN ({$inCodes})");
    $tplStmt->execute(TEST_TEMPLATE_CODES);
    $leftTemplates = (int)$tplStmt->fetchColumn();

    $leftGenDocs = (int)$pdo->query(
        "SELECT COUNT(*) FROM generated_documents gd
         JOIN doc_templates dt ON dt.id = gd.template_id
         WHERE dt.code IN ('__test_pr_form','__test_committee_order','__test_tor_form','__test_contract_form')"
    )->fetchColumn();
    // generated_documents ทดสอบทั้งหมดผูกกับแม่แบบทดสอบเท่านั้น — ถ้าแม่แบบทดสอบถูกลบหมดแล้ว (leftTemplates=0)
    // ตรวจตรงจากตัวตารางเองอีกชั้นด้วย เผื่อกรณี template_id เหลือค้างแบบไม่มี template แม่แล้ว (เป็นไปไม่ได้เพราะ FK
    // RESTRICT แต่ตรวจซ้ำเพื่อความชัดเจน)
    $leftBodiesOrphan = (int)$pdo->query(
        "SELECT COUNT(*) FROM generated_document_bodies WHERE id NOT IN (SELECT id FROM generated_documents)"
    )->fetchColumn();

    echo "cleanup: users ทดสอบเหลือ {$leftUsers} แถว (ต้องเป็น 0)\n";
    echo "cleanup: vendors fixture เหลือ {$leftVendors} แถว (ต้องเป็น 0)\n";
    echo "cleanup: procurement_requests fixture เหลือ {$leftRequests} แถว (ต้องเป็น 0)\n";
    echo "cleanup: committees fixture เหลือ {$leftCommittees} แถว (ต้องเป็น 0)\n";
    echo "cleanup: tor_documents fixture เหลือ {$leftTor} แถว (ต้องเป็น 0)\n";
    echo "cleanup: contracts fixture เหลือ {$leftContracts} แถว (ต้องเป็น 0)\n";
    echo "cleanup: doc_templates ทดสอบเหลือ {$leftTemplates} แถว (ต้องเป็น 0)\n";
    echo "cleanup: generated_documents ที่อ้างอิงแม่แบบทดสอบเหลือ {$leftGenDocs} แถว (ต้องเป็น 0)\n";
    echo "cleanup: generated_document_bodies กำพร้าเหลือ {$leftBodiesOrphan} แถว (ต้องเป็น 0)\n";

    if ($leftUsers !== 0 || $leftVendors !== 0 || $leftRequests !== 0 || $leftCommittees !== 0
        || $leftTor !== 0 || $leftContracts !== 0 || $leftTemplates !== 0 || $leftGenDocs !== 0 || $leftBodiesOrphan !== 0) {
        $anyFail = true;
        echo "FAIL - cleanup ไม่สมบูรณ์\n";
    }
}

exit($anyFail ? 1 : 0);
