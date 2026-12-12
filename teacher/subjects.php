<?php
/**
 * ครู — จัดการรายวิชา
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me    = require_teacher();
$admin = is_admin();

$action = input('action', 'GET') ?: 'list';
$id     = (int)(input('id', 'GET') ?? 0);

/* ------------------------------------------------ ตัวช่วยเล็ก ๆ */
function db_val(string $sql, array $p = [])
{
    $st = db()->prepare($sql);
    $st->execute($p);
    return $st->fetchColumn();
}
function db_col(string $sql, array $p = []): array
{
    $st = db()->prepare($sql);
    $st->execute($p);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * ตัวกรองของหน้าลงทะเบียนนักเรียน
 * อ่านจาก POST เมื่อกำลังบันทึก และจาก GET เมื่อกำลังแสดงผล
 * เพื่อให้ปุ่ม "เลือกทั้งหมดตามตัวกรอง" ใช้เงื่อนไขเดียวกับที่ตาเห็น
 */
function enroll_filter(): array
{
    $src = is_post() ? 'POST' : 'GET';
    return [
        'cls'  => (string)(input('cls', $src) ?? ''),
        'q'    => (string)(input('q', $src) ?? ''),
        'only' => (string)(input('only', $src) ?? '') === '1',
    ];
}

/** แปลงตัวกรองเป็นเงื่อนไข SQL (ใช้กับตาราง students ที่ตั้งชื่อย่อว่า st) */
function enroll_filter_sql(int $subjectId = 0): array
{
    $f = enroll_filter();
    $w = [];
    $p = [];
    if ($f['cls'] !== '') {
        $w[] = "CONCAT(COALESCE(st.class_level,''),'/',COALESCE(st.room,'')) = ?";
        $p[] = $f['cls'];
    }
    if ($f['q'] !== '') {
        $w[] = "(st.student_code LIKE ? OR CONCAT(st.first_name,' ',st.last_name) LIKE ?)";
        $p[] = '%' . $f['q'] . '%';
        $p[] = '%' . $f['q'] . '%';
    }
    if ($f['only'] && $subjectId > 0) {
        $w[] = "EXISTS (SELECT 1 FROM enrollments en WHERE en.student_id = st.id AND en.subject_id = ?)";
        $p[] = $subjectId;
    }
    return [implode(' AND ', $w), $p];
}

/** ต่อท้าย URL เพื่อคงตัวกรองไว้หลังบันทึก */
function enroll_filter_qs(): string
{
    $f = enroll_filter();
    $q = array_filter([
        'cls'  => $f['cls'],
        'q'    => $f['q'],
        'only' => $f['only'] ? '1' : '',
    ], static fn($v) => $v !== '');
    return $q ? '&' . http_build_query($q) : '';
}

/* ------------------------------------------------ บันทึก */
if (is_post()) {
    csrf_verify();
    $form = input('form');

    if ($form === 'save') {
        $sid   = (int)input('id');
        $data = [
            'subject_code'  => (string)input('subject_code'),
            'subject_name'  => (string)input('subject_name'),
            'class_level'   => (string)input('class_level'),
            'room'          => (string)input('room'),
            'academic_year' => (string)input('academic_year'),
            'term'          => (int)input('term'),
            'teacher_id'    => $admin ? (((int)input('teacher_id')) ?: null) : (int)$me['id'],
            'is_active'     => input('is_active') ? 1 : 0,
        ];

        if ($data['subject_code'] === '' || $data['subject_name'] === '') {
            flash('danger', 'กรุณากรอกรหัสวิชาและชื่อวิชา');
            redirect('teacher/subjects.php?action=form' . ($sid ? '&id=' . $sid : ''));
        }

        try {
            if ($sid > 0) {
                $sub = get_subject($sid);
                if (!$sub) redirect('teacher/subjects.php');
                guard_subject($sub);
                $st = db()->prepare(
                    "UPDATE subjects SET subject_code=?, subject_name=?, class_level=?, room=?,
                            academic_year=?, term=?, teacher_id=?, is_active=? WHERE id=?"
                );
                $st->execute([...array_values($data), $sid]);
                flash('success', 'แก้ไขรายวิชาเรียบร้อยแล้ว');
            } else {
                $st = db()->prepare(
                    "INSERT INTO subjects (subject_code, subject_name, class_level, room,
                            academic_year, term, teacher_id, is_active)
                     VALUES (?,?,?,?,?,?,?,?)"
                );
                $st->execute(array_values($data));
                $sid = (int)db()->lastInsertId();
                if ($admin) {
                    flash('success', 'เพิ่มรายวิชาเรียบร้อยแล้ว ขั้นต่อไปคือลงทะเบียนนักเรียน');
                    redirect('teacher/subjects.php?action=enroll&id=' . $sid);
                }
                flash('success', 'เพิ่มรายวิชาเรียบร้อยแล้ว — แจ้งผู้ดูแลระบบเพื่อลงทะเบียนนักเรียนเข้าเรียน');
            }
        } catch (PDOException $ex) {
            flash('danger', $ex->getCode() === '23000'
                ? 'มีรายวิชารหัสนี้ (ปี/ภาคเรียน/ห้อง เดียวกัน) อยู่แล้ว'
                : 'บันทึกไม่สำเร็จ: ' . $ex->getMessage());
            redirect('teacher/subjects.php?action=form' . ($sid ? '&id=' . $sid : ''));
        }
        redirect('teacher/subjects.php');
    }

    if ($form === 'delete') {
        $sid = (int)input('id');
        $sub = get_subject($sid);
        if ($sub) {
            guard_subject($sub);
            $st = db()->prepare('DELETE FROM subjects WHERE id = ?');
            $st->execute([$sid]);
            flash('success', 'ลบรายวิชาเรียบร้อยแล้ว');
        }
        redirect('teacher/subjects.php');
    }

    if ($form === 'enroll') {
        if (!$admin) {   // การลงทะเบียนเรียนเป็นงานทะเบียน — ผู้ดูแลระบบเท่านั้น
            flash('danger', 'การลงทะเบียนนักเรียนเข้ารายวิชาเป็นสิทธิ์ของผู้ดูแลระบบ');
            redirect('teacher/subjects.php');
        }
        $sid = (int)input('id');
        $sub = get_subject($sid);
        if (!$sub) redirect('teacher/subjects.php');
        guard_subject($sub);

        // หน้าลงทะเบียนแบ่งหน้าแล้ว จึงต้องแก้เฉพาะนักเรียนที่อยู่ในหน้าที่กำลังบันทึก
        // (page_ids) เท่านั้น มิฉะนั้นการกดบันทึกในหน้า 2 จะถอนนักเรียนในหน้า 1 ทิ้งทั้งหมด
        $bulk    = (string)input('bulk');
        $pageIds = array_values(array_unique(array_map('intval', (array)($_POST['page_ids'] ?? []))));
        $checked = array_map('intval', (array)($_POST['student_ids'] ?? []));
        $checked = array_values(array_intersect($checked, $pageIds));   // เชื่อเฉพาะ id ที่อยู่ในหน้านี้จริง
        $remove  = array_values(array_diff($pageIds, $checked));

        // ปุ่มลัด: เลือกทั้งหมดตามตัวกรอง / ล้างการลงทะเบียนทั้งวิชา
        if ($bulk === 'add_filtered') {
            [$fw, $fp] = enroll_filter_sql($sid);
            $checked = array_map('intval', db_col(
                "SELECT st.id FROM students st WHERE st.is_active = 1" . ($fw ? " AND $fw" : ''), $fp
            ));
            $remove = [];
        } elseif ($bulk === 'clear') {
            $checked = [];
            $remove  = array_map('intval', db_col(
                'SELECT student_id FROM enrollments WHERE subject_id = ?', [$sid]
            ));
        }

        db()->beginTransaction();
        try {
            $added = 0;
            if ($remove) {
                foreach (array_chunk($remove, 500) as $chunk) {
                    $in = implode(',', array_fill(0, count($chunk), '?'));
                    $st = db()->prepare("DELETE FROM enrollments WHERE subject_id = ? AND student_id IN ($in)");
                    $st->execute(array_merge([$sid], $chunk));
                }
            }
            if ($checked) {
                $ins = db()->prepare('INSERT IGNORE INTO enrollments (subject_id, student_id) VALUES (?,?)');
                foreach ($checked as $studentId) {
                    $ins->execute([$sid, $studentId]);
                    $added += $ins->rowCount();
                }
            }
            db()->commit();
            sync_scores_for_subject($sid);
            // ลบคะแนนของนักเรียนที่ถูกถอนออก ไม่ให้ค้างเป็นข้อมูลกำพร้าในรายงาน
            $removed = remove_scores_of_unenrolled($sid);
            cache_forget('admin_overview');   // ตัวเลขสรุปหน้าภาพรวมเปลี่ยนแล้ว
            $total   = (int)db_val('SELECT COUNT(*) FROM enrollments WHERE subject_id = ?', [$sid]);
            flash('success', 'บันทึกแล้ว — เพิ่ม ' . $added . ' คน, ถอน ' . count($remove) . ' คน'
                . ' (ตอนนี้วิชานี้มีนักเรียน ' . number_format($total) . ' คน)'
                . ($removed > 0 ? ' · ลบคะแนนของนักเรียนที่ถอนออก ' . $removed . ' รายการ' : ''));
        } catch (Throwable $ex) {
            db()->rollBack();
            flash('danger', 'บันทึกไม่สำเร็จ: ' . $ex->getMessage());
        }
        redirect('teacher/subjects.php?action=enroll&id=' . $sid . enroll_filter_qs());
    }
}

/* ------------------------------------------------ ข้อมูลสำหรับแสดง */
$subject = null;
if ($id > 0) {
    $subject = get_subject($id);
    if (!$subject) redirect('teacher/subjects.php');
    guard_subject($subject);
}

$teachers = $admin
    ? db()->query("SELECT id, full_name FROM users WHERE is_active = 1 ORDER BY full_name")->fetchAll()
    : [];

$pageTitle    = 'รายวิชา';
$pageSubtitle = 'เพิ่ม แก้ไข และลงทะเบียนนักเรียนเข้าเรียนแต่ละรายวิชา';
$activeNav    = 'subjects';
$pageActions  = $action === 'list'
    ? '<a class="btn btn-primary" href="' . e(url('teacher/subjects.php?action=form')) . '">+ เพิ่มรายวิชา</a>'
    : '<a class="btn btn-light" href="' . e(url('teacher/subjects.php')) . '">← กลับรายการ</a>';
require __DIR__ . '/../includes/header.php';

/* ================================================ ฟอร์ม */
if ($action === 'form'):
?>
<div class="card" style="max-width:760px">
  <div class="card-head"><h2><?= $subject ? 'แก้ไขรายวิชา' : 'เพิ่มรายวิชาใหม่' ?></h2></div>
  <div class="card-body">
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="form" value="save">
      <input type="hidden" name="id" value="<?= (int)($subject['id'] ?? 0) ?>">

      <div class="form-row">
        <div class="field">
          <label for="subject_code">รหัสวิชา *</label>
          <input class="input" id="subject_code" name="subject_code" required
                 value="<?= e($subject['subject_code'] ?? '') ?>" placeholder="เช่น ว31101">
        </div>
        <div class="field" style="grid-column:span 2">
          <label for="subject_name">ชื่อวิชา *</label>
          <input class="input" id="subject_name" name="subject_name" required
                 value="<?= e($subject['subject_name'] ?? '') ?>" placeholder="เช่น วิทยาการคำนวณ">
        </div>
      </div>

      <div class="form-row">
        <div class="field">
          <label for="class_level">ระดับชั้น</label>
          <input class="input" id="class_level" name="class_level"
                 value="<?= e($subject['class_level'] ?? '') ?>" placeholder="เช่น ม.4">
        </div>
        <div class="field">
          <label for="room">ห้อง</label>
          <input class="input" id="room" name="room" value="<?= e($subject['room'] ?? '') ?>" placeholder="เช่น 1">
        </div>
        <div class="field">
          <label for="academic_year">ปีการศึกษา</label>
          <input class="input" id="academic_year" name="academic_year"
                 value="<?= e($subject['academic_year'] ?? (string)(date('Y') + 543)) ?>">
        </div>
        <div class="field">
          <label for="term">ภาคเรียน</label>
          <select class="input" id="term" name="term">
            <?php foreach ([1, 2, 3] as $t): ?>
              <option value="<?= $t ?>"<?= selected($t, $subject['term'] ?? 1) ?>><?= $t ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>

      <?php if ($admin): ?>
      <div class="field">
        <label for="teacher_id">ครูผู้สอน</label>
        <select class="input" id="teacher_id" name="teacher_id">
          <option value="">— ยังไม่กำหนด —</option>
          <?php foreach ($teachers as $t): ?>
            <option value="<?= (int)$t['id'] ?>"<?= selected($t['id'], $subject['teacher_id'] ?? $me['id']) ?>>
              <?= e($t['full_name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <?php endif; ?>

      <div class="field">
        <label><input type="checkbox" name="is_active" value="1"<?= checked((int)($subject['is_active'] ?? 1) === 1) ?>> เปิดใช้งานรายวิชานี้</label>
      </div>

      <div class="btn-group">
        <button class="btn btn-primary" type="submit">บันทึก</button>
        <a class="btn btn-light" href="<?= e(url('teacher/subjects.php')) ?>">ยกเลิก</a>
      </div>
    </form>
  </div>
</div>

<?php
/* ================================================ ลงทะเบียนนักเรียน */
elseif ($action === 'enroll' && $subject && $admin):
    $sid = (int)$subject['id'];

    // ค่าเริ่มต้น: ถ้ายังไม่ได้กรองอะไรเลย ให้เล็งไปที่ชั้น/ห้องของรายวิชานี้ก่อน
    // (เป็นกรณีที่ใช้จริงเกือบทั้งหมด และทำให้ไม่ต้องดึงนักเรียนทั้งโรงเรียนมาแสดง)
    $subjClass = trim((string)($subject['class_level'] ?? '')) . '/' . trim((string)($subject['room'] ?? ''));
    if (!array_key_exists('cls', $_GET) && !array_key_exists('q', $_GET)
        && !array_key_exists('only', $_GET) && $subjClass !== '/') {
        $has = (int)db_val(
            "SELECT COUNT(*) FROM students st WHERE st.is_active = 1
             AND CONCAT(COALESCE(st.class_level,''),'/',COALESCE(st.room,'')) = ?", [$subjClass]
        );
        if ($has > 0) {
            $_GET['cls'] = $subjClass;      // ให้ตัวกรองทั้งหน้าเห็นค่าเดียวกัน
        }
    }

    $f = enroll_filter();
    [$fw, $fp] = enroll_filter_sql($sid);
    $whereSql  = ' WHERE st.is_active = 1' . ($fw ? " AND $fw" : '');

    $total      = (int)db_val("SELECT COUNT(*) FROM students st" . $whereSql, $fp);
    $pg         = paginate($total, 100);
    $enrolledN  = (int)db_val('SELECT COUNT(*) FROM enrollments WHERE subject_id = ?', [$sid]);

    // ดึงเฉพาะหน้าที่กำลังดู พร้อมบอกไปเลยว่าคนนี้ลงทะเบียนแล้วหรือยัง
    $st = db()->prepare(
        "SELECT st.id, st.student_code, st.prefix, st.first_name, st.last_name,
                st.class_level, st.room, st.number_in_room,
                EXISTS (SELECT 1 FROM enrollments en
                        WHERE en.student_id = st.id AND en.subject_id = ?) AS is_enrolled
         FROM students st" . $whereSql
       . " ORDER BY st.class_level, st.room, st.number_in_room IS NULL, st.number_in_room, st.student_code"
       . " LIMIT {$pg['per']} OFFSET {$pg['offset']}"
    );
    $st->execute(array_merge([$sid], $fp));
    $students = $st->fetchAll();

    $classes = db_col(
        "SELECT DISTINCT CONCAT(COALESCE(class_level,''),'/',COALESCE(room,'')) AS c
         FROM students WHERE is_active = 1"
    );
    // เรียงแบบธรรมชาติ (ไม่ให้ ม.1/10 มาก่อน ม.1/2)
    sort($classes, SORT_NATURAL);
?>
<div class="card">
  <div class="card-head">
    <h2>ลงทะเบียนนักเรียน — <?= e($subject['subject_name']) ?>
      <span class="sub"><?= e($subject['subject_code']) ?> · <?= e(($subject['class_level'] ?? '') . '/' . ($subject['room'] ?? '')) ?>
        · ลงทะเบียนแล้ว <strong><?= number_format($enrolledN) ?></strong> คน</span>
    </h2>
    <a class="btn btn-light" href="<?= e(url('teacher/subjects.php')) ?>">กลับ</a>
  </div>

  <div class="card-body tight">
    <form class="filters" method="get" action="<?= e(url('teacher/subjects.php')) ?>" style="padding:12px 16px">
      <input type="hidden" name="action" value="enroll">
      <input type="hidden" name="id" value="<?= $sid ?>">
      <select class="input" style="max-width:170px" name="cls" onchange="this.form.submit()">
        <option value="">— ทุกชั้น/ห้อง —</option>
        <?php foreach ($classes as $c): ?>
          <option value="<?= e($c) ?>"<?= $f['cls'] === $c ? ' selected' : '' ?>><?= e($c) ?></option>
        <?php endforeach; ?>
      </select>
      <input class="input" style="max-width:240px" type="search" name="q" value="<?= e($f['q']) ?>"
             placeholder="ค้นหารหัส / ชื่อนักเรียน">
      <label class="t-small" style="display:flex;align-items:center;gap:6px">
        <input type="checkbox" name="only" value="1" onchange="this.form.submit()"<?= checked($f['only']) ?>>
        เฉพาะที่ลงทะเบียนแล้ว
      </label>
      <button class="btn btn-primary btn-sm" type="submit">ค้นหา</button>
      <?php if ($f['cls'] !== '' || $f['q'] !== '' || $f['only']): ?>
        <a class="btn btn-light btn-sm" href="<?= e(url('teacher/subjects.php?action=enroll&id=' . $sid . '&cls=')) ?>">ล้างตัวกรอง</a>
      <?php endif; ?>
    </form>
  </div>

  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="form" value="enroll">
    <input type="hidden" name="id" value="<?= $sid ?>">
    <input type="hidden" name="cls" value="<?= e($f['cls']) ?>">
    <input type="hidden" name="q" value="<?= e($f['q']) ?>">
    <input type="hidden" name="only" value="<?= $f['only'] ? '1' : '' ?>">

    <div class="card-body tight">
      <?php if (!$students): ?>
        <p class="t-muted" style="padding:16px">ไม่พบนักเรียนตามเงื่อนไขนี้</p>
      <?php else: ?>
      <div class="table-wrap">
        <table class="tbl" id="enrollTable">
          <thead>
            <tr>
              <th style="width:52px" class="t-center">
                <input type="checkbox" title="เลือกทั้งหน้านี้"
                       onclick="document.querySelectorAll('#enrollTable tbody input[name=\'student_ids[]\']').forEach(c=>c.checked=this.checked)">
              </th>
              <th>รหัส</th><th>ชื่อ - สกุล</th><th class="t-center">ชั้น/ห้อง</th><th class="t-center">เลขที่</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($students as $s): ?>
            <tr>
              <td class="t-center">
                <input type="hidden" name="page_ids[]" value="<?= (int)$s['id'] ?>">
                <input type="checkbox" name="student_ids[]" value="<?= (int)$s['id'] ?>"
                       <?= checked((int)$s['is_enrolled'] === 1) ?>>
              </td>
              <td class="t-nowrap"><?= e($s['student_code']) ?></td>
              <td><?= e(student_name($s)) ?></td>
              <td class="t-center t-small"><?= e(($s['class_level'] ?? '-') . '/' . ($s['room'] ?? '-')) ?></td>
              <td class="t-center t-small"><?= e((string)($s['number_in_room'] ?? '-')) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?= pager_html($pg) ?>
      <?php endif; ?>
    </div>

    <div class="card-head" style="border-top:1px solid var(--border);border-bottom:0;flex-wrap:wrap;gap:8px">
      <button class="btn btn-primary" type="submit">บันทึกเฉพาะหน้านี้</button>
      <button class="btn btn-light" type="submit" name="bulk" value="add_filtered"
              onclick="return confirm('ลงทะเบียนนักเรียนทั้งหมด <?= number_format($total) ?> คน ที่ตรงตัวกรองนี้เข้าวิชานี้?')">
        เลือกทั้งหมดตามตัวกรอง (<?= number_format($total) ?> คน)
      </button>
      <button class="btn btn-light" type="submit" name="bulk" value="clear"
              onclick="return confirm('ถอนนักเรียนทั้งหมดออกจากวิชานี้ และลบคะแนนของพวกเขาในวิชานี้ด้วย?')">
        ถอนทั้งหมด
      </button>
      <span class="t-small t-muted">การกด “บันทึกเฉพาะหน้านี้” จะแก้เฉพาะนักเรียนที่แสดงอยู่ในหน้านี้ · การถอนนักเรียนจะลบคะแนนของเขาในวิชานี้ด้วย</span>
    </div>
  </form>
</div>

<?php
/* ================================================ รายการ */
else:
    // นับจำนวนก่อนเพื่อแบ่งหน้า แล้วดึงจำนวนนักเรียน/งาน มาพร้อมกันในคำสั่งเดียว
    // (เดิมวนลูปยิงคำสั่งนับทีละวิชา — เมื่อมี 1,000 วิชาจะกลายเป็น 2,000 คำสั่ง)
    // ค้นหาที่ฐานข้อมูล ไม่ใช่กรองเฉพาะแถวที่แสดงอยู่
    // (รายการถูกแบ่งหน้าละ 50 การกรองฝั่งเบราว์เซอร์จะหาวิชาที่อยู่หน้าอื่นไม่เจอ)
    $keyword = (string)(input('q', 'GET') ?? '');
    $where   = [];
    $params  = [];
    if (!$admin) { $where[] = 's.teacher_id = ?'; $params[] = (int)$me['id']; }
    if ($keyword !== '') {
        $where[]  = '(s.subject_code LIKE ? OR s.subject_name LIKE ?
                      OR CONCAT(COALESCE(s.class_level,\'\'),\'/\',COALESCE(s.room,\'\')) LIKE ?)';
        $params[] = '%' . $keyword . '%';
        $params[] = '%' . $keyword . '%';
        $params[] = '%' . $keyword . '%';
    }
    $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

    $cnt = db()->prepare("SELECT COUNT(*) FROM subjects s" . $whereSql);
    $cnt->execute($params);
    $pg = paginate((int)$cnt->fetchColumn(), 50);

    $st = db()->prepare(
        "SELECT s.*, u.full_name AS teacher_name,
                (SELECT COUNT(*) FROM enrollments en WHERE en.subject_id = s.id) AS n_students,
                (SELECT COUNT(*) FROM assignments a  WHERE a.subject_id  = s.id) AS n_items
         FROM subjects s
         LEFT JOIN users u ON u.id = s.teacher_id" . $whereSql .
       " ORDER BY s.academic_year DESC, s.term, s.subject_code, s.room
         LIMIT {$pg['per']} OFFSET {$pg['offset']}"
    );
    $st->execute($params);
    $rows = $st->fetchAll();
?>
<div class="card">
  <div class="card-head">
    <h2>รายวิชาทั้งหมด<span class="sub"><?= number_format($pg['total']) ?> รายวิชา<?= $keyword !== '' ? ' ที่ตรงกับคำค้น' : '' ?></span></h2>
    <form class="filters" method="get">
      <input class="input" style="max-width:230px" type="search" name="q"
             value="<?= e($keyword) ?>" placeholder="ค้นหารหัส / ชื่อวิชา / ห้อง">
      <button class="btn btn-light" type="submit">ค้นหา</button>
      <?php if ($keyword !== ''): ?>
        <a class="btn btn-ghost" href="<?= e(url('teacher/subjects.php')) ?>">ล้าง</a>
      <?php endif; ?>
    </form>
  </div>
  <div class="card-body tight">
    <?php if (!$rows): ?>
      <?php if ($keyword !== ''): ?>
        <div class="empty"><strong>ไม่พบรายวิชาที่ตรงกับ “<?= e($keyword) ?>”</strong>
          ลองพิมพ์รหัสวิชา ชื่อวิชา หรือชั้น/ห้อง เช่น ม.1/1
          <div style="margin-top:14px">
            <a class="btn btn-light" href="<?= e(url('teacher/subjects.php')) ?>">ล้างคำค้น</a>
          </div>
        </div>
      <?php else: ?>
        <div class="empty"><strong>ยังไม่มีรายวิชา</strong>คลิก “เพิ่มรายวิชา” เพื่อเริ่มต้น</div>
      <?php endif; ?>
    <?php else: ?>
    <div class="table-wrap">
      <table class="tbl" id="subjTable">
        <thead>
          <tr>
            <th>รหัส</th><th>ชื่อวิชา</th><th class="t-center">ชั้น/ห้อง</th>
            <th class="t-center">ปี/ภาค</th>
            <?php if ($admin): ?><th>ครูผู้สอน</th><?php endif; ?>
            <th class="t-center">นักเรียน</th><th class="t-center">งาน</th>
            <th class="t-center">สถานะ</th><th class="col-act"></th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
          <tr>
            <td class="t-nowrap t-strong"><?= e($r['subject_code']) ?></td>
            <td><?= e($r['subject_name']) ?></td>
            <td class="t-center t-small"><?= e(($r['class_level'] ?? '-') . '/' . ($r['room'] ?? '-')) ?></td>
            <td class="t-center t-small"><?= e((string)$r['academic_year']) ?>/<?= e((string)$r['term']) ?></td>
            <?php if ($admin): ?><td class="t-small"><?= e($r['teacher_name'] ?? '-') ?></td><?php endif; ?>
            <td class="t-center"><span class="badge badge-primary"><?= (int)$r['n_students'] ?></span></td>
            <td class="t-center"><span class="badge badge-muted"><?= (int)$r['n_items'] ?></span></td>
            <td class="t-center">
              <?= (int)$r['is_active'] === 1
                    ? '<span class="badge badge-success">เปิด</span>'
                    : '<span class="badge badge-muted">ปิด</span>' ?>
            </td>
            <td class="t-right t-nowrap col-act">
              <div class="btn-group" style="justify-content:flex-end">
                <?php if ($admin): ?>
                  <a class="btn btn-sm btn-light" href="<?= e(url('teacher/subjects.php?action=enroll&id=' . (int)$r['id'])) ?>">ลงทะเบียน</a>
                <?php else: ?>
                  <a class="btn btn-sm btn-light" href="<?= e(url('teacher/assignments.php?subject=' . (int)$r['id'])) ?>">งาน</a>
                  <a class="btn btn-sm btn-light" href="<?= e(url('teacher/grade.php?subject=' . (int)$r['id'])) ?>">คะแนน</a>
                <?php endif; ?>
                <a class="btn btn-sm btn-light" href="<?= e(url('teacher/subjects.php?action=form&id=' . (int)$r['id'])) ?>">แก้ไข</a>
                <form method="post" style="display:inline" data-confirm="ยืนยันการลบรายวิชานี้? งานและคะแนนทั้งหมดในวิชาจะถูกลบด้วย">
                  <?= csrf_field() ?>
                  <input type="hidden" name="form" value="delete">
                  <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                  <button class="btn btn-sm btn-danger" type="submit">ลบ</button>
                </form>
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
