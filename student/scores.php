<?php
/**
 * นักเรียน — คะแนนรายวิชา
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me  = require_student();
$sid = (int)$me['id'];

$list = db()->prepare(
    "SELECT sub.id, sub.subject_code, sub.subject_name, sub.class_level, sub.room,
            sub.academic_year, sub.term, u.full_name AS teacher_name
     FROM enrollments e
     JOIN subjects sub  ON sub.id = e.subject_id
     LEFT JOIN users u  ON u.id = sub.teacher_id
     WHERE e.student_id = ?
     ORDER BY sub.subject_code"
);
$list->execute([$sid]);
$subjects = $list->fetchAll();

$selected = (int)(input('subject', 'GET') ?? 0);
if ($selected === 0 && $subjects) {
    $selected = (int)$subjects[0]['id'];
}
$current = null;
foreach ($subjects as $sub) {
    if ((int)$sub['id'] === $selected) { $current = $sub; break; }
}

$rows = [];
if ($current) {
    $st = db()->prepare(
        "SELECT a.id, a.title, a.type, a.max_score, a.due_date, a.description,
                sc.score, sc.status, sc.teacher_note, sc.graded_at
         FROM assignments a
         LEFT JOIN scores sc ON sc.assignment_id = a.id AND sc.student_id = ?
         WHERE a.subject_id = ? AND a.is_published = 1
         ORDER BY a.due_date IS NULL, a.due_date, a.id"
    );
    $st->execute([$sid, (int)$current['id']]);
    $rows = $st->fetchAll();
}

$sumGot = 0.0; $sumFull = 0.0; $sumAll = 0.0; $nOutstanding = 0;
foreach ($rows as $r) {
    $sumAll += (float)$r['max_score'];
    if ($r['score'] !== null) {
        $sumGot  += (float)$r['score'];
        $sumFull += (float)$r['max_score'];
    }
    if (in_array($r['status'], ['pending', 'not_submitted'], true)) {
        $nOutstanding++;
    }
}
$pct = percent($sumGot, $sumFull);

$pageTitle    = 'คะแนนรายวิชา';
$pageSubtitle = 'ดูคะแนนรายงาน แบบทดสอบ และการบ้านของแต่ละวิชา';
$activeNav    = 'scores';
$pageActions  = $current
    ? '<button class="btn btn-light" data-print>' . icon('print') . ' พิมพ์</button>'
    : '';
require __DIR__ . '/../includes/header.php';
?>

<?php if (!$subjects): ?>
  <div class="card"><div class="empty"><strong>ยังไม่มีรายวิชา</strong>กรุณาติดต่อครูผู้สอน</div></div>
<?php else: ?>

<div class="card no-print">
  <div class="card-body">
    <form method="get" class="filters">
      <div class="field" style="flex:1">
        <label for="subject">เลือกรายวิชา</label>
        <select class="input" id="subject" name="subject" data-auto-submit>
          <?php foreach ($subjects as $sub): ?>
            <option value="<?= (int)$sub['id'] ?>"<?= selected($sub['id'], $selected) ?>>
              <?= e($sub['subject_code'] . ' — ' . $sub['subject_name']) ?>
              (<?= e(($sub['class_level'] ?? '') . '/' . ($sub['room'] ?? '')) ?>)
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <noscript><button class="btn btn-primary" type="submit">แสดง</button></noscript>
    </form>
  </div>
</div>

<?php if ($current): ?>
<div class="grid grid-4" style="margin-bottom:20px">
  <div class="stat">
    <div class="stat-ico ic-blue"><?= icon('file') ?></div>
    <div><div class="v"><?= count($rows) ?></div><div class="l">งานทั้งหมดในวิชานี้</div></div>
  </div>
  <div class="stat">
    <div class="stat-ico ic-red"><?= icon('alert') ?></div>
    <div><div class="v"><?= $nOutstanding ?></div><div class="l">งานค้างส่ง</div></div>
  </div>
  <div class="stat">
    <div class="stat-ico ic-green"><?= icon('check') ?></div>
    <div><div class="v"><?= num($sumGot) ?>/<?= num($sumFull) ?></div><div class="l">คะแนนจากงานที่ตรวจแล้ว</div></div>
  </div>
  <div class="stat">
    <div class="stat-ico ic-purple"><?= icon('chart') ?></div>
    <div><div class="v"><?= $pct ?>%</div><div class="l">คิดเป็นร้อยละ (เต็มทั้งวิชา <?= num($sumAll) ?>)</div></div>
  </div>
</div>

<div class="card">
  <div class="card-head">
    <h2><?= e($current['subject_name']) ?>
      <span class="sub"><?= e($current['subject_code']) ?> · ครูผู้สอน <?= e($current['teacher_name'] ?? '-') ?>
        · ภาคเรียนที่ <?= e((string)$current['term']) ?>/<?= e((string)$current['academic_year']) ?></span>
    </h2>
  </div>
  <div class="card-body tight">
    <?php if (!$rows): ?>
      <div class="empty"><strong>ยังไม่มีรายการงาน</strong>ครูยังไม่ได้เพิ่มงานในรายวิชานี้</div>
    <?php else: ?>
    <div class="table-wrap">
      <table class="tbl">
        <thead>
          <tr>
            <th style="width:38px" class="t-center">#</th>
            <th>รายการงาน</th>
            <th class="t-center">ประเภท</th>
            <th class="t-center t-nowrap">คะแนน</th>
            <th class="t-center">สถานะ</th>
            <th class="t-nowrap">กำหนดส่ง</th>
            <th>หมายเหตุจากครู</th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($rows as $i => $r): ?>
          <tr>
            <td class="t-center t-muted"><?= $i + 1 ?></td>
            <td class="cell-wrap">
              <div class="t-strong"><?= e($r['title']) ?></div>
              <?php if (!empty($r['description'])): ?>
                <div class="t-small t-muted"><?= e($r['description']) ?></div>
              <?php endif; ?>
            </td>
            <td class="t-center t-small"><?= e(type_label($r['type'])) ?></td>
            <td class="t-center t-nowrap">
              <?php if ($r['score'] !== null): ?>
                <span class="t-strong"><?= num((float)$r['score']) ?></span>
                <span class="t-muted">/ <?= num((float)$r['max_score']) ?></span>
              <?php else: ?>
                <span class="t-muted">– / <?= num((float)$r['max_score']) ?></span>
              <?php endif; ?>
            </td>
            <td class="t-center"><?= status_badge($r['status'] ?? 'pending') ?></td>
            <td class="t-nowrap t-small">
              <?= e(thai_date($r['due_date'])) ?>
              <?php if (is_overdue($r['due_date']) && in_array($r['status'], ['pending','not_submitted'], true)): ?>
                <br><span class="badge badge-danger">เลยกำหนด</span>
              <?php endif; ?>
            </td>
            <td class="t-small t-muted cell-wrap"><?= e($r['teacher_note'] ?: '-') ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot>
          <tr style="background:var(--surface-2);font-weight:700">
            <td colspan="3" class="t-right">รวมคะแนนที่ตรวจแล้ว</td>
            <td class="t-center t-nowrap"><?= num($sumGot) ?> / <?= num($sumFull) ?></td>
            <td colspan="3" class="t-small t-muted">คิดเป็น <?= $pct ?>% · คะแนนเต็มทั้งวิชา <?= num($sumAll) ?></td>
          </tr>
        </tfoot>
      </table>
    </div>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
