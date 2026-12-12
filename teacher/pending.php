<?php
/**
 * ครู — ติดตามงานค้าง
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me    = require_grader();   // คะแนนเป็นสิทธิ์ของครูผู้สอนเท่านั้น
$admin = false;

$mySubjects = subjects_for_teacher((int)$me['id'], $admin);
$subjectIds = array_map('intval', array_column($mySubjects, 'id'));

$subjectSel = (int)(input('subject', 'GET') ?? 0);
$view       = input('view', 'GET') ?: 'student';   // student | assignment
$onlyOver   = input('overdue', 'GET') === '1';

$byStudent = $byAssignment = [];
$pgStudent = paginate(0, 50, 'p');

// กรองด้วย teacher_id ผ่าน index แทนการส่งรหัสวิชาทั้งหมดเข้า IN (...)
$scope  = $admin ? '' : ' AND sub.teacher_id = ?';
$params = $admin ? [] : [(int)$me['id']];
$keyword = (string)(input('q', 'GET') ?? '');
$where  = "sc.status IN ('pending','not_submitted')" . $scope;
if ($subjectSel > 0) { $where .= " AND a.subject_id = ?"; $params[] = $subjectSel; }
if ($onlyOver)       { $where .= " AND a.due_date IS NOT NULL AND a.due_date < NOW()"; }
// ค้นหาที่ฐานข้อมูล ไม่ใช่กรองเฉพาะแถวที่แสดงอยู่ — รายชื่อถูกแบ่งหน้าละ 50
// ใช้ EXISTS เพื่อไม่ให้ต้อง JOIN students เข้ามาในคำสั่งรวมยอด (จะทำให้แผนคิวรีช้าลง)
if ($keyword !== '') {
    $where .= " AND EXISTS (SELECT 1 FROM students stq WHERE stq.id = sc.student_id
                            AND (stq.student_code LIKE ? OR CONCAT(stq.first_name,' ',stq.last_name) LIKE ?))";
    $params[] = '%' . $keyword . '%';
    $params[] = '%' . $keyword . '%';
}

// เริ่มไล่จาก subjects (ที่กรอง teacher_id ได้ด้วย index) ลงมาหา assignments แล้วจึง scores
// และตรวจการลงทะเบียนด้วย EXISTS แทนการ JOIN ตรง ๆ  ลำดับนี้ทำให้ MySQL เลือกใช้
// index ix_score_asg_stu_status ได้ครบทุกคอลัมน์ (วัดแล้วเร็วขึ้น 3–7 เท่า)
$joins = "FROM subjects sub
          JOIN assignments a ON a.subject_id = sub.id
          JOIN scores sc     ON sc.assignment_id = a.id";
$enrolled = "EXISTS (SELECT 1 FROM enrollments e
                     WHERE e.subject_id = sub.id AND e.student_id = sc.student_id)";
$where .= " AND $enrolled";

if ($mySubjects) {
    if ($view === 'assignment') {
        $st = db()->prepare(
            "SELECT a.id, a.title, a.due_date, a.max_score,
                    sub.subject_code, sub.subject_name, sub.room,
                    COUNT(*) AS n_out,
                    SUM(sc.status = 'not_submitted') AS n_missing,
                    SUM(sc.status = 'pending')       AS n_pending
             $joins
             WHERE $where
             GROUP BY a.id, a.title, a.due_date, a.max_score,
                      sub.subject_code, sub.subject_name, sub.room
             ORDER BY a.due_date IS NULL, a.due_date ASC
             LIMIT 200"
        );
        $st->execute($params);
        $byAssignment = $st->fetchAll();
    } else {
        $cnt = db()->prepare("SELECT COUNT(DISTINCT sc.student_id) $joins WHERE $where");
        $cnt->execute($params);
        $pgStudent = paginate((int)$cnt->fetchColumn(), 50, 'p');

        // ขั้นที่ 1 — นับงานค้างของนักเรียนในหน้านี้ โดยยังไม่แตะตาราง students
        // (การ JOIN students เข้ามาในคำสั่งเดียวกันทำให้ MySQL เปลี่ยนไปใช้แผนที่ช้ากว่า
        //  ~7 เท่า เพราะต้องเปิดแถวจริงของ scores แทนการอ่านจาก index อย่างเดียว)
        $st = db()->prepare(
            "SELECT sc.student_id AS id,
                    COUNT(*) AS n_out,
                    SUM(sc.status = 'not_submitted') AS n_missing,
                    SUM(a.due_date IS NOT NULL AND a.due_date < NOW()) AS n_overdue
             $joins
             WHERE $where
             GROUP BY sc.student_id
             ORDER BY n_out DESC, sc.student_id
             LIMIT {$pgStudent['per']} OFFSET {$pgStudent['offset']}"
        );
        $st->execute($params);
        $byStudent = $st->fetchAll();

        // ขั้นที่ 2 — เติมชื่อ/ชั้นเรียน และรายชื่องานที่ค้าง เฉพาะ 50 คนที่แสดงในหน้านี้
        if ($byStudent) {
            $ids = array_column($byStudent, 'id');
            $ph2 = implode(',', array_fill(0, count($ids), '?'));
            $info = db()->prepare(
                "SELECT id, student_code, prefix, first_name, last_name,
                        class_level, room, email, phone
                 FROM students WHERE id IN ($ph2)"
            );
            $info->execute($ids);
            $infoMap = [];
            foreach ($info->fetchAll() as $s) {
                $infoMap[(int)$s['id']] = $s;
            }
            foreach ($byStudent as $i => $r) {
                $byStudent[$i] = array_merge($infoMap[(int)$r['id']] ?? [], $r);
            }
            // เรียงซ้ำให้เหมือนเดิม: ค้างมากสุดก่อน แล้วจึงตามชั้น/ห้อง/รหัส
            usort($byStudent, static function (array $a, array $b): int {
                return [(int)$b['n_out'], $a['class_level'] ?? '', $a['room'] ?? '', $a['student_code'] ?? '']
                   <=> [(int)$a['n_out'], $b['class_level'] ?? '', $b['room'] ?? '', $b['student_code'] ?? ''];
            });

            $ph  = implode(',', array_fill(0, count($ids), '?'));
            $st  = db()->prepare(
                "SELECT sc.student_id,
                        GROUP_CONCAT(CONCAT(sub.subject_code, ': ', a.title)
                                     ORDER BY a.due_date SEPARATOR ' | ') AS items
                 $joins
                 WHERE $where AND sc.student_id IN ($ph)
                 GROUP BY sc.student_id"
            );
            $st->execute([...$params, ...$ids]);
            $itemMap = $st->fetchAll(PDO::FETCH_KEY_PAIR);
            foreach ($byStudent as $i => $r) {
                $byStudent[$i]['items'] = $itemMap[$r['id']] ?? '';
            }
        }
    }
}

$pageTitle    = 'ติดตามงานค้าง';
$pageSubtitle = 'ดูสรุปนักเรียนที่ยังไม่ส่งงาน แยกตามคนหรือตามชิ้นงาน';
$activeNav    = 'pending';
$pageActions  = '<button class="btn btn-light" data-print>' . icon('print') . ' พิมพ์</button>'
              . '<a class="btn btn-light" href="' . e(url('teacher/export.php?type=pending'
                 . ($subjectSel ? '&subject=' . $subjectSel : ''))) . '">ส่งออก CSV</a>';
require __DIR__ . '/../includes/header.php';
?>

<div class="card no-print">
  <div class="card-body">
    <form method="get" class="filters">
      <div class="field">
        <label for="subject">รายวิชา</label>
        <select class="input" id="subject" name="subject" data-auto-submit style="min-width:250px">
          <option value="0">— ทุกรายวิชา —</option>
          <?php foreach ($mySubjects as $sub): ?>
            <option value="<?= (int)$sub['id'] ?>"<?= selected($sub['id'], $subjectSel) ?>>
              <?= e($sub['subject_code'] . ' — ' . $sub['subject_name'] . ' (' . ($sub['class_level'] ?? '') . '/' . ($sub['room'] ?? '') . ')') ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field">
        <label for="view">มุมมอง</label>
        <select class="input" id="view" name="view" data-auto-submit>
          <option value="student"<?= selected('student', $view) ?>>แยกตามนักเรียน</option>
          <option value="assignment"<?= selected('assignment', $view) ?>>แยกตามชิ้นงาน</option>
        </select>
      </div>
      <div class="field">
        <label for="q">ค้นหานักเรียน</label>
        <input class="input" id="q" name="q" type="search" value="<?= e($keyword) ?>"
               placeholder="รหัส หรือ ชื่อ - สกุล">
      </div>
      <div class="field">
        <label>&nbsp;</label>
        <label class="btn btn-light" style="font-weight:500">
          <input type="checkbox" name="overdue" value="1"<?= checked($onlyOver) ?> data-auto-submit>
          &nbsp;เฉพาะที่เลยกำหนดส่ง
        </label>
      </div>
      <div class="field">
        <label>&nbsp;</label>
        <button class="btn btn-primary" type="submit">แสดง</button>
      </div>
      <?php if ($keyword !== '' || $subjectSel || $onlyOver): ?>
        <div class="field">
          <label>&nbsp;</label>
          <a class="btn btn-ghost" href="<?= e(url('teacher/pending.php' . ($view === 'assignment' ? '?view=assignment' : ''))) ?>">ล้างตัวกรอง</a>
        </div>
      <?php endif; ?>
    </form>
  </div>
</div>

<?php if ($view === 'assignment'): ?>
<div class="card">
  <div class="card-head"><h2>งานค้าง แยกตามชิ้นงาน<span class="sub"><?= count($byAssignment) ?> ชิ้นงาน</span></h2></div>
  <div class="card-body tight">
    <?php if (!$byAssignment): ?>
      <?php if ($keyword !== '' || $subjectSel || $onlyOver): ?>
        <div class="empty"><strong>ไม่พบชิ้นงานที่ค้างตามเงื่อนไขที่กรอง</strong>
          <div style="margin-top:14px">
            <a class="btn btn-light" href="<?= e(url('teacher/pending.php?view=assignment')) ?>">ล้างตัวกรอง</a>
          </div>
        </div>
      <?php else: ?>
        <div class="empty"><strong>ไม่มีงานค้าง 🎉</strong>นักเรียนส่งงานครบทุกชิ้นแล้ว</div>
      <?php endif; ?>
    <?php else: ?>
    <div class="table-wrap">
      <table class="tbl">
        <thead><tr>
          <th>ชิ้นงาน</th><th>รายวิชา</th><th class="t-nowrap">กำหนดส่ง</th>
          <th class="t-center">ค้างรวม</th><th class="t-center">ยังไม่ส่ง</th>
          <th class="t-center">รอตรวจ</th><th class="no-print col-act"></th>
        </tr></thead>
        <tbody>
        <?php foreach ($byAssignment as $r): ?>
          <tr>
            <td class="t-strong"><?= e($r['title']) ?></td>
            <td class="t-small"><?= e($r['subject_code']) ?><br>
              <span class="t-muted"><?= e($r['subject_name']) ?> (ห้อง <?= e($r['room']) ?>)</span></td>
            <td class="t-nowrap t-small">
              <?= e(thai_date($r['due_date'])) ?>
              <?php if (is_overdue($r['due_date'])): ?><br><span class="badge badge-danger">เลยกำหนด</span><?php endif; ?>
            </td>
            <td class="t-center"><span class="badge badge-warning"><?= (int)$r['n_out'] ?></span></td>
            <td class="t-center"><span class="badge badge-danger"><?= (int)$r['n_missing'] ?></span></td>
            <td class="t-center"><span class="badge badge-muted"><?= (int)$r['n_pending'] ?></span></td>
            <td class="t-right no-print col-act">
              <a class="btn btn-sm btn-primary" href="<?= e(url('teacher/grade.php?assignment=' . (int)$r['id'])) ?>">บันทึกคะแนน</a>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </div>
</div>

<?php else: ?>
<div class="card">
  <div class="card-head">
    <h2>งานค้าง แยกตามนักเรียน<span class="sub"><?= number_format($pgStudent['total']) ?> คน<?= $keyword !== '' ? ' ที่ตรงกับคำค้น' : '' ?></span></h2>
  </div>
  <div class="card-body tight">
    <?php if (!$byStudent): ?>
      <?php if ($keyword !== '' || $subjectSel || $onlyOver): ?>
        <div class="empty"><strong>ไม่พบนักเรียนค้างงานตามเงื่อนไขที่กรอง</strong>
          อาจมีงานค้างในรายวิชาหรือคำค้นอื่น ลองล้างตัวกรองดู
          <div style="margin-top:14px">
            <a class="btn btn-light" href="<?= e(url('teacher/pending.php')) ?>">ล้างตัวกรอง</a>
          </div>
        </div>
      <?php else: ?>
        <div class="empty"><strong>ไม่มีนักเรียนค้างงาน 🎉</strong>นักเรียนส่งงานครบทุกชิ้นแล้ว</div>
      <?php endif; ?>
    <?php else: ?>
    <div class="table-wrap">
      <table class="tbl" id="pendTable">
        <thead><tr>
          <th style="width:38px" class="t-center">#</th>
          <th>นักเรียน</th><th class="t-center">ชั้น/ห้อง</th>
          <th class="t-center">ค้างรวม</th><th class="t-center">ยังไม่ส่ง</th>
          <th class="t-center">เลยกำหนด</th><th>รายการงานที่ค้าง</th>
        </tr></thead>
        <tbody>
        <?php foreach ($byStudent as $i => $r): ?>
          <tr>
            <td class="t-center t-muted"><?= $i + 1 ?></td>
            <td>
              <div class="t-strong"><?= e(student_name($r)) ?></div>
              <div class="t-small t-muted">รหัส <?= e($r['student_code']) ?>
                <?= $r['phone'] ? ' · ' . e($r['phone']) : '' ?></div>
            </td>
            <td class="t-center t-small"><?= e(($r['class_level'] ?? '-') . '/' . ($r['room'] ?? '-')) ?></td>
            <td class="t-center"><span class="badge badge-warning"><?= (int)$r['n_out'] ?></span></td>
            <td class="t-center"><span class="badge badge-danger"><?= (int)$r['n_missing'] ?></span></td>
            <td class="t-center"><span class="badge badge-muted"><?= (int)$r['n_overdue'] ?></span></td>
            <td class="t-small t-muted cell-wrap"><?= e($r['items'] ?? '') ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?= pager_html($pgStudent) ?>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
