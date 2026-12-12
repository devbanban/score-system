<?php
/**
 * หน้าแรก — เลือกบทบาทเข้าใช้งาน
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/functions.php';

if (is_teacher()) redirect('teacher/index.php');
if (is_student()) redirect('student/index.php');
?>
<!doctype html>
<html lang="th">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(APP_NAME) ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Thai:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= e(url('assets/css/style.css')) ?>">
</head>
<body>
<div class="landing">
  <div class="landing-inner">
    <h1><?= e(APP_NAME) ?></h1>
    <p class="lead">เช็กคะแนนและตรวจงานค้างได้ด้วยตัวเอง · ส่งงานแบบ On-hand ไม่ต้องอัปโหลดไฟล์เข้าระบบ</p>

    <div class="role-cards">
      <a class="role-card" href="<?= e(url('auth/login.php')) ?>">
        <div class="stat-ico ic-blue">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
            <path d="M22 10 12 5 2 10l10 5 10-5z"/><path d="M6 12v5c3 3 9 3 12 0v-5"/>
          </svg>
        </div>
        <h3>สำหรับนักเรียน</h3>
        <p>เข้าสู่ระบบด้วยรหัสนักเรียน เพื่อดูคะแนนรายวิชา จำนวนงานค้าง และกำหนดส่ง</p>
      </a>

      <a class="role-card" href="<?= e(url('auth/login.php?role=teacher')) ?>">
        <div class="stat-ico ic-green">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
            <path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/>
          </svg>
        </div>
        <h3>สำหรับครู / ผู้ดูแล</h3>
        <p>บันทึกคะแนนรายบุคคล อัปเดตสถานะงานค้าง และพิมพ์หรือส่งออกสรุปคะแนน</p>
      </a>
    </div>

    <p class="landing-foot">
      <?= e(SCHOOL_NAME) ?>
      <?php if (CREDIT_NAME !== ''): ?>
        <span class="credit">พัฒนาโดย
          <a href="<?= e(CREDIT_URL) ?>" target="_blank" rel="noopener noreferrer">
            <?= e(CREDIT_NAME) ?></a>
        </span>
      <?php endif; ?>
    </p>
  </div>
</div>
</body>
</html>
