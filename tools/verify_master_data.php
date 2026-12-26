<?php
// tools/verify_master_data.php — ตรวจโมดูลข้อมูลหลัก (src/modules/shared/master_data.php)
// Run: /c/xampp/php/php.exe tools/verify_master_data.php
session_start();
require_once __DIR__ . '/../src/env.php';
loadEnv(__DIR__ . '/../.env');
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/functions.php';
require_once __DIR__ . '/../src/modules/shared/master_data.php';

// ใช้ throw แทน exit(1) เมื่อเทสต์ล้ม เพราะ exit() ข้าม finally block ของ PHP ไปเลย
// (รูปแบบเดียวกับ tools/verify_fiscal_year.php) — เทสต์ด้านล่างสร้างแถวทดสอบ
// (code ขึ้นต้นด้วย __mdtest_) ในตารางข้อมูลหลักจริง ถ้าเทสต์ล้มกลางคันแล้ว
// สคริปต์ exit() ตรงจุดนั้น แถวทดสอบจะค้างอยู่ในฐานข้อมูลจริงถาวร จึงต้องให้
// finally ได้ทำงานเสมอเพื่อลบแถวทดสอบทิ้งไม่ว่าผลจะเป็นอย่างไร
class VerifyCheckFailed extends RuntimeException {}

$anyFail = false;

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

// ตารางทั้งหมดที่โมดูลนี้ดูแล — ใช้ตรวจจำนวนแถวก่อน/หลัง (ข้อ 12) และล้างแถวทดสอบ
const MDTEST_TABLES = ['material_categories', 'units', 'funding_sources', 'asset_categories', 'org_signatories', 'doc_types'];
const MDTEST_PREFIX = '__mdtest_';

function rowCounts(PDO $pdo): array {
    $counts = [];
    foreach (MDTEST_TABLES as $table) {
        $counts[$table] = (int)$pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
    }
    return $counts;
}

function cleanupTestRows(PDO $pdo): void {
    foreach (MDTEST_TABLES as $table) {
        // org_signatories ใช้ role_code แทน code แต่ยังขึ้นต้นด้วย prefix เดียวกันได้
        $col = $table === 'org_signatories' ? 'role_code' : 'code';
        $pdo->prepare("DELETE FROM `{$table}` WHERE `{$col}` LIKE ?")->execute([MDTEST_PREFIX . '%']);
    }
}

// เผื่อรันครั้งก่อนล้มกลางคันแล้วเหลือแถวทดสอบค้างอยู่ ล้างก่อนเริ่มด้วย
cleanupTestRows($pdo);
$countsBefore = rowCounts($pdo);

try {
    // ==========================================================================
    // ข้อ 1: masterList คืนข้อมูลของชุดที่ถามเท่านั้น
    // ==========================================================================
    $matCatList = masterList('material_categories');
    $unitList   = masterList('units');
    $matCatCountDb = (int)$pdo->query("SELECT COUNT(*) FROM material_categories")->fetchColumn();
    $unitCountDb   = (int)$pdo->query("SELECT COUNT(*) FROM units")->fetchColumn();
    check("masterList('material_categories') จำนวนแถวตรงกับตาราง material_categories จริง ({$matCatCountDb})", count($matCatList) === $matCatCountDb);
    check("masterList('units') จำนวนแถวตรงกับตาราง units จริง ({$unitCountDb})", count($unitList) === $unitCountDb);
    check("สองชุดข้อมูลนี้มีจำนวนแถวต่างกัน (พิสูจน์ว่าไม่ปนกัน)", count($matCatList) !== count($unitList));
    if ($matCatList) {
        check("แถวใน masterList('material_categories') ไม่มีคอลัมน์ default_life_years ของ asset_categories ปนมา", !array_key_exists('default_life_years', $matCatList[0]));
    }

    // ==========================================================================
    // ข้อ 2: masterList(activeOnly=true) ไม่คืนแถวที่ is_active = 0
    // ==========================================================================
    $inactiveId = masterCreate('material_categories', ['code' => MDTEST_PREFIX . 'inactive', 'name_th' => 'ทดสอบปิดใช้งาน']);
    masterToggleActive('material_categories', $inactiveId, false);
    $activeOnlyList = masterList('material_categories', true);
    $foundInactiveInActiveOnly = false;
    foreach ($activeOnlyList as $row) {
        if ((int)$row['id'] === $inactiveId) { $foundInactiveInActiveOnly = true; break; }
    }
    check("masterList('material_categories', activeOnly=true) ไม่คืนแถวที่ is_active=0", $foundInactiveInActiveOnly === false);

    // ==========================================================================
    // ข้อ 3: masterCreate สร้างได้แล้ว masterGet อ่านกลับได้ตรงกัน
    // ==========================================================================
    $newId = masterCreate('material_categories', ['code' => MDTEST_PREFIX . 'create', 'name_th' => 'ทดสอบสร้างใหม่', 'sort_order' => 500]);
    check("masterCreate คืน id เป็นจำนวนเต็มบวก", $newId > 0);
    $got = masterGet('material_categories', $newId);
    check("masterGet อ่านแถวที่เพิ่งสร้างกลับมาได้", $got !== null);
    check("masterGet: code ตรงกับที่ส่งไปสร้าง", $got['code'] === MDTEST_PREFIX . 'create');
    check("masterGet: name_th ตรงกับที่ส่งไปสร้าง", $got['name_th'] === 'ทดสอบสร้างใหม่');
    check("masterGet: sort_order ตรงกับที่ส่งไปสร้าง", (int)$got['sort_order'] === 500);

    // ==========================================================================
    // ข้อ 4: masterCreate ด้วย code ซ้ำ โยน RuntimeException พร้อมข้อความภาษาไทย
    // ==========================================================================
    $dupThrew = false;
    $dupMessage = '';
    try {
        masterCreate('material_categories', ['code' => MDTEST_PREFIX . 'create', 'name_th' => 'ชื่ออื่น']);
    } catch (RuntimeException $e) {
        $dupThrew = true;
        $dupMessage = $e->getMessage();
    }
    check("masterCreate ด้วย code ซ้ำ โยน RuntimeException", $dupThrew === true);
    check("ข้อความ exception เป็นภาษาไทยและอ้างถึงรหัสที่ซ้ำ: \"{$dupMessage}\"", str_contains($dupMessage, MDTEST_PREFIX . 'create') && str_contains($dupMessage, 'ซ้ำ'));

    // ==========================================================================
    // ข้อ 5: masterCreate ด้วย code ที่มีอักขระต้องห้าม โยน InvalidArgumentException
    // ==========================================================================
    foreach ([MDTEST_PREFIX . 'has space', MDTEST_PREFIX . "has'quote", MDTEST_PREFIX . 'CAPS'] as $badCode) {
        $threw = false;
        try {
            masterCreate('material_categories', ['code' => $badCode, 'name_th' => 'ควรถูกปฏิเสธ']);
        } catch (InvalidArgumentException $e) {
            $threw = true;
        }
        check("masterCreate ด้วย code อักขระต้องห้าม (\"{$badCode}\") โยน InvalidArgumentException", $threw === true);
    }

    // ==========================================================================
    // ข้อ 6: masterCreate ด้วย name_th ว่าง โยน InvalidArgumentException
    // ==========================================================================
    $emptyNameThrew = false;
    try {
        masterCreate('material_categories', ['code' => MDTEST_PREFIX . 'emptyname', 'name_th' => '']);
    } catch (InvalidArgumentException $e) {
        $emptyNameThrew = true;
    }
    check("masterCreate ด้วย name_th ว่าง โยน InvalidArgumentException", $emptyNameThrew === true);

    // ==========================================================================
    // ข้อ 7: masterUpdate แก้ชื่อได้ และ masterGet เห็นค่าใหม่
    // ==========================================================================
    $updateOk = masterUpdate('material_categories', $newId, ['name_th' => 'ชื่อใหม่หลังแก้ไข']);
    check("masterUpdate คืนจริง", $updateOk === true);
    $gotAfterUpdate = masterGet('material_categories', $newId);
    check("masterGet เห็นชื่อใหม่หลัง masterUpdate", $gotAfterUpdate['name_th'] === 'ชื่อใหม่หลังแก้ไข');

    // ==========================================================================
    // ข้อ 8: masterToggleActive ปิดแล้ว masterList(activeOnly=true) ไม่คืนแถวนั้น
    // แต่ masterGet ยังอ่านได้ (ไม่ใช่ลบ)
    // ==========================================================================
    $toggleOk = masterToggleActive('material_categories', $newId, false);
    check("masterToggleActive(false) คืนจริง", $toggleOk === true);
    $activeOnlyAfterToggle = masterList('material_categories', true);
    $foundAfterToggle = false;
    foreach ($activeOnlyAfterToggle as $row) {
        if ((int)$row['id'] === $newId) { $foundAfterToggle = true; break; }
    }
    check("หลังปิดใช้งาน masterList(activeOnly=true) ไม่คืนแถวนี้", $foundAfterToggle === false);
    $gotAfterToggle = masterGet('material_categories', $newId);
    check("หลังปิดใช้งาน masterGet ยังอ่านแถวนี้ได้ (ไม่ถูกลบ)", $gotAfterToggle !== null && (int)$gotAfterToggle['id'] === $newId);

    // ==========================================================================
    // ข้อ 9 (สำคัญที่สุด): ชุดข้อมูลนอก whitelist โยน InvalidArgumentException
    // ทุกฟังก์ชันที่รับ $set — ทดสอบด้วย payload พยายามยิง SQL ผ่านชื่อตาราง
    // ต้องโยนก่อนเกิด query ใด ๆ ไม่ใช่ปล่อยให้รัน (ชื่อตาราง bind เป็นพารามิเตอร์ไม่ได้
    // whitelist ใน masterTables() จึงเป็นเกราะป้องกันชั้นเดียวที่มีอยู่)
    // ==========================================================================
    $maliciousSet = 'users; DROP TABLE users --';

    $usersExistsBefore = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'users'")->fetchColumn();
    check("ก่อนทดสอบข้อ 9: ตาราง users มีอยู่จริงในฐานข้อมูล (เพื่อให้การพิสูจน์มีความหมาย)", $usersExistsBefore === 1);

    $case9Results = [];

    try {
        masterList($maliciousSet);
        $case9Results['masterList'] = 'ไม่โยน (FAIL)';
    } catch (InvalidArgumentException $e) {
        $case9Results['masterList'] = $e->getMessage();
    }
    check("masterList('{$maliciousSet}') โยน InvalidArgumentException — ข้อความ: \"{$case9Results['masterList']}\"", str_starts_with($case9Results['masterList'], 'ไม่พบชุดข้อมูลหลัก'));

    try {
        masterGet($maliciousSet, 1);
        $case9Results['masterGet'] = 'ไม่โยน (FAIL)';
    } catch (InvalidArgumentException $e) {
        $case9Results['masterGet'] = $e->getMessage();
    }
    check("masterGet('{$maliciousSet}', 1) โยน InvalidArgumentException — ข้อความ: \"{$case9Results['masterGet']}\"", str_starts_with($case9Results['masterGet'], 'ไม่พบชุดข้อมูลหลัก'));

    try {
        masterCreate($maliciousSet, ['code' => 'x', 'name_th' => 'x']);
        $case9Results['masterCreate'] = 'ไม่โยน (FAIL)';
    } catch (InvalidArgumentException $e) {
        $case9Results['masterCreate'] = $e->getMessage();
    }
    check("masterCreate('{$maliciousSet}', ...) โยน InvalidArgumentException — ข้อความ: \"{$case9Results['masterCreate']}\"", str_starts_with($case9Results['masterCreate'], 'ไม่พบชุดข้อมูลหลัก'));

    try {
        masterUpdate($maliciousSet, 1, ['name_th' => 'x']);
        $case9Results['masterUpdate'] = 'ไม่โยน (FAIL)';
    } catch (InvalidArgumentException $e) {
        $case9Results['masterUpdate'] = $e->getMessage();
    }
    check("masterUpdate('{$maliciousSet}', ...) โยน InvalidArgumentException — ข้อความ: \"{$case9Results['masterUpdate']}\"", str_starts_with($case9Results['masterUpdate'], 'ไม่พบชุดข้อมูลหลัก'));

    try {
        masterToggleActive($maliciousSet, 1, false);
        $case9Results['masterToggleActive'] = 'ไม่โยน (FAIL)';
    } catch (InvalidArgumentException $e) {
        $case9Results['masterToggleActive'] = $e->getMessage();
    }
    check("masterToggleActive('{$maliciousSet}', ...) โยน InvalidArgumentException — ข้อความ: \"{$case9Results['masterToggleActive']}\"", str_starts_with($case9Results['masterToggleActive'], 'ไม่พบชุดข้อมูลหลัก'));

    try {
        masterInUse($maliciousSet, 1);
        $case9Results['masterInUse'] = 'ไม่โยน (FAIL)';
    } catch (InvalidArgumentException $e) {
        $case9Results['masterInUse'] = $e->getMessage();
    }
    check("masterInUse('{$maliciousSet}', 1) โยน InvalidArgumentException — ข้อความ: \"{$case9Results['masterInUse']}\"", str_starts_with($case9Results['masterInUse'], 'ไม่พบชุดข้อมูลหลัก'));

    $usersExistsAfter = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'users'")->fetchColumn();
    check("หลังทดสอบข้อ 9 ทั้งหมด: ตาราง users ยังอยู่ครบ ไม่ถูก DROP (พิสูจน์ว่าไม่มี query ใดถูกรันเลย)", $usersExistsAfter === 1);

    echo "รายละเอียดข้อความ exception ของข้อ 9 (ทุกฟังก์ชัน):\n";
    foreach ($case9Results as $fn => $msg) {
        echo "  {$fn}(\"{$maliciousSet}\", ...) => {$msg}\n";
    }

    // ==========================================================================
    // ข้อ 10-11: asset_categories ตรวจช่วงค่าตัวเลข
    // ==========================================================================
    $lifeYearsThrew = false;
    try {
        masterCreate('asset_categories', [
            'code' => MDTEST_PREFIX . 'astcat1',
            'name_th' => 'ทดสอบอายุใช้งานเกิน',
            'default_life_years' => 200,
        ]);
    } catch (InvalidArgumentException $e) {
        $lifeYearsThrew = true;
    }
    check("ข้อ 10: asset_categories default_life_years=200 ถูกปฏิเสธด้วย InvalidArgumentException", $lifeYearsThrew === true);

    $salvageThrew = false;
    try {
        masterCreate('asset_categories', [
            'code' => MDTEST_PREFIX . 'astcat2',
            'name_th' => 'ทดสอบมูลค่าซากติดลบ',
            'default_salvage_rate' => -5,
        ]);
    } catch (InvalidArgumentException $e) {
        $salvageThrew = true;
    }
    check("ข้อ 11: asset_categories default_salvage_rate=-5 ถูกปฏิเสธด้วย InvalidArgumentException", $salvageThrew === true);

    // เผื่อพิสูจน์ว่าค่าที่ถูกต้องผ่านได้จริง (ไม่ใช่ปฏิเสธทุกอย่าง)
    $validAstCatId = masterCreate('asset_categories', [
        'code' => MDTEST_PREFIX . 'astcat_ok',
        'name_th' => 'ทดสอบค่าที่ถูกต้อง',
        'default_life_years' => 10,
        'default_salvage_rate' => 5.5,
    ]);
    check("asset_categories ด้วยค่าตัวเลขที่ถูกต้อง (10 ปี, 5.5%) สร้างสำเร็จ", $validAstCatId > 0);
    check("masterInUse('asset_categories', ...) คืนเท็จเสมอในเฟสนี้ (ยังไม่มีตารางอ้างอิง)", masterInUse('asset_categories', $validAstCatId) === false);

    // ==========================================================================
    // ข้อ 14-16 (A08 Task 3): doc_types — สามกฎที่ formatDocNo() บังคับอยู่แล้วตอนออก
    // เอกสารจริง ต้องดักซ้ำที่ชั้นบันทึกฟอร์มด้วย ไม่ใช่ปล่อยให้ผู้ใช้เจอ exception
    // ตอนกำลังออกเอกสาร (ดูคอมเมนต์ของ _masterValidateDocType() ใน master_data.php)
    // ==========================================================================

    // ข้อ 14: prefix ว่าง ถูกปฏิเสธ
    $emptyPrefixThrew = false;
    try {
        masterCreate('doc_types', [
            'code' => MDTEST_PREFIX . 'dt1', 'label_th' => 'ทดสอบ prefix ว่าง',
            'prefix' => '', 'format_pattern' => '{prefix}{no}/{year}', 'number_padding' => 3, 'module' => 'test',
        ]);
    } catch (InvalidArgumentException $e) {
        $emptyPrefixThrew = true;
    }
    check("ข้อ 14a: doc_types prefix ว่าง ถูกปฏิเสธด้วย InvalidArgumentException", $emptyPrefixThrew === true);

    $longPrefixThrew = false;
    try {
        masterCreate('doc_types', [
            'code' => MDTEST_PREFIX . 'dt2', 'label_th' => 'ทดสอบ prefix ยาวเกิน',
            'prefix' => str_repeat('ก', 21), 'format_pattern' => '{prefix}{no}/{year}', 'number_padding' => 3, 'module' => 'test',
        ]);
    } catch (InvalidArgumentException $e) {
        $longPrefixThrew = true;
    }
    check("ข้อ 14b: doc_types prefix ยาวเกิน 20 ตัวอักษร ถูกปฏิเสธด้วย InvalidArgumentException", $longPrefixThrew === true);

    // ข้อ 15 (สำคัญที่สุด): format_pattern ไม่มี {no} ถูกปฏิเสธ — กฎเดียวกับที่ formatDocNo() บังคับ
    $noNoThrew = false;
    $noNoMessage = '';
    try {
        masterCreate('doc_types', [
            'code' => MDTEST_PREFIX . 'dt3', 'label_th' => 'ทดสอบไม่มี {no}',
            'prefix' => 'ทด.', 'format_pattern' => '{prefix}/{year}', 'number_padding' => 3, 'module' => 'test',
        ]);
    } catch (InvalidArgumentException $e) {
        $noNoThrew = true;
        $noNoMessage = $e->getMessage();
    }
    check("ข้อ 15: doc_types format_pattern ไม่มี {no} ถูกปฏิเสธด้วย InvalidArgumentException — ข้อความ: \"{$noNoMessage}\"", $noNoThrew === true && str_contains($noNoMessage, '{no}'));

    // ข้อ 16: number_padding นอกช่วง 1-10 ถูกปฏิเสธ (ทั้งต่ำกว่าและสูงกว่า)
    $paddingZeroThrew = false;
    try {
        masterCreate('doc_types', [
            'code' => MDTEST_PREFIX . 'dt4', 'label_th' => 'ทดสอบ padding=0',
            'prefix' => 'ทด.', 'format_pattern' => '{prefix}{no}/{year}', 'number_padding' => 0, 'module' => 'test',
        ]);
    } catch (InvalidArgumentException $e) {
        $paddingZeroThrew = true;
    }
    check("ข้อ 16a: doc_types number_padding=0 ถูกปฏิเสธด้วย InvalidArgumentException", $paddingZeroThrew === true);

    $paddingElevenThrew = false;
    try {
        masterCreate('doc_types', [
            'code' => MDTEST_PREFIX . 'dt5', 'label_th' => 'ทดสอบ padding=11',
            'prefix' => 'ทด.', 'format_pattern' => '{prefix}{no}/{year}', 'number_padding' => 11, 'module' => 'test',
        ]);
    } catch (InvalidArgumentException $e) {
        $paddingElevenThrew = true;
    }
    check("ข้อ 16b: doc_types number_padding=11 ถูกปฏิเสธด้วย InvalidArgumentException", $paddingElevenThrew === true);

    // เผื่อพิสูจน์ว่าค่าที่ถูกต้องผ่านได้จริง (ไม่ใช่ปฏิเสธทุกอย่าง) และแก้ไขภายหลังก็ยังผ่านกฎเดิม
    $validDocTypeId = masterCreate('doc_types', [
        'code' => MDTEST_PREFIX . 'dt_ok', 'label_th' => 'ทดสอบค่าที่ถูกต้อง',
        'prefix' => 'ทด.', 'format_pattern' => '{prefix}{no}/{year}', 'number_padding' => 4, 'module' => 'test',
    ]);
    check("doc_types ด้วยค่าที่ถูกต้องสร้างสำเร็จ", $validDocTypeId > 0);

    $updateNoNoThrew = false;
    try {
        masterUpdate('doc_types', $validDocTypeId, ['format_pattern' => 'ไม่มีตัวแปรเลย']);
    } catch (InvalidArgumentException $e) {
        $updateNoNoThrew = true;
    }
    check("masterUpdate('doc_types', ...) ด้วย format_pattern ไม่มี {no} ก็ถูกปฏิเสธเช่นกัน (ไม่ใช่แค่ตอนสร้าง)", $updateNoNoThrew === true);

    // ==========================================================================
    // ข้อ 13 (A06 Task 3, ข้อทดสอบที่ 1 ของหน้าจัดการข้อมูลหลัก): ค่า set ที่ไม่อยู่ใน
    // whitelist ต้องไม่ทำให้เกิด query ใด ๆ — masterIsValidSet() เป็นฟังก์ชัน pure ที่หน้า
    // public/pm/settings/master.php เรียกใช้ตอนอ่าน $_GET['set'] แทนที่จะตรวจเอง (ตรรกะ
    // ต้องอยู่ในโมดูลเพื่อให้ทดสอบด้วย CLI ได้ตามที่แผน A06 กำหนด)
    // ==========================================================================
    check("masterIsValidSet('material_categories') คืนจริง (อยู่ใน whitelist)", masterIsValidSet('material_categories') === true);
    check("masterIsValidSet('{$maliciousSet}') คืนเท็จ (ไม่อยู่ใน whitelist ไม่โยน exception ไม่มี query)", masterIsValidSet($maliciousSet) === false);
    check("masterIsValidSet('') คืนเท็จ", masterIsValidSet('') === false);

    echo "ALL PASS\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
} finally {
    // ==========================================================================
    // ข้อ 12: จำนวนแถวของทุกตารางกลับเท่าเดิมหลังจบเทสต์
    // ==========================================================================
    cleanupTestRows($pdo);
    $countsAfter = rowCounts($pdo);
    foreach (MDTEST_TABLES as $table) {
        $before = $countsBefore[$table];
        $after  = $countsAfter[$table];
        $ok = $before === $after;
        echo ($ok ? "PASS" : "FAIL") . " - ข้อ 12: จำนวนแถวตาราง {$table} กลับเท่าเดิม (ก่อน {$before} หลัง {$after})\n";
        if (!$ok) $anyFail = true;
    }
}

exit(!empty($anyFail) ? 1 : 0);
