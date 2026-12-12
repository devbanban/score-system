<?php
/**
 * นักเรียน — งานค้างส่ง
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me  = require_student();
$sid = (int)$me['id'];

$filter = input('f', 'GET') ?: 'all';   // all | overdue | upcoming

$sql = "SELECT a.id, a.title, a.type, a.max_score, a.due_date, a.description,
               sc.status, sc.teacher_note,
               sub.subject_code, sub.subject_name, u.full_name AS teacher_name
        FROM scores sc
        JOIN assignments a ON a.id = sc.assignment_id AND a.is_published = 1
        JOIN subjects sub  ON sub.id = a.subject_id
        JOIN enrollments e ON e.subject_id = a.subject_id AND e.student_id = sc.student_id
        LEFT JOIN users u  ON u.id = sub.teacher_id
        WHERE sc.student_id = ? AND sc.status IN ('pending','not_submitted')";

if ($filter === 'overdue') {
    $sql .= " AND a.due_date IS NOT NULL AND a.due_date < NOW()";
} elseif ($filter === 'upcoming') {
    $sql .= " AND (a.due_date IS NULL OR a.due_date >= NOW())";
}
$sql .= " ORDER BY a.due_date IS NULL, a.due_date ASC";

$st = db()->prepare($sql);
$st->execute([$sid]);
$rows = $st->fetchAll();

$counts = db()->prepare(
    "SELECT
       COUNT(*) AS total,
       SUM(a.due_date IS NOT NULL AND a.due_date <  NOW()) AS overdue,
       SUM(a.due_date IS NULL OR  a.due_date >= NOW())     AS upcoming
     FROM scores sc
     JOIN assignments a ON a.id = sc.assignment_id AND a.is_published = 1
     JOIN enrollments e ON e.subject_id = a.subject_id AND e.student_id = sc.student_id
     WHERE sc.student_id = ? AND sc.status IN ('pending','not_submitted')"
);
$counts->execute([$sid]);
$c = $counts->fetch() ?: ['total' => 0, 'overdue' => 0, 'upcoming' => 0];

$pageTitle    = 'งานค้างส่ง';
$pageSubtitle = 'รายการงานที่ครูยังไม่ได้บันทึกว่าส่งแล้ว';
$activeNav    = 'pending';
$pageActions  = '<button class="btn btn-light" data-print>' . icon('print') . ' พิมพ์รายการ</button>';
require __DIR__ . '/../includes/header.php';
?>

<div class="grid grid-3" style="margin-bottom:20px">
  <div class="stat">
    <div class="stat-ico ic-orange"><?= icon('alert') ?></div>
    <div><div class="v"><?= (int)$c['total'] ?></div><div class="l">งานค้างทั้งหมด</div></div>
  </div>
  <div class="stat">
    <div class="stat-ico ic-red"><?= icon('alert') ?></div>
    <div><div class="v"><?= (int)$c['overdue'] ?></div><div class="l">เลยกำหนดส่งแล้ว</div></div>
  </div>
  <div class="stat">
    <div class="stat-ico ic-cyan"><?= icon('file') ?></div>
    <div><div class="v"><?= (int)$c['upcoming'] ?></div><div class="l">ยังไม่ถึงกำหนด</div></div>
  </div>
</div>

<div class="card">
  <div class="card-head">
    <h2>รายการงานค้าง</h2>
    <div class="btn-group no-print">
      <a class="btn btn-sm <?= $filter === 'all' ? 'btn-primary' : 'btn-light' ?>" href="?f=all">ทั้งหมด</a>
      <a class="btn btn-sm <?= $filter === 'overdue' ? 'btn-primary' : 'btn-light' ?>" href="?f=overdue">เลยกำหนด</a>
      <a class="btn btn-sm <?= $filter === 'upcoming' ? 'btn-primary' : 'btn-light' ?>" href="?f=upcoming">ยังไม่ถึงกำหนด</a>
    </div>
  </div>
  <div class="card-body tight">
    <?php if (!$rows): ?>
      <div class="empty"><strong>ไม่มีงานค้างในหมวดนี้ 🎉</strong>เยี่ยมมาก ส่งงานครบแล้ว</div>
    <?php else: ?>
    <div class="table-wrap">
      <table class="tbl">
        <thead>
          <tr>
            <th style="width:38px" class="t-center">#</th>
            <th>รายการงาน</th>
            <th>รายวิชา</th>
            <th class="t-center">ประเภท</th>
            <th class="t-center">คะแนนเต็ม</th>
            <th class="t-nowrap">กำหนดส่ง</th>
            <th class="t-center">สถานะ</th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($rows as $i => $r): $over = is_overdue($r['due_date']); ?>
          <tr>
            <td class="t-center t-muted"><?= $i + 1 ?></td>
            <td class="cell-wrap">
              <div class="t-strong"><?= e($r['title']) ?></div>
              <?php if (!empty($r['teacher_note'])): ?>
                <div class="t-small" style="color:var(--warning)">หมายเหตุ: <?= e($r['teacher_note']) ?></div>
              <?php elseif (!empty($r['description'])): ?>
                <div class="t-small t-muted"><?= e($r['description']) ?></div>
              <?php endif; ?>
            </td>
            <td class="t-small">
              <?= e($r['subject_name']) ?><br>
              <span class="t-muted"><?= e($r['subject_code']) ?> · ครู<?= e($r['teacher_name'] ?? '-') ?></span>
            </td>
            <td class="t-center t-small"><?= e(type_label($r['type'])) ?></td>
            <td class="t-center"><?= num((float)$r['max_score']) ?></td>
            <td class="t-nowrap t-small"><?= e(thai_date($r['due_date'])) ?></td>
            <td class="t-center">
              <?= $over ? '<span class="badge badge-danger">เลยกำหนด</span>'
                        : '<span class="badge badge-warning">รอส่ง</span>' ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </div>
</div>

<div class="alert alert-info no-print">
  ระบบนี้ใช้สำหรับ <strong>เช็กคะแนนและตรวจงานค้าง</strong> เท่านั้น การส่งงานยังเป็นแบบ On-hand
  (ส่งกับครูโดยตรง) เมื่อครูบันทึกรับงานแล้ว สถานะในหน้านี้จะเปลี่ยนเป็น “ส่งแล้ว” โดยอัตโนมัติ
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
