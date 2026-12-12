<?php
/**
 * ผู้ดูแลระบบ — จัดการผู้ใช้ (ครู / ผู้ดูแล)
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me = require_teacher();
if (!is_admin()) {
    http_response_code(403);
    exit('เฉพาะผู้ดูแลระบบเท่านั้น');
}

$action = input('action', 'GET') ?: 'list';
$id     = (int)(input('id', 'GET') ?? 0);

if (is_post()) {
    csrf_verify();
    $form = input('form');

    if ($form === 'save') {
        $uid      = (int)input('id');
        $username = (string)input('username');
        $fullName = (string)input('full_name');
        $role     = input('role') === 'admin' ? 'admin' : 'teacher';
        $email    = ((string)input('email')) ?: null;
        $active   = input('is_active') ? 1 : 0;
        $password = (string)input('password');

        if ($username === '' || $fullName === '') {
            flash('danger', 'กรุณากรอกชื่อผู้ใช้และชื่อ-สกุล');
            redirect('teacher/users.php?action=form' . ($uid ? '&id=' . $uid : ''));
        }

        // กันผู้ดูแลระบบล็อกตัวเองออกจากระบบ (ปิดบัญชีตัวเอง หรือลดสิทธิ์ตัวเอง)
        if ($uid > 0 && $uid === (int)$me['id']) {
            if ($active !== 1 || $role !== 'admin') {
                flash('danger', 'ไม่สามารถปิดบัญชีหรือลดสิทธิ์ของบัญชีที่กำลังใช้งานอยู่ได้ '
                              . 'กรุณาให้ผู้ดูแลระบบคนอื่นเป็นผู้ดำเนินการ');
                redirect('teacher/users.php?action=form&id=' . $uid);
            }
        }

        // ถ้าตั้งรหัสผ่านใหม่ ต้องยาวพอ
        if ($password !== '' && mb_strlen($password) < MIN_PASSWORD_LENGTH) {
            flash('danger', 'รหัสผ่านต้องมีอย่างน้อย ' . MIN_PASSWORD_LENGTH . ' ตัวอักษร');
            redirect('teacher/users.php?action=form' . ($uid ? '&id=' . $uid : ''));
        }

        try {
            if ($uid > 0) {
                $st = db()->prepare(
                    'UPDATE users SET username=?, full_name=?, email=?, role=?, is_active=? WHERE id=?'
                );
                $st->execute([$username, $fullName, $email, $role, $active, $uid]);
                if ($password !== '') {
                    $up = db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
                    $up->execute([password_hash($password, PASSWORD_DEFAULT), $uid]);
                }
                flash('success', 'แก้ไขผู้ใช้เรียบร้อยแล้ว');
            } else {
                if (mb_strlen($password) < MIN_PASSWORD_LENGTH) {
                    flash('danger', 'กรุณากำหนดรหัสผ่านอย่างน้อย ' . MIN_PASSWORD_LENGTH . ' ตัวอักษร');
                    redirect('teacher/users.php?action=form');
                }
                $st = db()->prepare(
                    'INSERT INTO users (username, full_name, email, role, is_active, password_hash)
                     VALUES (?,?,?,?,?,?)'
                );
                $st->execute([$username, $fullName, $email, $role, $active,
                              password_hash($password, PASSWORD_DEFAULT)]);
                flash('success', 'เพิ่มผู้ใช้เรียบร้อยแล้ว');
            }
        } catch (PDOException $ex) {
            flash('danger', $ex->getCode() === '23000'
                ? 'มีชื่อผู้ใช้นี้อยู่แล้ว'
                : 'บันทึกไม่สำเร็จ: ' . $ex->getMessage());
            redirect('teacher/users.php?action=form' . ($uid ? '&id=' . $uid : ''));
        }
        redirect('teacher/users.php');
    }

    if ($form === 'delete') {
        $uid = (int)input('id');
        if ($uid === (int)$me['id']) {
            flash('danger', 'ไม่สามารถลบบัญชีที่กำลังใช้งานอยู่ได้');
        } else {
            db()->prepare('DELETE FROM users WHERE id = ?')->execute([$uid]);
            flash('success', 'ลบผู้ใช้เรียบร้อยแล้ว (รายวิชาที่เคยดูแลจะไม่มีครูผู้สอน)');
        }
        redirect('teacher/users.php');
    }
}

$user = null;
if ($id > 0) {
    $st = db()->prepare('SELECT * FROM users WHERE id = ?');
    $st->execute([$id]);
    $user = $st->fetch() ?: null;
}

$pageTitle    = 'ผู้ใช้ระบบ';
$pageSubtitle = 'จัดการบัญชีครูผู้สอนและผู้ดูแลระบบ';
$activeNav    = 'users';
$pageActions  = $action === 'list'
    ? '<a class="btn btn-primary" href="' . e(url('teacher/users.php?action=form')) . '">+ เพิ่มผู้ใช้</a>'
    : '<a class="btn btn-light" href="' . e(url('teacher/users.php')) . '">← กลับรายการ</a>';
require __DIR__ . '/../includes/header.php';

if ($action === 'form'):
?>
<div class="card" style="max-width:640px">
  <div class="card-head"><h2><?= $user ? 'แก้ไขผู้ใช้' : 'เพิ่มผู้ใช้ใหม่' ?></h2></div>
  <div class="card-body">
    <form method="post" autocomplete="off">
      <?= csrf_field() ?>
      <input type="hidden" name="form" value="save">
      <input type="hidden" name="id" value="<?= (int)($user['id'] ?? 0) ?>">

      <div class="form-row">
        <div class="field">
          <label for="username">ชื่อผู้ใช้ *</label>
          <input class="input" id="username" name="username" required value="<?= e($user['username'] ?? '') ?>">
        </div>
        <div class="field">
          <label for="role">บทบาท</label>
          <select class="input" id="role" name="role">
            <option value="teacher"<?= selected('teacher', $user['role'] ?? 'teacher') ?>>ครูผู้สอน</option>
            <option value="admin"<?= selected('admin', $user['role'] ?? '') ?>>ผู้ดูแลระบบ</option>
          </select>
        </div>
      </div>

      <div class="field">
        <label for="full_name">ชื่อ - สกุล *</label>
        <input class="input" id="full_name" name="full_name" required value="<?= e($user['full_name'] ?? '') ?>">
      </div>

      <div class="field">
        <label for="email">อีเมล</label>
        <input class="input" id="email" name="email" type="email" value="<?= e($user['email'] ?? '') ?>">
      </div>

      <div class="field">
        <label for="password">รหัสผ่าน<?= $user ? ' (เว้นว่างหากไม่เปลี่ยน)' : ' *' ?></label>
        <input class="input" id="password" name="password" type="password" <?= $user ? '' : 'required minlength="6"' ?>>
      </div>

      <div class="field">
        <label><input type="checkbox" name="is_active" value="1"<?= checked((int)($user['is_active'] ?? 1) === 1) ?>> เปิดใช้งานบัญชีนี้</label>
      </div>

      <div class="btn-group">
        <button class="btn btn-primary" type="submit">บันทึก</button>
        <a class="btn btn-light" href="<?= e(url('teacher/users.php')) ?>">ยกเลิก</a>
      </div>
    </form>
  </div>
</div>

<?php else:
    $rows = db()->query(
        "SELECT u.*, (SELECT COUNT(*) FROM subjects s WHERE s.teacher_id = u.id) AS n_subjects
         FROM users u ORDER BY u.role, u.full_name"
    )->fetchAll();
?>
<div class="card">
  <div class="card-head"><h2>ผู้ใช้ทั้งหมด<span class="sub"><?= count($rows) ?> บัญชี</span></h2></div>
  <div class="card-body tight">
    <div class="table-wrap">
      <table class="tbl">
        <thead><tr>
          <th>ชื่อผู้ใช้</th><th>ชื่อ - สกุล</th><th>อีเมล</th>
          <th class="t-center">บทบาท</th><th class="t-center">รายวิชา</th>
          <th class="t-center">สถานะ</th><th class="t-nowrap">เข้าใช้ล่าสุด</th><th class="col-act"></th>
        </tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
          <tr>
            <td class="t-strong"><?= e($r['username']) ?></td>
            <td><?= e($r['full_name']) ?></td>
            <td class="t-small t-muted"><?= e($r['email'] ?: '-') ?></td>
            <td class="t-center">
              <?= $r['role'] === 'admin'
                    ? '<span class="badge badge-primary">ผู้ดูแล</span>'
                    : '<span class="badge badge-muted">ครูผู้สอน</span>' ?>
            </td>
            <td class="t-center"><?= (int)$r['n_subjects'] ?></td>
            <td class="t-center">
              <?= (int)$r['is_active'] === 1
                    ? '<span class="badge badge-success">ใช้งาน</span>'
                    : '<span class="badge badge-muted">ระงับ</span>' ?>
            </td>
            <td class="t-small t-muted t-nowrap"><?= e(thai_date($r['last_login_at'], false)) ?></td>
            <td class="t-right t-nowrap col-act">
              <div class="btn-group" style="justify-content:flex-end">
                <a class="btn btn-sm btn-light" href="<?= e(url('teacher/users.php?action=form&id=' . (int)$r['id'])) ?>">แก้ไข</a>
                <?php if ((int)$r['id'] !== (int)$me['id']): ?>
                <form method="post" style="display:inline" data-confirm="ยืนยันการลบผู้ใช้นี้?">
                  <?= csrf_field() ?>
                  <input type="hidden" name="form" value="delete">
                  <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                  <button class="btn btn-sm btn-danger" type="submit">ลบ</button>
                </form>
                <?php endif; ?>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
