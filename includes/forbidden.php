<?php
/**
 * หน้าแจ้งว่าไม่มีสิทธิ์เข้าถึง (ใช้ร่วมกับ require_admin() / require_grader())
 */
$isAdmin      = is_admin();
$pageTitle    = 'ไม่มีสิทธิ์เข้าถึง';
$pageSubtitle = '';
$activeNav    = '';
require __DIR__ . '/header.php';
?>
<div class="card" style="max-width:640px">
  <div class="card-body" style="text-align:center;padding:44px 24px">
    <div class="stat-ico ic-red" style="margin:0 auto 16px;width:54px;height:54px">
      <?= icon('shield') ?>
    </div>
    <h2 style="margin-bottom:8px">คุณไม่มีสิทธิ์เข้าถึงหน้านี้</h2>
    <p class="t-muted" style="max-width:440px;margin:0 auto 18px">
      <?php if ($isAdmin): ?>
        ระบบแยกหน้าที่ระหว่างงานธุรการกับงานวิชาการ —
        <strong>ผู้ดูแลระบบ</strong> ดูแลบัญชีผู้ใช้ ทะเบียนนักเรียน และรายวิชา
        ส่วนคะแนนและงานค้างของนักเรียนเป็นข้อมูลที่เห็นได้เฉพาะครูผู้สอนรายวิชานั้น
      <?php else: ?>
        หน้านี้สงวนไว้สำหรับ <strong>ผู้ดูแลระบบ</strong> เท่านั้น
        หากต้องการดำเนินการ กรุณาติดต่อผู้ดูแลระบบของโรงเรียน
      <?php endif; ?>
    </p>
    <a class="btn btn-primary" href="<?= e(url('teacher/index.php')) ?>">กลับหน้าแรก</a>
  </div>
</div>
<?php require __DIR__ . '/footer.php'; ?>
