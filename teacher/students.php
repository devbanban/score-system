<?php
/**
 * ครู — ข้อมูลนักเรียน
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me    = require_teacher();
$admin = is_admin();

$action = input('action', 'GET') ?: 'list';
$id     = (int)(input('id', 'GET') ?? 0);

/* ------------------------------------------------ บันทึก */
if (is_post()) {
    csrf_verify();
    $form = input('form');

    if ($form === 'save') {
        $sid  = (int)input('id');
        if ($sid === 0 && !$admin) {          // เพิ่มนักเรียนใหม่ = งานทะเบียน
            flash('danger', 'การเพิ่มนักเรียนใหม่เป็นสิทธิ์ของผู้ดูแลระบบ');
            redirect('teacher/students.php');
        }
        if ($sid > 0 && !can_view_student($sid)) {
            flash('danger', 'คุณแก้ไขได้เฉพาะนักเรียนในรายวิชาที่คุณสอน');
            redirect('teacher/students.php');
        }
        $code = (string)input('student_code');
        $fn   = (string)input('first_name');
        $ln   = (string)input('last_name');

        if ($code === '' || $fn === '' || $ln === '') {
            flash('danger', 'กรุณากรอกรหัสนักเรียน ชื่อ และนามสกุล');
            redirect('teacher/students.php?action=form' . ($sid ? '&id=' . $sid : ''));
        }

        $data = [
            $code, (string)input('prefix'), $fn, $ln,
            (string)input('class_level'), (string)input('room'),
            ((int)input('number_in_room')) ?: null,
            ((string)input('email')) ?: null,
            ((string)input('phone')) ?: null,
            input('is_active') ? 1 : 0,
        ];

        try {
            if ($sid > 0) {
                $st = db()->prepare(
                    "UPDATE students SET student_code=?, prefix=?, first_name=?, last_name=?,
                            class_level=?, room=?, number_in_room=?, email=?, phone=?, is_active=?
                     WHERE id=?"
                );
                $st->execute([...$data, $sid]);
                flash('success', 'แก้ไขข้อมูลนักเรียนเรียบร้อยแล้ว');
            } else {
                $password = (string)input('password');
                if ($password === '') $password = $code;   // ค่าเริ่มต้น = รหัสนักเรียน
                $st = db()->prepare(
                    "INSERT INTO students (student_code, prefix, first_name, last_name,
                            class_level, room, number_in_room, email, phone, is_active,
                            password_hash, must_change_password)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,1)"
                );
                $st->execute([...$data, password_hash($password, PASSWORD_DEFAULT)]);
                flash('success', 'เพิ่มนักเรียนเรียบร้อยแล้ว (รหัสผ่านเริ่มต้น: ' . $password . ')');
            }
        } catch (PDOException $ex) {
            flash('danger', $ex->getCode() === '23000'
                ? 'มีรหัสนักเรียนนี้อยู่ในระบบแล้ว'
                : 'บันทึกไม่สำเร็จ: ' . $ex->getMessage());
            redirect('teacher/students.php?action=form' . ($sid ? '&id=' . $sid : ''));
        }
        redirect('teacher/students.php');
    }

    if ($form === 'reset') {
        if (!$admin) {                        // รีเซ็ตรหัสผ่าน = งานทะเบียน
            flash('danger', 'การรีเซ็ตรหัสผ่านนักเรียนเป็นสิทธิ์ของผู้ดูแลระบบ');
            redirect('teacher/students.php');
        }
        $sid = (int)input('id');
        $st  = db()->prepare('SELECT student_code FROM students WHERE id = ?');
        $st->execute([$sid]);
        $code = (string)$st->fetchColumn();
        if ($code !== '') {
            $up = db()->prepare(
                'UPDATE students SET password_hash = ?, must_change_password = 1 WHERE id = ?'
            );
            $up->execute([password_hash($code, PASSWORD_DEFAULT), $sid]);
            flash('success', 'รีเซ็ตรหัสผ่านของ ' . $code . ' เป็นรหัสนักเรียนเรียบร้อยแล้ว');
        }
        redirect('teacher/students.php');
    }

    if ($form === 'delete') {
        if (!$admin) {
            flash('danger', 'เฉพาะผู้ดูแลระบบเท่านั้นที่ลบข้อมูลนักเรียนได้');
            redirect('teacher/students.php');
        }
        $sid = (int)input('id');
        db()->prepare('DELETE FROM students WHERE id = ?')->execute([$sid]);
        flash('success', 'ลบข้อมูลนักเรียนเรียบร้อยแล้ว');
        redirect('teacher/students.php');
    }
}

/* ------------------------------------------------ แสดงผล */
$student = null;
if ($id > 0) {
    if (!can_view_student($id)) {
        flash('danger', 'คุณดูได้เฉพาะนักเรียนในรายวิชาที่คุณสอน');
        redirect('teacher/students.php');
    }
    $st = db()->prepare('SELECT * FROM students WHERE id = ?');
    $st->execute([$id]);
    $student = $st->fetch() ?: null;
}
if ($action === 'form' && $id === 0 && !$admin) {
    flash('danger', 'การเพิ่มนักเรียนใหม่เป็นสิทธิ์ของผู้ดูแลระบบ');
    redirect('teacher/students.php');
}

$activeNav    = 'students';
$pageTitle    = $admin ? 'ทะเบียนนักเรียน' : 'นักเรียนของฉัน';
$pageSubtitle = $admin
    ? 'เพิ่ม แก้ไข นำเข้า และรีเซ็ตรหัสผ่านของนักเรียนทั้งโรงเรียน'
    : 'นักเรียนที่ลงทะเบียนเรียนในรายวิชาที่คุณสอน';
$pageActions  = $action !== 'list'
    ? '<a class="btn btn-light" href="' . e(url('teacher/students.php')) . '">← กลับรายการ</a>'
    : ($admin
        ? '<a class="btn btn-light" href="' . e(url('teacher/import.php')) . '">' . icon('upload') . ' นำเข้า CSV</a>'
          . '<a class="btn btn-light" href="' . e(url('teacher/export.php?type=students')) . '">ส่งออก CSV</a>'
          . '<a class="btn btn-primary" href="' . e(url('teacher/students.php?action=form')) . '">+ เพิ่มนักเรียน</a>'
        : '');
require __DIR__ . '/../includes/header.php';

/* ================================================ ฟอร์ม */
if ($action === 'form'):
?>
<div class="card" style="max-width:820px">
  <div class="card-head"><h2><?= $student ? 'แก้ไขข้อมูลนักเรียน' : 'เพิ่มนักเรียนใหม่' ?></h2></div>
  <div class="card-body">
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="form" value="save">
      <input type="hidden" name="id" value="<?= (int)($student['id'] ?? 0) ?>">

      <div class="form-row">
        <div class="field">
          <label for="student_code">รหัสนักเรียน *</label>
          <input class="input" id="student_code" name="student_code" required
                 value="<?= e($student['student_code'] ?? '') ?>" placeholder="เช่น 65001">
          <div class="hint">ใช้เป็นชื่อผู้ใช้สำหรับเข้าสู่ระบบ</div>
        </div>
        <div class="field">
          <label for="prefix">คำนำหน้า</label>
          <select class="input" id="prefix" name="prefix">
            <?php foreach (['', 'เด็กชาย', 'เด็กหญิง', 'นาย', 'นางสาว'] as $p): ?>
              <option value="<?= e($p) ?>"<?= selected($p, $student['prefix'] ?? '') ?>><?= e($p ?: '— ไม่ระบุ —') ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>

      <div class="form-row">
        <div class="field">
          <label for="first_name">ชื่อ *</label>
          <input class="input" id="first_name" name="first_name" required value="<?= e($student['first_name'] ?? '') ?>">
        </div>
        <div class="field">
          <label for="last_name">นามสกุล *</label>
          <input class="input" id="last_name" name="last_name" required value="<?= e($student['last_name'] ?? '') ?>">
        </div>
      </div>

      <div class="form-row">
        <div class="field">
          <label for="class_level">ระดับชั้น</label>
          <input class="input" id="class_level" name="class_level" value="<?= e($student['class_level'] ?? '') ?>" placeholder="เช่น ม.4">
        </div>
        <div class="field">
          <label for="room">ห้อง</label>
          <input class="input" id="room" name="room" value="<?= e($student['room'] ?? '') ?>" placeholder="เช่น 1">
        </div>
        <div class="field">
          <label for="number_in_room">เลขที่</label>
          <input class="input" id="number_in_room" name="number_in_room" type="number" min="1"
                 value="<?= e((string)($student['number_in_room'] ?? '')) ?>">
        </div>
      </div>

      <div class="form-row">
        <div class="field">
          <label for="email">อีเมล</label>
          <input class="input" id="email" name="email" type="email" value="<?= e($student['email'] ?? '') ?>">
        </div>
        <div class="field">
          <label for="phone">เบอร์โทรศัพท์</label>
          <input class="input" id="phone" name="phone" value="<?= e($student['phone'] ?? '') ?>">
        </div>
      </div>

      <?php if (!$student): ?>
      <div class="field">
        <label for="password">รหัสผ่านเริ่มต้น</label>
        <input class="input" id="password" name="password" placeholder="เว้นว่างเพื่อใช้รหัสนักเรียนเป็นรหัสผ่าน">
        <div class="hint">นักเรียนจะถูกขอให้เปลี่ยนรหัสผ่านเมื่อเข้าใช้งานครั้งแรก</div>
      </div>
      <?php endif; ?>

      <div class="field">
        <label><input type="checkbox" name="is_active" value="1"<?= checked((int)($student['is_active'] ?? 1) === 1) ?>> เปิดใช้งานบัญชีนี้</label>
      </div>

      <div class="btn-group">
        <button class="btn btn-primary" type="submit">บันทึก</button>
        <a class="btn btn-light" href="<?= e(url('teacher/students.php')) ?>">ยกเลิก</a>
      </div>
    </form>
  </div>
</div>

<?php
/* ================================================ รายการ */
else:
    $classSel = (string)(input('class', 'GET') ?? '');
    $keyword  = (string)(input('q', 'GET') ?? '');

    // เงื่อนไขกรอง (ใช้ร่วมกันระหว่างคำสั่งนับจำนวนและคำสั่งดึงข้อมูล)
    $where = [];
    $params = [];
    if ($classSel !== '') {
        $where[]  = "CONCAT(COALESCE(st.class_level,''), '/', COALESCE(st.room,'')) = ?";
        $params[] = $classSel;
    }
    if ($keyword !== '') {
        $where[]  = "(st.student_code LIKE ? OR CONCAT(st.first_name,' ',st.last_name) LIKE ?)";
        $params[] = '%' . $keyword . '%';
        $params[] = '%' . $keyword . '%';
    }
    // ครูเห็นเฉพาะนักเรียนที่ลงทะเบียนในรายวิชาของตน (ผู้ดูแลเห็นทั้งทะเบียน)
    [$scopeSql, $scopeParams] = student_scope_sql('st');
    if ($scopeSql !== '') {
        $where[] = $scopeSql;
        $params  = array_merge($params, $scopeParams);
    }
    $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

    // นับจำนวนทั้งหมดก่อน แล้วดึงเฉพาะหน้าที่กำลังดู
    // (ถ้าดึงทั้งหมดมาแสดงพร้อมกัน เมื่อมีนักเรียนหลักหมื่นคน หน้าเว็บจะใหญ่เป็นสิบ MB)
    $cnt = db()->prepare("SELECT COUNT(*) FROM students st" . $whereSql);
    $cnt->execute($params);
    $pg = paginate((int)$cnt->fetchColumn(), 50);

    $sql = "SELECT st.*,
                   (SELECT COUNT(*) FROM enrollments en WHERE en.student_id = st.id) AS n_subjects,
                   (SELECT COUNT(*) FROM scores sc WHERE sc.student_id = st.id
                        AND sc.status IN ('pending','not_submitted'))                 AS n_out
            FROM students st" . $whereSql
         . " ORDER BY st.class_level, st.room, st.number_in_room IS NULL, st.number_in_room, st.student_code"
         . " LIMIT {$pg['per']} OFFSET {$pg['offset']}";
    $st = db()->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll();

    [$cScope, $cParams] = student_scope_sql('st');
    $cls = db()->prepare(
        "SELECT DISTINCT CONCAT(COALESCE(st.class_level,''),'/',COALESCE(st.room,'')) AS c
         FROM students st" . ($cScope !== '' ? " WHERE $cScope" : '')
    );
    $cls->execute($cParams);
    $classes = $cls->fetchAll(PDO::FETCH_COLUMN);
    // เรียงแบบธรรมชาติ ไม่ใช่เรียงตามตัวอักษร
    // (ถ้าเรียงตามตัวอักษร ม.1/10 จะมาก่อน ม.1/2 หาห้องยากมากเมื่อมีหลายร้อยห้อง)
    sort($classes, SORT_NATURAL);
?>
<div class="card">
  <div class="card-head">
    <h2>รายชื่อนักเรียน<span class="sub"><?= number_format($pg['total']) ?> คน</span></h2>
    <form method="get" class="filters">
      <select class="input" name="class" data-auto-submit style="max-width:170px">
        <option value="">— ทุกชั้น/ห้อง —</option>
        <?php foreach ($classes as $c): ?>
          <option value="<?= e($c) ?>"<?= selected($c, $classSel) ?>><?= e($c) ?></option>
        <?php endforeach; ?>
      </select>
      <input class="input" style="max-width:210px" name="q" value="<?= e($keyword) ?>"
             placeholder="ค้นหารหัส / ชื่อ...">
      <button class="btn btn-light" type="submit">ค้นหา</button>
      <?php if ($keyword !== '' || $classSel !== ''): ?>
        <a class="btn btn-ghost" href="<?= e(url('teacher/students.php')) ?>">ล้าง</a>
      <?php endif; ?>
    </form>
  </div>
  <div class="card-body tight">
    <?php if (!$rows): ?>
      <?php if ($keyword !== '' || $classSel !== ''): ?>
        <div class="empty">
          <strong>ไม่พบนักเรียนตามเงื่อนไขที่กรอง</strong>
          <?= $keyword !== '' ? 'คำค้น “' . e($keyword) . '”' : '' ?>
          <?= $classSel !== '' ? ($keyword !== '' ? ' · ' : '') . 'ชั้น/ห้อง ' . e($classSel) : '' ?>
          <div style="margin-top:14px">
            <a class="btn btn-light" href="<?= e(url('teacher/students.php')) ?>">ล้างตัวกรอง</a>
          </div>
        </div>
      <?php else: ?>
        <div class="empty"><strong>ยังไม่มีข้อมูลนักเรียน</strong>เพิ่มทีละคน หรือใช้เมนู “นำเข้า CSV”</div>
      <?php endif; ?>
    <?php else: ?>
    <div class="table-wrap">
      <table class="tbl" id="stuTable">
        <thead><tr>
          <th>รหัส</th><th>ชื่อ - สกุล</th><th class="t-center">ชั้น/ห้อง</th>
          <th class="t-center">เลขที่</th><th class="t-center">วิชาที่ลง</th>
          <?php if (!$admin): ?><th class="t-center">งานค้าง</th><?php endif; ?>
          <th class="t-center">สถานะ</th><th class="col-act"></th>
        </tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
          <tr>
            <td class="t-nowrap t-strong"><?= e($r['student_code']) ?></td>
            <td><?= e(student_name($r)) ?>
              <?php if ((int)$r['must_change_password'] === 1): ?>
                <span class="badge badge-warning">ต้องเปลี่ยนรหัสผ่าน</span>
              <?php endif; ?>
            </td>
            <td class="t-center t-small"><?= e(($r['class_level'] ?? '-') . '/' . ($r['room'] ?? '-')) ?></td>
            <td class="t-center t-small"><?= e((string)($r['number_in_room'] ?? '-')) ?></td>
            <td class="t-center"><span class="badge badge-muted"><?= (int)$r['n_subjects'] ?></span></td>
            <?php if (!$admin): ?>
            <td class="t-center">
              <?= (int)$r['n_out'] > 0
                    ? '<span class="badge badge-danger">' . (int)$r['n_out'] . '</span>'
                    : '<span class="badge badge-success">0</span>' ?>
            </td>
            <?php endif; ?>
            <td class="t-center">
              <?= (int)$r['is_active'] === 1
                    ? '<span class="badge badge-success">ใช้งาน</span>'
                    : '<span class="badge badge-muted">ระงับ</span>' ?>
            </td>
            <td class="t-right t-nowrap col-act">
              <div class="btn-group" style="justify-content:flex-end">
                <?php if (!$admin): ?>
                  <a class="btn btn-sm btn-light" href="<?= e(url('teacher/reports.php?student=' . (int)$r['id'])) ?>">คะแนน</a>
                <?php endif; ?>
                <a class="btn btn-sm btn-light" href="<?= e(url('teacher/students.php?action=form&id=' . (int)$r['id'])) ?>">แก้ไข</a>
                <?php if ($admin): ?>
                <form method="post" style="display:inline" data-confirm="รีเซ็ตรหัสผ่านเป็นรหัสนักเรียน?">
                  <?= csrf_field() ?>
                  <input type="hidden" name="form" value="reset">
                  <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                  <button class="btn btn-sm btn-light" type="submit">รีเซ็ตรหัส</button>
                </form>
                <form method="post" style="display:inline" data-confirm="ยืนยันการลบนักเรียนคนนี้? คะแนนทั้งหมดจะถูกลบด้วย">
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
    <?= pager_html($pg) ?>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
