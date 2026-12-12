<?php
/**
 * นักเรียน — ภาพรวมของฉัน
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me = require_student();
$sid = (int)$me['id'];

/* สรุปภาพรวม */
$sum = db()->prepare(
    "SELECT
        COUNT(*)                                                   AS total_items,
        SUM(sc.status IN ('pending','not_submitted'))              AS outstanding,
        SUM(sc.status = 'submitted')                               AS submitted,
        SUM(sc.status = 'late')                                    AS late,
        SUM(CASE WHEN sc.score IS NOT NULL THEN sc.score ELSE 0 END)     AS got,
        SUM(CASE WHEN sc.score IS NOT NULL THEN a.max_score ELSE 0 END)  AS full_of_graded
     FROM scores sc
     JOIN assignments a  ON a.id = sc.assignment_id AND a.is_published = 1
     JOIN enrollments e  ON e.subject_id = a.subject_id AND e.student_id = sc.student_id
     WHERE sc.student_id = ?"
);
$sum->execute([$sid]);
$s = $sum->fetch() ?: [];

$subjectCount = db()->prepare("SELECT COUNT(*) FROM enrollments WHERE student_id = ?");
$subjectCount->execute([$sid]);
$nSubjects = (int)$subjectCount->fetchColumn();

$got  = (float)($s['got'] ?? 0);
$full = (float)($s['full_of_graded'] ?? 0);

/* คะแนนแยกรายวิชา */
$bySubject = db()->prepare(
    "SELECT sub.id, sub.subject_code, sub.subject_name, sub.room, u.full_name AS teacher_name,
            COUNT(a.id)                                   AS n_items,
            SUM(sc.status IN ('pending','not_submitted')) AS outstanding,
            SUM(CASE WHEN sc.score IS NOT NULL THEN sc.score ELSE 0 END)    AS got,
            SUM(CASE WHEN sc.score IS NOT NULL THEN a.max_score ELSE 0 END) AS full_score,
            SUM(a.max_score)                              AS total_full
     FROM enrollments e
     JOIN subjects sub      ON sub.id = e.subject_id
     LEFT JOIN users u      ON u.id = sub.teacher_id
     LEFT JOIN assignments a ON a.subject_id = sub.id AND a.is_published = 1
     LEFT JOIN scores sc     ON sc.assignment_id = a.id AND sc.student_id = e.student_id
     WHERE e.student_id = ?
     GROUP BY sub.id, sub.subject_code, sub.subject_name, sub.room, u.full_name
     ORDER BY sub.subject_code"
);
$bySubject->execute([$sid]);
$subjects = $bySubject->fetchAll();

/* งานที่ใกล้ถึงกำหนดส่ง */
$upcoming = db()->prepare(
    "SELECT a.title, a.type, a.max_score, a.due_date, sc.status,
            sub.subject_code, sub.subject_name
     FROM scores sc
     JOIN assignments a ON a.id = sc.assignment_id AND a.is_published = 1
     JOIN subjects sub  ON sub.id = a.subject_id
     JOIN enrollments e ON e.subject_id = a.subject_id AND e.student_id = sc.student_id
     WHERE sc.student_id = ?
       AND sc.status IN ('pending','not_submitted')
       AND a.due_date IS NOT NULL
     ORDER BY a.due_date ASC
     LIMIT 6"
);
$upcoming->execute([$sid]);
$deadlines = $upcoming->fetchAll();

$pageTitle    = 'ภาพรวมของฉัน';
$pageSubtitle = student_name($me) . ' · รหัส ' . $me['student_code']
              . ' · ' . ($me['class_level'] ?? '-') . '/' . ($me['room'] ?? '-');
$activeNav    = 'home';
require __DIR__ . '/../includes/header.php';
?>

<div class="grid grid-4" style="margin-bottom:20px">
  <div class="stat">
    <div class="stat-ico ic-blue"><?= icon('book') ?></div>
    <div><div class="v"><?= (int)$nSubjects ?></div><div class="l">รายวิชาที่เรียน</div></div>
  </div>
  <div class="stat">
    <div class="stat-ico ic-purple"><?= icon('file') ?></div>
    <div><div class="v"><?= (int)($s['total_items'] ?? 0) ?></div><div class="l">งานทั้งหมด</div></div>
  </div>
  <div class="stat">
    <div class="stat-ico ic-red"><?= icon('alert') ?></div>
    <div><div class="v"><?= (int)($s['outstanding'] ?? 0) ?></div><div class="l">งานค้างส่ง</div></div>
  </div>
  <div class="stat">
    <div class="stat-ico ic-green"><?= icon('chart') ?></div>
    <div>
      <div class="v"><?= num($got) ?><span style="font-size:15px;color:var(--muted)">/<?= num($full) ?></span></div>
      <div class="l">คะแนนที่ได้ (จากงานที่ตรวจแล้ว)</div>
    </div>
  </div>
</div>

<div class="grid grid-2">
  <div class="card">
    <div class="card-head">
      <h2>คะแนนแยกรายวิชา<span class="sub">คิดจากงานที่ครูบันทึกคะแนนแล้วเท่านั้น</span></h2>
      <a class="btn btn-light btn-sm" href="<?= e(url('student/scores.php')) ?>">ดูรายละเอียด</a>
    </div>
    <div class="card-body tight">
      <?php if (!$subjects): ?>
        <div class="empty"><strong>ยังไม่มีรายวิชา</strong>กรุณาติดต่อครูผู้สอนเพื่อลงทะเบียนเรียน</div>
      <?php else: ?>
      <div class="table-wrap">
        <table class="tbl">
          <thead>
            <tr>
              <th>รายวิชา</th>
              <th class="t-center">งานค้าง</th>
              <th style="min-width:170px">ความก้าวหน้าคะแนน</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($subjects as $row):
              $p = percent((float)$row['got'], (float)$row['full_score']); ?>
            <tr>
              <td>
                <div class="t-strong"><?= e($row['subject_name']) ?></div>
                <div class="t-small t-muted"><?= e($row['subject_code']) ?> · ครู<?= e($row['teacher_name'] ?? '-') ?></div>
              </td>
              <td class="t-center">
                <?php if ((int)$row['outstanding'] > 0): ?>
                  <span class="badge badge-danger"><?= (int)$row['outstanding'] ?> งาน</span>
                <?php else: ?>
                  <span class="badge badge-success">ครบแล้ว</span>
                <?php endif; ?>
              </td>
              <td>
                <div class="bar-row">
                  <div class="bar"><i class="<?= e(percent_class($p)) ?>" style="width:<?= $p ?>%"></i></div>
                  <span class="pct"><?= $p ?>%</span>
                </div>
                <div class="t-small t-muted"><?= num((float)$row['got']) ?> / <?= num((float)$row['full_score']) ?> คะแนน</div>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
    </div>
  </div>

  <div class="card">
    <div class="card-head">
      <h2>ใกล้ถึงกำหนดส่ง<span class="sub">งานที่ยังไม่ได้บันทึกว่าส่งแล้ว</span></h2>
      <a class="btn btn-light btn-sm" href="<?= e(url('student/pending.php')) ?>">งานค้างทั้งหมด</a>
    </div>
    <div class="card-body tight">
      <?php if (!$deadlines): ?>
        <div class="empty"><strong>ไม่มีงานค้าง 🎉</strong>ส่งงานครบทุกชิ้นแล้ว</div>
      <?php else: ?>
      <div class="table-wrap">
        <table class="tbl">
          <thead><tr><th>งาน</th><th class="t-nowrap">กำหนดส่ง</th></tr></thead>
          <tbody>
          <?php foreach ($deadlines as $d): ?>
            <tr>
              <td>
                <div class="t-strong"><?= e($d['title']) ?></div>
                <div class="t-small t-muted"><?= e($d['subject_name']) ?> · <?= e(type_label($d['type'])) ?> · เต็ม <?= num((float)$d['max_score']) ?></div>
              </td>
              <td class="t-nowrap t-small">
                <?= e(thai_date($d['due_date'])) ?><br>
                <?php if (is_overdue($d['due_date'])): ?>
                  <span class="badge badge-danger">เลยกำหนด</span>
                <?php else: ?>
                  <span class="badge badge-warning">ยังไม่ถึงกำหนด</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
    </div>
  </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
