<?php
/**
 * นักเรียน — ข้อมูลส่วนตัว + เปลี่ยนรหัสผ่าน
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me  = require_student();
$sid = (int)$me['id'];

$st = db()->prepare('SELECT * FROM students WHERE id = ?');
$st->execute([$sid]);
$student = $st->fetch();
if (!$student) {
    redirect('auth/logout.php');
}

$errors = [];

if (is_post()) {
    csrf_verify();
    $action = input('action');

    if ($action === 'contact') {
        $email = (string)input('email');
        $phone = (string)input('phone');
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'รูปแบบอีเมลไม่ถูกต้อง';
        }
        if (!$errors) {
            $up = db()->prepare('UPDATE students SET email = ?, phone = ? WHERE id = ?');
            $up->execute([$email ?: null, $phone ?: null, $sid]);
            flash('success', 'บันทึกข้อมูลติดต่อเรียบร้อยแล้ว');
            redirect('student/profile.php');
        }
    }

    if ($action === 'password') {
        $old  = (string)input('old_password');
        $new  = (string)input('new_password');
        $conf = (string)input('confirm_password');

        if (!password_verify($old, $student['password_hash'])) {
            $errors[] = 'รหัสผ่านเดิมไม่ถูกต้อง';
        }
        if (mb_strlen($new) < 6) {
            $errors[] = 'รหัสผ่านใหม่ต้องมีอย่างน้อย 6 ตัวอักษร';
        }
        if ($new !== $conf) {
            $errors[] = 'ยืนยันรหัสผ่านใหม่ไม่ตรงกัน';
        }
        if (!$errors) {
            $up = db()->prepare(
                'UPDATE students SET password_hash = ?, must_change_password = 0 WHERE id = ?'
            );
            $up->execute([password_hash($new, PASSWORD_DEFAULT), $sid]);
            flash('success', 'เปลี่ยนรหัสผ่านเรียบร้อยแล้ว');
            redirect('student/profile.php');
        }
    }
}

$pageTitle    = 'ข้อมูลส่วนตัว';
$pageSubtitle = 'ตรวจสอบข้อมูลและเปลี่ยนรหัสผ่านของคุณ';
$activeNav    = 'profile';
require __DIR__ . '/../includes/header.php';
?>

<?php foreach ($errors as $msg): ?>
  <div class="alert alert-danger"><?= e($msg) ?></div>
<?php endforeach; ?>

<?php if ((int)$student['must_change_password'] === 1): ?>
  <div class="alert alert-warning">ระบบกำหนดให้คุณเปลี่ยนรหัสผ่านก่อนใช้งาน กรุณาตั้งรหัสผ่านใหม่ด้านล่าง</div>
<?php endif; ?>

<div class="grid grid-2">
  <div class="card">
    <div class="card-head"><h2>ข้อมูลนักเรียน<span class="sub">แก้ไขได้เฉพาะข้อมูลติดต่อ · ข้อมูลอื่นติดต่อครู</span></h2></div>
    <div class="card-body">
      <dl class="kv" style="margin:0 0 18px">
        <dt>รหัสนักเรียน</dt><dd><?= e($student['student_code']) ?></dd>
        <dt>ชื่อ - สกุล</dt><dd><?= e(student_name($student)) ?></dd>
        <dt>ระดับชั้น / ห้อง</dt><dd><?= e(($student['class_level'] ?? '-') . ' / ' . ($student['room'] ?? '-')) ?></dd>
        <dt>เลขที่</dt><dd><?= e((string)($student['number_in_room'] ?? '-')) ?></dd>
        <dt>เข้าใช้งานล่าสุด</dt><dd><?= e(thai_date($student['last_login_at'])) ?></dd>
      </dl>

      <div class="divider"></div>

      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="contact">
        <div class="form-row">
          <div class="field">
            <label for="email">อีเมล</label>
            <input class="input" id="email" name="email" type="email" value="<?= e($student['email']) ?>">
          </div>
          <div class="field">
            <label for="phone">เบอร์โทรศัพท์</label>
            <input class="input" id="phone" name="phone" value="<?= e($student['phone']) ?>">
          </div>
        </div>
        <button class="btn btn-primary" type="submit">บันทึกข้อมูลติดต่อ</button>
      </form>
    </div>
  </div>

  <div class="card">
    <div class="card-head"><h2>เปลี่ยนรหัสผ่าน<span class="sub">ควรตั้งรหัสผ่านที่คาดเดายาก อย่างน้อย 6 ตัวอักษร</span></h2></div>
    <div class="card-body">
      <form method="post" autocomplete="off">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="password">
        <div class="field">
          <label for="old_password">รหัสผ่านเดิม</label>
          <input class="input" id="old_password" name="old_password" type="password" required>
        </div>
        <div class="field">
          <label for="new_password">รหัสผ่านใหม่</label>
          <input class="input" id="new_password" name="new_password" type="password" minlength="6" required>
        </div>
        <div class="field">
          <label for="confirm_password">ยืนยันรหัสผ่านใหม่</label>
          <input class="input" id="confirm_password" name="confirm_password" type="password" minlength="6" required>
        </div>
        <button class="btn btn-primary" type="submit">เปลี่ยนรหัสผ่าน</button>
      </form>
    </div>
  </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
