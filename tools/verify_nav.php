<?php
// tools/verify_nav.php — ตรวจโมดูลเมนู (src/modules/shared/nav.php) และ token layer (A07 Task 2/3)
// Run: /c/xampp/php/php.exe tools/verify_nav.php
session_start();
require_once __DIR__ . '/../src/env.php';
loadEnv(__DIR__ . '/../.env');
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/modules/shared/permission.php';
require_once __DIR__ . '/../src/modules/shared/nav.php';

// ใช้ throw แทน exit(1) เมื่อเทสต์ล้ม เพราะ exit() ข้าม finally block ของ PHP ไปเลย
// (รูปแบบเดียวกับ tools/verify_fiscal_year.php) — เทสต์ด้านล่างเพิ่มแถวทดสอบและผู้ใช้ทดสอบ
// ชั่วคราวลงฐานข้อมูลจริง ถ้าเทสต์ล้มกลางคันแล้ว exit() ตรงจุดนั้น ข้อมูลทดสอบจะค้างอยู่
class VerifyCheckFailed extends RuntimeException {}

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

/** ค้นรายการ (รวมลูกหลาน) ใน navTree() ที่ label_th ตรงตามที่ระบุ */
function findNodeByLabel(array $tree, string $label): ?array {
    foreach ($tree as $node) {
        if ($node['label_th'] === $label) return $node;
        if (!empty($node['children'])) {
            $found = findNodeByLabel($node['children'], $label);
            if ($found !== null) return $found;
        }
    }
    return null;
}

$testUserId = null;

try {
    // ==========================================================================
    // เตรียมผู้ใช้ทดสอบบทบาท staff (ไม่มีผู้ใช้บทบาทนี้อยู่ในฐานจริงตอนเขียนไฟล์นี้)
    // ==========================================================================
    $pdo->prepare("DELETE FROM users WHERE username = ?")->execute(['__navtest_staff']);
    $insUser = $pdo->prepare(
        "INSERT INTO users (username, password, fullname, position, department, status)
         VALUES (?, 'x', '__navtest_ staff', '-', '-', 'active')"
    );
    $insUser->execute(['__navtest_staff']);
    $testUserId = (int)$pdo->lastInsertId();
    assignRoleByCode($pdo, $testUserId, 'staff');

    $adminUserId = 1; // มีบทบาท admin ครบทุกสิทธิ์ (ตรวจแล้วก่อนเขียนไฟล์นี้)

    // ==========================================================================
    // 1. ผู้ดูแลระบบเห็นทุกกลุ่มที่มีรายการเปิดใช้งาน
    // ==========================================================================
    // หมายเหตุ: sidebar ถูกรื้อใหม่เป็นกลุ่มเดียวระดับบนสุด "ระบบพัสดุ" (parent_id IS NULL มีแค่แถว
    // เดียว) ส่วน "ตั้งค่าพัสดุ" ที่เคยเป็น sibling ระดับบนสุดกลายเป็นลูกของ "ระบบพัสดุ" แทน (ดู
    // commit "รื้อ sidebar ใหม่เป็น 4 กลุ่มหลัก" และ c943c5f) — เทียบด้วย findNodeByLabel() ที่ค้นลึก
    // ทั้งต้นไม้แทน array_column() ระดับบนสุดเดิม ไม่ใช่ in_array() ตรง ๆ อีกต่อไป
    $adminTree = navTree($adminUserId);
    $adminGroupLabels = array_column($adminTree, 'label_th');
    check(
        "1) admin เห็นกลุ่ม 'ระบบพัสดุ' (บนสุด) และ 'ตั้งค่าพัสดุ' (ลูกของระบบพัสดุ, มีรายการเปิดใช้งานจริง)",
        in_array('ระบบพัสดุ', $adminGroupLabels, true) && findNodeByLabel($adminTree, 'ตั้งค่าพัสดุ') !== null
    );
    $adminHomeItem = findNodeByLabel($adminTree, 'หน้าแรกพัสดุ');
    $adminMasterItem = findNodeByLabel($adminTree, 'ข้อมูลหลัก');
    check("1b) admin เห็นรายการ 'หน้าแรกพัสดุ' และ 'ข้อมูลหลัก' (สองหน้าที่เปิดใช้งานแล้ว)",
        $adminHomeItem !== null && $adminMasterItem !== null);

    // ==========================================================================
    // 2. ผู้ใช้บทบาท staff ไม่เห็นกลุ่มตั้งค่าพัสดุ เพราะไม่มีสิทธิ์ system.settings.manage
    // ==========================================================================
    check("staff ไม่มีสิทธิ์ system.settings.manage (สมมติฐานของเทสต์นี้)", !can('system.settings.manage', $testUserId));
    $staffTree = navTree($testUserId);
    $staffGroupLabels = array_column($staffTree, 'label_th');
    check("2) staff ไม่เห็นกลุ่ม 'ตั้งค่าพัสดุ'", findNodeByLabel($staffTree, 'ตั้งค่าพัสดุ') === null);
    check("2b) staff ยังเห็นกลุ่ม 'ระบบพัสดุ' (มีสิทธิ์ core.index.view)", in_array('ระบบพัสดุ', $staffGroupLabels, true));

    // ==========================================================================
    // 3. กลุ่มที่ลูกทุกตัวถูกกรองออก (ด้วยสิทธิ์) ต้องไม่ปรากฏในผลลัพธ์
    // ==========================================================================
    // แทรกกลุ่มทดสอบชั่วคราวที่มีลูกเพียงตัวเดียว ผูกสิทธิ์ที่ staff ไม่มี (system.settings.manage)
    // เพื่อแยกกรณีนี้ออกจากเทสต์ข้อ 2 อย่างชัดเจน (ข้อ 2 ทดสอบกลุ่มจริงในระบบ ข้อนี้ทดสอบกลไกทั่วไป)
    $pdo->exec("DELETE FROM nav_items WHERE label_th LIKE '\\_\\_navtest\\_%'");
    $pdo->exec("INSERT INTO nav_items (id, parent_id, module, label_th, icon, url, permission_code, sort_order, is_active)
                VALUES (9001, NULL, 'system', '__navtest_group_empty', 'fa-solid fa-flask', NULL, NULL, 900, 1)");
    $pdo->exec("INSERT INTO nav_items (id, parent_id, module, label_th, icon, url, permission_code, sort_order, is_active)
                VALUES (9002, 9001, 'system', '__navtest_group_empty_child', 'fa-solid fa-flask', 'pm/x.php', 'system.settings.manage', 10, 1)");

    $staffTreeAfter = navTree($testUserId);
    check("3) กลุ่มที่ลูกทุกตัวถูกกรองด้วยสิทธิ์ (__navtest_group_empty) ไม่ปรากฏสำหรับ staff",
        findNodeByLabel($staffTreeAfter, '__navtest_group_empty') === null);

    $adminTreeAfter = navTree($adminUserId);
    check("3b) กลุ่มเดียวกันปรากฏสำหรับ admin ที่มีสิทธิ์ system.settings.manage (พิสูจน์ว่าไม่ได้หายเพราะบั๊กอื่น)",
        findNodeByLabel($adminTreeAfter, '__navtest_group_empty') !== null);

    // ==========================================================================
    // 4. รายการที่ is_active = 0 ไม่ปรากฏ แม้ผู้ใช้จะมีสิทธิ์
    // ==========================================================================
    // เดิมเทสต์นี้อิง id=13 'ใบเบิก' (permission_code=inventory.requisition.create) ที่เคยเป็น
    // is_active=0 จริงในฐานข้อมูล — B03 Task 5 เปิดใช้งานแถวนั้นแล้ว (เมนู "ใบเบิก" มีหน้าจริง
    // รองรับครบทั้งสามหน้าแล้ว) ทำให้สมมติฐานเดิมพัง เทสต์นี้จึงเปลี่ยนมาใช้แถวทดสอบของตัวเอง
    // (รูปแบบเดียวกับ __navtest_group_empty ของข้อ 3 ด้านบน) แทนการอิงสถานะ is_active ของแถว
    // จริงในระบบ ซึ่งเปลี่ยนแปลงได้ทุกครั้งที่มีแผนงานใหม่เปิดเมนูเพิ่ม ไม่ควรผูกเทสต์ไว้กับมัน
    $pdo->exec("DELETE FROM nav_items WHERE label_th = '__navtest_inactive_item'");
    $pdo->exec("INSERT INTO nav_items (id, parent_id, module, label_th, icon, url, permission_code, sort_order, is_active)
                VALUES (9005, NULL, 'inventory', '__navtest_inactive_item', 'fa-solid fa-flask', 'pm/inventory/__navtest.php', 'inventory.requisition.create', 903, 0)");
    check("staff มีสิทธิ์ inventory.requisition.create (สมมติฐานของเทสต์นี้)", can('inventory.requisition.create', $testUserId));
    $staffTreeAfter = navTree($testUserId);
    check("4) แถวทดสอบ is_active=0 ไม่ปรากฏสำหรับ staff แม้จะมีสิทธิ์ inventory.requisition.create",
        findNodeByLabel($staffTreeAfter, '__navtest_inactive_item') === null);

    // ==========================================================================
    // 5. renderNav คืนสตริงที่มี class ของ Font Awesome และไม่มี emoji
    // ==========================================================================
    $htmlAdmin = renderNav($adminUserId, '');
    check("5) renderNav() คืนสตริง (ไม่ echo)", is_string($htmlAdmin) && $htmlAdmin !== '');
    check("5b) มี class Font Awesome ('fa-solid') ในผลลัพธ์", strpos($htmlAdmin, 'fa-solid') !== false);
    // ช่วง Unicode ของ emoji ทั่วไป (Misc Symbols & Pictographs, Emoticons, Transport, Supplemental Symbols)
    $hasEmoji = (bool)preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $htmlAdmin);
    check("5c) ไม่มี emoji ปะปนในผลลัพธ์", $hasEmoji === false);

    // ==========================================================================
    // 6. label_th ที่มีอักขระ < > & ถูก escape ในผลลัพธ์ (ป้องกัน HTML injection ผ่านเมนู)
    // ==========================================================================
    $xssLabel = '__navtest_<script>alert(1)</script>';
    $pdo->exec("INSERT INTO nav_items (id, parent_id, module, label_th, icon, url, permission_code, sort_order, is_active)
                VALUES (9003, NULL, 'system', " . $pdo->quote($xssLabel) . ", 'fa-solid fa-flask', 'pm/xss.php', NULL, 901, 1)");
    $htmlXss = renderNav($adminUserId, '');
    check("6) label_th '<script>alert(1)</script>' ไม่ปรากฏดิบใน HTML (ไม่มี '<script>' โดยไม่ escape)",
        strpos($htmlXss, '<script>alert(1)</script>') === false);
    check("6b) พบรูป escape แล้ว '&lt;script&gt;alert(1)&lt;/script&gt;' แทน",
        strpos($htmlXss, '&lt;script&gt;alert(1)&lt;/script&gt;') !== false);

    // ==========================================================================
    // 7. icon ที่มีเครื่องหมายคำพูดคู่ ไม่ทำให้ attribute แตก
    // ==========================================================================
    $quoteIcon = 'fa-solid fa-flask" onmouseover="alert(1)';
    $pdo->exec("INSERT INTO nav_items (id, parent_id, module, label_th, icon, url, permission_code, sort_order, is_active)
                VALUES (9004, NULL, 'system', '__navtest_quote_icon', " . $pdo->quote($quoteIcon) . ", 'pm/quote.php', NULL, 902, 1)");
    $htmlQuote = renderNav($adminUserId, '');
    check("7) icon ที่มี '\"' ไม่หลุดออกจาก attribute class= ดิบ (ไม่พบ 'class=\"fa-solid fa-flask\" onmouseover=' ดิบ)",
        strpos($htmlQuote, 'class="fa-solid fa-flask" onmouseover="alert(1)"') === false);
    check("7b) พบรูป escape แล้วของเครื่องหมายคำพูด (&quot;) ในผลลัพธ์แทน",
        strpos($htmlQuote, '&quot;') !== false);

    // ==========================================================================
    // ไฮไลต์รายการปัจจุบัน (ข้อกำหนดที่ 7 ของ Step 3)
    // ==========================================================================
    $htmlCurrent = renderNav($adminUserId, 'pm/settings/master.php');
    check("ไฮไลต์: renderNav() ใส่ class 'pm-nav-active' ให้รายการที่ตรงกับ currentKey",
        strpos($htmlCurrent, 'pm-nav-active') !== false);
    $htmlNoCurrent = renderNav($adminUserId, '');
    check("ไฮไลต์: ไม่มี currentKey แล้วไม่มี class 'pm-nav-active' เลย",
        strpos($htmlNoCurrent, 'pm-nav-active') === false);

    // ==========================================================================
    // Task 3 Step 4 — ทุก token ที่ปรากฏใน .dark ต้องมีอยู่ใน :root ด้วย (โหมดสว่างต้องมีค่าเสมอ)
    // ==========================================================================
    $tokensPath = __DIR__ . '/../public/assets/css/tokens.css';
    check("ไฟล์ public/assets/css/tokens.css มีอยู่จริง", file_exists($tokensPath));
    $css = file_get_contents($tokensPath);

    // ตัดไฟล์เป็นสองส่วนคร่าว ๆ: บล็อก :root{...} แรก กับบล็อก .dark{...} แรก
    // (พอสำหรับไฟล์ token เดี่ยว ๆ ที่ไม่มี :root/.dark ซ้อนกันหลายชั้น)
    preg_match('/:root\s*{(.*?)}/s', $css, $rootMatch);
    preg_match('/\.dark\s*{(.*?)}/s', $css, $darkMatch);
    check(":root {} มีอยู่ในไฟล์", isset($rootMatch[1]));
    check(".dark {} มีอยู่ในไฟล์", isset($darkMatch[1]));

    preg_match_all('/(--[a-zA-Z0-9-]+)\s*:/', $rootMatch[1] ?? '', $rootTokenMatches);
    preg_match_all('/(--[a-zA-Z0-9-]+)\s*:/', $darkMatch[1] ?? '', $darkTokenMatches);
    $rootTokens = $rootTokenMatches[1];
    $darkTokens = $darkTokenMatches[1];

    check("พบ token ใน :root อย่างน้อยหนึ่งตัว", count($rootTokens) > 0);
    check("พบ token ใน .dark อย่างน้อยหนึ่งตัว", count($darkTokens) > 0);

    $missingInRoot = array_values(array_diff(array_unique($darkTokens), array_unique($rootTokens)));
    check(
        "ทุก token ที่ประกาศใน .dark (" . count(array_unique($darkTokens)) . " ตัว) มีนิยามอยู่ใน :root ด้วย"
        . (empty($missingInRoot) ? "" : " — ขาด: " . implode(', ', $missingInRoot)),
        empty($missingInRoot)
    );

} finally {
    // เก็บกวาดข้อมูลทดสอบทั้งหมดเสมอ ไม่ว่าเทสต์จะผ่านหรือไม่ (เหตุผลเดียวกับ verify_fiscal_year.php)
    $pdo->exec("DELETE FROM nav_items WHERE label_th LIKE '\\_\\_navtest\\_%'");
    if ($testUserId !== null) {
        $pdo->prepare("DELETE FROM user_roles WHERE user_id = ?")->execute([$testUserId]);
        $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$testUserId]);
    }
}

echo "\nชุดตรวจสอบผ่านทั้งหมด\n";
exit(0);
