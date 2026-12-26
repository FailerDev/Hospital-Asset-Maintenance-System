<?php
require_once __DIR__ . '/../src/modules/documents/template_engine.php';

$failures = 0;
function check(string $label, bool $condition): void
{
    global $failures;
    if ($condition) {
        echo "PASS - {$label}\n";
    } else {
        echo "FAIL - {$label}\n";
        $failures++;
    }
}

// 1. ค่าเดี่ยวถูกแทนถูกต้อง
check('1. แทนค่าเดี่ยวถูกต้อง',
    renderTemplate('สวัสดี {{name}}', ['name' => 'สมชาย']) === 'สวัสดี สมชาย');

// 2. หลาย placeholder ถูกแทนครบ
check('2. แทนค่าหลาย placeholder ครบ',
    renderTemplate('{{a}}-{{b}}-{{c}}', ['a' => '1', 'b' => '2', 'c' => '3']) === '1-2-3');

// 3. placeholder ที่ไม่มีข้อมูลรองรับ throw InvalidArgumentException
try {
    renderTemplate('{{missing}}', []);
    check('3. placeholder ขาดหาย throw exception', false);
} catch (InvalidArgumentException $e) {
    check('3. placeholder ขาดหาย throw exception', strpos($e->getMessage(), 'missing') !== false);
}

// 4. loop วนซ้ำหลายแถวถูกต้อง
$result4 = renderTemplate(
    '<table>{{#items}}<tr><td>{{name}}</td><td>{{qty}}</td></tr>{{/items}}</table>',
    ['items' => [
        ['name' => 'ปากกา', 'qty' => '10'],
        ['name' => 'ดินสอ', 'qty' => '20'],
    ]]
);
check('4. loop วนซ้ำ 2 แถวถูกต้อง',
    $result4 === '<table><tr><td>ปากกา</td><td>10</td></tr><tr><td>ดินสอ</td><td>20</td></tr></table>');

// 5. loop key ที่ไม่มีข้อมูลรองรับ throw InvalidArgumentException
try {
    renderTemplate('{{#items}}{{name}}{{/items}}', []);
    check('5. loop key ขาดหาย throw exception', false);
} catch (InvalidArgumentException $e) {
    check('5. loop key ขาดหาย throw exception', strpos($e->getMessage(), 'items') !== false);
}

// 6. loop key มีอยู่แต่ไม่ใช่ array throw InvalidArgumentException
try {
    renderTemplate('{{#items}}{{name}}{{/items}}', ['items' => 'ไม่ใช่ array']);
    check('6. loop key ไม่ใช่ array throw exception', false);
} catch (InvalidArgumentException $e) {
    check('6. loop key ไม่ใช่ array throw exception', true);
}

// 7. แถวหนึ่งใน loop ไม่ใช่ array throw InvalidArgumentException
try {
    renderTemplate('{{#items}}{{name}}{{/items}}', ['items' => ['ไม่ใช่ array']]);
    check('7. แถวใน loop ไม่ใช่ array throw exception', false);
} catch (InvalidArgumentException $e) {
    check('7. แถวใน loop ไม่ใช่ array throw exception', true);
}

// 8. ใช้ array เป็น placeholder เดี่ยวโดยไม่ตั้งใจ throw InvalidArgumentException
try {
    renderTemplate('{{items}}', ['items' => [['name' => 'x']]]);
    check('8. array ใช้เป็น placeholder เดี่ยว throw exception', false);
} catch (InvalidArgumentException $e) {
    check('8. array ใช้เป็น placeholder เดี่ยว throw exception', true);
}

// 9. ข้อมูลที่มี HTML ถูก escape ป้องกัน XSS
check('9. ข้อมูลมี HTML ถูก escape',
    renderTemplate('{{note}}', ['note' => '<script>alert(1)</script>']) === '&lt;script&gt;alert(1)&lt;/script&gt;');

// 10. loop ที่ซ้อนกัน (nested) throw InvalidArgumentException
try {
    renderTemplate('{{#outer}}{{#inner}}{{x}}{{/inner}}{{/outer}}', ['outer' => [[]]]);
    check('10. loop ซ้อนกัน throw exception', false);
} catch (InvalidArgumentException $e) {
    check('10. loop ซ้อนกัน throw exception', strpos($e->getMessage(), 'ซ้อนกัน') !== false);
}

// 11. ข้อความที่ไม่มี placeholder เลยคืนค่าเดิมไม่เปลี่ยนแปลง
check('11. ข้อความไม่มี placeholder คืนค่าเดิม',
    renderTemplate('<p>ข้อความธรรมดา ไม่มีอะไรพิเศษ</p>', []) === '<p>ข้อความธรรมดา ไม่มีอะไรพิเศษ</p>');

// 12. loop ที่มี 0 แถว render เป็นสตริงว่าง (ไม่ error)
check('12. loop ว่างเปล่า (0 แถว) ไม่ error',
    renderTemplate('ก่อน{{#items}}{{name}}{{/items}}หลัง', ['items' => []]) === 'ก่อนหลัง');

echo "\n";
if ($failures > 0) {
    echo "FAILED: {$failures} check(s) ไม่ผ่าน\n";
    exit(1);
}
echo "ALL CHECKS PASSED\n";
exit(0);
