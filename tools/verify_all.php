<?php
// tools/verify_all.php — รันสคริปต์ตรวจสอบทุกตัวใน tools/ แล้วสรุปผล
// Run: /c/xampp/php/php.exe tools/verify_all.php
// คืน exit code 1 ถ้ามีสคริปต์ใดล้มเหลว เพื่อใช้เป็นเกณฑ์ปิดงานของทุกแผน

$php     = PHP_BINARY;
$scripts = glob(__DIR__ . '/verify_*.php');
sort($scripts);

// ไม่รันตัวเอง
$scripts = array_values(array_filter(
    $scripts,
    fn($f) => basename($f) !== 'verify_all.php'
));

if (!$scripts) {
    echo "ไม่พบสคริปต์ตรวจสอบใน tools/\n";
    exit(1);
}

$passed = [];
$failed = [];

foreach ($scripts as $script) {
    $name = basename($script);
    echo str_repeat('=', 60) . "\n";
    echo "รัน {$name}\n";
    echo str_repeat('=', 60) . "\n";

    $output   = [];
    $exitCode = 0;
    exec(escapeshellarg($php) . ' ' . escapeshellarg($script) . ' 2>&1', $output, $exitCode);

    echo implode("\n", $output) . "\n\n";

    if ($exitCode === 0) {
        $passed[] = $name;
    } else {
        $failed[] = $name;
    }
}

echo str_repeat('=', 60) . "\n";
echo "สรุปผล\n";
echo str_repeat('=', 60) . "\n";
echo "ผ่าน " . count($passed) . " ไฟล์\n";
foreach ($passed as $n) {
    echo "  PASS {$n}\n";
}

if ($failed) {
    echo "ล้มเหลว " . count($failed) . " ไฟล์\n";
    foreach ($failed as $n) {
        echo "  FAIL {$n}\n";
    }
    exit(1);
}

echo "\nชุดตรวจสอบผ่านทั้งหมด\n";
exit(0);
