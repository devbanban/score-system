<?php
/**
 * หน้าเข้าสู่ระบบ (นักเรียน / ครู)
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

if (is_teacher()) redirect('teacher/index.php');
if (is_student()) redirect('student/index.php');

$role   = (input('role', 'GET') === 'teacher') ? 'teacher' : 'student';
$errors = [];
$identifier = '';

if (is_post()) {
    csrf_verify();
    $role       = input('role') === 'teacher' ? 'teacher' : 'student';
    $identifier = (string)input('identifier');
    $password   = (string)input('password');

    if ($identifier === '' || $password === '') {
        $errors[] = 'กรุณากรอกข้อมูลให้ครบถ้วน';
    } elseif (($wait = login_lock_seconds_left($role, $identifier)) > 0) {
        $errors[] = 'พยายามเข้าสู่ระบบผิดหลายครั้งเกินไป กรุณารออีกประมาณ '
                  . (int)ceil($wait / 60) . ' นาที แล้วลองใหม่';
    } else {
        // ใช้ข้อความผิดพลาดเดียวกันทุกกรณี เพื่อไม่ให้เดาได้ว่ามีบัญชีนี้อยู่จริงหรือไม่
        $generic = $role === 'teacher'
            ? 'ชื่อผู้ใช้หรือรหัสผ่านไม่ถูกต้อง'
            : 'รหัสนักเรียนหรือรหัสผ่านไม่ถูกต้อง';

        if ($role === 'teacher') {
            $st = db()->prepare('SELECT * FROM users WHERE username = ? LIMIT 1');
            $st->execute([$identifier]);
            $row = $st->fetch();

            // เรียก password_verify เสมอ (แม้ไม่พบบัญชี) ให้เวลาตอบสนองใกล้เคียงกัน
            $hash = $row['password_hash'] ?? '$2y$12$invalidinvalidinvalidinvalidinvalidinvalidinvalidinvalidxx';
            $ok   = password_verify($password, $hash) && $row && (int)$row['is_active'] === 1;

            if ($ok) {
                session_regenerate_id(true);
                unset($_SESSION['student']);
                login_clear_failures($role, $identifier);
                $_SESSION['user'] = [
                    'id'        => (int)$row['id'],
                    'username'  => $row['username'],
                    'full_name' => $row['full_name'],
                    'role'      => $row['role'],
                ];
                $up = db()->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?');
                $up->execute([$row['id']]);
                flash('success', 'ยินดีต้อนรับ ' . $row['full_name']);
                redirect('teacher/index.php');
            }
        } else {
            $st = db()->prepare('SELECT * FROM students WHERE student_code = ? LIMIT 1');
            $st->execute([$identifier]);
            $row = $st->fetch();

            $hash = $row['password_hash'] ?? '$2y$12$invalidinvalidinvalidinvalidinvalidinvalidinvalidinvalidxx';
            $ok   = password_verify($password, $hash) && $row && (int)$row['is_active'] === 1;

            if ($ok) {
                session_regenerate_id(true);
                unset($_SESSION['user']);
                login_clear_failures($role, $identifier);
                $_SESSION['student'] = [
                    'id'           => (int)$row['id'],
                    'student_code' => $row['student_code'],
                    'prefix'       => $row['prefix'],
                    'first_name'   => $row['first_name'],
                    'last_name'    => $row['last_name'],
                    'class_level'  => $row['class_level'],
                    'room'         => $row['room'],
                ];
                $up = db()->prepare('UPDATE students SET last_login_at = NOW() WHERE id = ?');
                $up->execute([$row['id']]);
                flash('success', 'ยินดีต้อนรับ ' . student_name($row));
                redirect((int)$row['must_change_password'] === 1
                    ? 'student/profile.php' : 'student/index.php');
            }
        }

        login_record_failure($role, $identifier);
        $errors[] = $generic;
    }
}

$pageTitle = 'เข้าสู่ระบบ';
?>
<!doctype html>
<html lang="th">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>เข้าสู่ระบบ · <?= e(APP_NAME) ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Thai:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= e(url('assets/css/style.css')) ?>">
</head>
<body>
<div class="auth-wrap">
  <div class="auth-card">
    <div class="auth-head">
      <div class="brand-mark">SC</div>
      <h1><?= e(APP_NAME) ?></h1>
      <p><?= e(SCHOOL_NAME) ?></p>
    </div>

    <div class="tabs">
      <a class="<?= $role === 'student' ? 'is-active' : '' ?>" href="<?= e(url('auth/login.php')) ?>">นักเรียน</a>
      <a class="<?= $role === 'teacher' ? 'is-active' : '' ?>" href="<?= e(url('auth/login.php?role=teacher')) ?>">ครู / ผู้ดูแล</a>
    </div>

    <div class="auth-body">
      <?php foreach (take_flashes() as $f): ?>
        <div class="alert alert-<?= e($f['type']) ?>"><?= e($f['message']) ?></div>
      <?php endforeach; ?>
      <?php foreach ($errors as $msg): ?>
        <div class="alert alert-danger"><?= e($msg) ?></div>
      <?php endforeach; ?>

      <form method="post" autocomplete="off">
        <?= csrf_field() ?>
        <input type="hidden" name="role" value="<?= e($role) ?>">

        <div class="field">
          <label for="identifier"><?= $role === 'teacher' ? 'ชื่อผู้ใช้' : 'รหัสนักเรียน' ?></label>
          <input class="input" id="identifier" name="identifier" required autofocus
                 inputmode="<?= $role === 'teacher' ? 'text' : 'numeric' ?>"
                 placeholder="<?= $role === 'teacher' ? 'เช่น teacher1' : 'เช่น 65001' ?>"
                 value="<?= e($identifier) ?>">
        </div>

        <div class="field">
          <label for="password">รหัสผ่าน</label>
          <input class="input" id="password" name="password" type="password" required placeholder="••••••••">
        </div>

        <button class="btn btn-primary btn-block" type="submit">เข้าสู่ระบบ</button>
      </form>
    </div>

    <div class="auth-foot demo-box">
      <strong>บัญชีทดลอง</strong><br>
      <?php if ($role === 'teacher'): ?>
        ผู้ดูแล: <code>admin</code> / <code>admin123</code><br>
        ครูผู้สอน: <code>teacher1</code> หรือ <code>teacher2</code> / <code>teacher123</code>
      <?php else: ?>
        รหัสนักเรียน: <code>65001</code> ถึง <code>65010</code> / รหัสผ่าน <code>123456</code>
      <?php endif; ?>
    </div>

    <p class="auth-legal">
      การเข้าใช้ระบบถือว่าคุณได้อ่าน
      <a href="<?= e(url('privacy.php')) ?>">นโยบายความเป็นส่วนตัว</a> แล้ว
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
