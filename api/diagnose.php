<?php
declare(strict_types=1);

/**
 * Checks the file store. This app does not use MySQL.
 * Open: http://localhost/algo-knight-trader/api/diagnose.php
 */

require_once __DIR__ . '/paths.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');

function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

function step(string $label, string $status, string $detail = ''): array
{
    return ['label' => $label, 'status' => $status, 'detail' => $detail];
}

$results = [];
$anyFail = false;

$phpOk = version_compare(PHP_VERSION, '8.0.0', '>=');
$results[] = step(
    '1. PHP version',
    $phpOk ? 'OK' : 'FAIL',
    $phpOk ? 'เวอร์ชัน ' . PHP_VERSION : 'ต้องการ PHP 8.0 ขึ้นไป ได้ ' . PHP_VERSION
);
if (!$phpOk) {
    $anyFail = true;
}

$jsonOk = function_exists('json_encode') && function_exists('json_decode');
$results[] = step('2. JSON extension', $jsonOk ? 'OK' : 'FAIL', $jsonOk ? 'ใช้ได้' : 'เปิด extension=json ใน php.ini');
if (!$jsonOk) {
    $anyFail = true;
}

$imageOk = function_exists('getimagesize');
$results[] = step('3. getimagesize', $imageOk ? 'OK' : 'FAIL', $imageOk ? 'ตรวจชนิดรูปได้' : 'PHP อ่านรูปไม่ได้');
if (!$imageOk) {
    $anyFail = true;
}

$dirs = [
    'data/' => data_dir(),
    'data/systems/' => systems_dir(),
    'data/images/' => images_dir(),
    'data/images/global/misc/' => images_dir() . DIRECTORY_SEPARATOR . 'global' . DIRECTORY_SEPARATOR . 'misc',
];
foreach ($dirs as $label => $dir) {
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $ok = is_dir($dir) && is_writable($dir);
    $results[] = step(
        'โฟลเดอร์ ' . $label,
        $ok ? 'OK' : 'FAIL',
        $ok ? 'เขียนได้' : 'สร้างหรือให้สิทธิ์เขียนโฟลเดอร์นี้ไม่สำเร็จ'
    );
    if (!$ok) {
        $anyFail = true;
    }
}

$globalFile = global_path();
if (!is_file($globalFile)) {
    $results[] = step('data/global.json', 'OK', 'ยังไม่มีไฟล์ — หน้าเว็บจะสร้างเมื่อบันทึกครั้งแรก');
} else {
    $global = read_json_file($globalFile);
    $count = (is_array($global) && isset($global['systems']) && is_array($global['systems'])) ? count($global['systems']) : 0;
    $results[] = step(
        'data/global.json',
        is_array($global) ? 'OK' : 'FAIL',
        is_array($global) ? 'อ่านได้ มีระบบในสารบัญ ' . $count . ' รายการ' : 'ไฟล์ไม่ใช่ JSON'
    );
    if (!is_array($global)) {
        $anyFail = true;
    }
}

$systemFiles = glob(systems_dir() . DIRECTORY_SEPARATOR . '*.json');
$systemCount = is_array($systemFiles) ? count($systemFiles) : 0;
$results[] = step('data/systems/*.json', 'OK', 'พบไฟล์ระบบ ' . $systemCount . ' ไฟล์');

$probeDir = images_dir() . DIRECTORY_SEPARATOR . 'global' . DIRECTORY_SEPARATOR . 'misc';
$probe = $probeDir . DIRECTORY_SEPARATOR . '.write-test-' . bin2hex(random_bytes(3));
$wrote = is_dir($probeDir) && file_put_contents($probe, 'ok') !== false;
if ($wrote) {
    $removed = unlink($probe);
    $results[] = step('ทดสอบเขียนไฟล์รูป', ($wrote && $removed) ? 'OK' : 'FAIL', ($wrote && $removed) ? 'สร้างแล้วลบไฟล์ทดสอบได้' : 'เขียนได้แต่ลบไฟล์ทดสอบไม่สำเร็จ');
    if (!$removed) {
        $anyFail = true;
    }
} else {
    $results[] = step('ทดสอบเขียนไฟล์รูป', 'FAIL', 'เขียนไฟล์ใน data/images/global/misc ไม่ได้');
    $anyFail = true;
}

$upload = ini_get('upload_max_filesize') ?: '?';
$post = ini_get('post_max_size') ?: '?';
$results[] = step(
    'ขีดจำกัด PHP',
    'OK',
    'upload_max_filesize=' . $upload . ', post_max_size=' . $post . ' — ต้องไม่ต่ำกว่า 16M ถ้าจะอัปโหลดรูปใหญ่'
);
?>
<!DOCTYPE html>
<html lang="th">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Diagnostic • THE KNIGHT TRADING JOURNAL</title>
  <style>
    body { font-family: "Segoe UI", "Noto Sans Thai", sans-serif; background: #0b1220; color: #e2e8f0; margin: 0; padding: 24px; line-height: 1.5; }
    h1 { font-size: 22px; margin: 0 0 8px; }
    .sub { color: #94a3b8; font-size: 13px; margin-bottom: 24px; }
    .summary { padding: 14px 16px; border-radius: 12px; margin-bottom: 20px; font-weight: 700; }
    .summary.pass { background: #052e1a; border: 1px solid #10b981; color: #6ee7b7; }
    .summary.fail { background: #2a0e0e; border: 1px solid #ef4444; color: #fca5a5; }
    .step { background: #111827; border: 1px solid #1f2937; border-radius: 10px; padding: 14px 16px; margin-bottom: 10px; }
    .step-head { display: flex; gap: 10px; align-items: flex-start; }
    .step-label { flex: 1; font-weight: 700; }
    .badge { padding: 3px 10px; border-radius: 6px; font-size: 11px; font-weight: 800; }
    .badge.OK { background: #10b98120; color: #6ee7b7; border: 1px solid #10b98160; }
    .badge.FAIL { background: #ef444420; color: #fca5a5; border: 1px solid #ef444460; }
    .step-detail { margin-top: 8px; font-size: 12px; color: #cbd5e1; background: #0b1220; border-radius: 6px; padding: 8px 10px; font-family: ui-monospace, Consolas, monospace; white-space: pre-wrap; }
    a { color: #93c5fd; }
    .reload-btn { display: inline-block; margin-top: 14px; margin-right: 8px; padding: 8px 16px; background: #1e3a8a; color: #fff; border: 1px solid #93c5fd; border-radius: 8px; text-decoration: none; font-size: 13px; font-weight: 700; }
  </style>
</head>
<body>
  <h1>Diagnostic • JSON file store</h1>
  <div class="sub">
    ระบบนี้ไม่ใช้ MySQL ข้อมูลอยู่ที่ <code>data/global.json</code> และ <code>data/systems/*.json</code><br>
    รูปอยู่ที่ <code>data/images/&lt;รหัสระบบ&gt;/</code><br>
    Path: <code><?= h(__DIR__) ?></code><br>
    Generated: <?= h(date('Y-m-d H:i:s')) ?>
  </div>
  <div class="summary <?= $anyFail ? 'fail' : 'pass' ?>">
    <?= $anyFail ? 'มีจุดที่ยังใช้ไม่ได้ — ดูรายการด้านล่าง' : 'พร้อมใช้งาน — เปิดหน้าสมุดบันทึกแล้วรีเฟรช' ?>
  </div>
  <?php foreach ($results as $r): ?>
    <div class="step">
      <div class="step-head">
        <div class="step-label"><?= h($r['label']) ?></div>
        <div class="badge <?= h($r['status']) ?>"><?= h($r['status']) ?></div>
      </div>
      <?php if ($r['detail'] !== ''): ?>
        <div class="step-detail"><?= h($r['detail']) ?></div>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
  <a class="reload-btn" href="<?= h(($_SERVER['PHP_SELF'] ?? 'diagnose.php') . '?t=' . time()) ?>">ตรวจอีกครั้ง</a>
  <a class="reload-btn" href="../index.html" style="background:#14532d;border-color:#86efac;">กลับหน้าสมุดบันทึก</a>
</body>
</html>
