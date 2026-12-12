<?php
/**
 * ส่วนหัวของทุกหน้า (เมนู + แถบด้านข้าง)
 * ตัวแปรที่ใช้ได้:  $pageTitle, $pageSubtitle, $activeNav, $pageActions (HTML)
 */
require_once __DIR__ . '/functions.php';

$pageTitle    = $pageTitle    ?? APP_NAME;
$pageSubtitle = $pageSubtitle ?? '';
$activeNav    = $activeNav    ?? '';
$pageActions  = $pageActions  ?? '';

$teacher = auth_user();
$student = auth_student();

$navItems = [];
if ($teacher && is_admin()) {
    // ผู้ดูแลระบบ — งานธุรการ/ทะเบียน (ไม่มีเมนูที่เกี่ยวกับคะแนนนักเรียน)
    $navItems = [
        ['key' => 'dashboard', 'url' => 'teacher/index.php',    'label' => 'ภาพรวมระบบ',     'icon' => 'grid'],
        ['key' => 'students',  'url' => 'teacher/students.php', 'label' => 'ทะเบียนนักเรียน', 'icon' => 'users'],
        ['key' => 'subjects',  'url' => 'teacher/subjects.php', 'label' => 'รายวิชา',        'icon' => 'book'],
        ['key' => 'import',    'url' => 'teacher/import.php',   'label' => 'นำเข้าข้อมูล',    'icon' => 'upload'],
        ['key' => 'users',     'url' => 'teacher/users.php',    'label' => 'ผู้ใช้ระบบ',      'icon' => 'shield'],
        ['key' => 'help',      'url' => 'help.php',             'label' => 'คู่มือการใช้งาน', 'icon' => 'help'],
        ['key' => 'privacy',   'url' => 'privacy.php',          'label' => 'นโยบายความเป็นส่วนตัว', 'icon' => 'lock'],
    ];
} elseif ($teacher) {
    // ครูผู้สอน — งานวิชาการของรายวิชาที่ตนสอน
    $navItems = [
        ['key' => 'dashboard',   'url' => 'teacher/index.php',       'label' => 'แดชบอร์ด',       'icon' => 'grid'],
        ['key' => 'subjects',    'url' => 'teacher/subjects.php',    'label' => 'รายวิชาของฉัน',  'icon' => 'book'],
        ['key' => 'assignments', 'url' => 'teacher/assignments.php', 'label' => 'รายการงาน',      'icon' => 'file'],
        ['key' => 'grade',       'url' => 'teacher/grade.php',       'label' => 'บันทึกคะแนน',    'icon' => 'check'],
        ['key' => 'pending',     'url' => 'teacher/pending.php',     'label' => 'ติดตามงานค้าง',  'icon' => 'alert'],
        ['key' => 'risk',        'url' => 'teacher/risk.php',        'label' => 'วิเคราะห์ความเสี่ยง', 'icon' => 'pulse'],
        ['key' => 'followup',    'url' => 'teacher/risk_followup.php', 'label' => 'ผลการช่วยเหลือ', 'icon' => 'target'],
        ['key' => 'students',    'url' => 'teacher/students.php',    'label' => 'นักเรียนของฉัน', 'icon' => 'users'],
        ['key' => 'reports',     'url' => 'teacher/reports.php',     'label' => 'รายงานสรุป',     'icon' => 'chart'],
        ['key' => 'help',        'url' => 'help.php',                'label' => 'คู่มือการใช้งาน','icon' => 'help'],
    ];
} elseif ($student) {
    $navItems = [
        ['key' => 'home',     'url' => 'student/index.php',    'label' => 'ภาพรวมของฉัน', 'icon' => 'grid'],
        ['key' => 'scores',   'url' => 'student/scores.php',   'label' => 'คะแนนรายวิชา', 'icon' => 'chart'],
        ['key' => 'pending',  'url' => 'student/pending.php',  'label' => 'งานค้างส่ง',   'icon' => 'alert'],
        ['key' => 'profile',  'url' => 'student/profile.php',  'label' => 'ข้อมูลส่วนตัว','icon' => 'users'],
        ['key' => 'help',     'url' => 'help.php',             'label' => 'คู่มือการใช้งาน','icon' => 'help'],
    ];
}
?>
<!doctype html>
<html lang="th">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($pageTitle) ?> · <?= e(APP_NAME) ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Thai:wght@400;500;600;700&display=swap" rel="stylesheet">
<?php
// ต่อท้ายด้วยเวลาที่ไฟล์ถูกแก้ล่าสุด เพื่อให้เบราว์เซอร์โหลดสไตล์ใหม่ทันทีหลังอัปเดต
// (ไม่งั้นผู้ใช้จะยังเห็นหน้าตาเดิมจนกว่าจะล้างแคชเอง)
$cssPath = __DIR__ . '/../assets/css/style.css';
$cssVer  = is_file($cssPath) ? (string)filemtime($cssPath) : '1';
?>
<link rel="stylesheet" href="<?= e(url('assets/css/style.css')) ?>?v=<?= e($cssVer) ?>">
<link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><text y='.9em' font-size='90'>📋</text></svg>">
</head>
<body>
<div class="app<?= ($teacher || $student) ? '' : ' app-plain' ?>">

<?php if ($teacher || $student): ?>
<aside class="sidebar" id="sidebar">
    <div class="brand">
        <div class="brand-mark">SC</div>
        <div class="brand-text">
            <strong><?= e(APP_SHORT) ?></strong>
            <span><?= e(SCHOOL_NAME) ?></span>
        </div>
    </div>

    <nav class="nav">
        <?php foreach ($navItems as $item): ?>
            <a class="nav-link<?= $activeNav === $item['key'] ? ' is-active' : '' ?>"
               href="<?= e(url($item['url'])) ?>">
                <?= icon($item['icon']) ?><span><?= e($item['label']) ?></span>
            </a>
        <?php endforeach; ?>
    </nav>

    <div class="sidebar-foot">
        <div class="who">
            <div class="avatar"><?= e(mb_substr($teacher['full_name'] ?? student_name($student ?? []), 0, 1)) ?></div>
            <div class="who-text">
                <strong><?= e($teacher['full_name'] ?? student_name($student ?? [])) ?></strong>
                <span><?= $teacher ? (is_admin() ? 'ผู้ดูแลระบบ' : 'ครูผู้สอน') : 'รหัส ' . e($student['student_code'] ?? '') ?></span>
            </div>
        </div>
        <form method="post" action="<?= e(url('auth/logout.php')) ?>">
            <?= csrf_field() ?>
            <button class="btn btn-ghost btn-block" type="submit"><?= icon('logout') ?> ออกจากระบบ</button>
        </form>
    </div>
</aside>
<?php endif; ?>

<main class="main">
<?php if ($teacher || $student): ?>
    <header class="topbar">
        <button class="hamburger" type="button" id="menuToggle" aria-label="เมนู">
            <span></span><span></span><span></span>
        </button>
        <div class="topbar-title">
            <h1><?= e($pageTitle) ?></h1>
            <?php if ($pageSubtitle !== ''): ?><p><?= e($pageSubtitle) ?></p><?php endif; ?>
        </div>
        <div class="topbar-actions"><?= $pageActions ?></div>
    </header>
<?php endif; ?>

    <div class="content">
        <?php foreach (take_flashes() as $f): ?>
            <div class="alert alert-<?= e($f['type']) ?>"><?= e($f['message']) ?></div>
        <?php endforeach; ?>
