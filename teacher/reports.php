<?php
/**
 * ครู — รายงานสรุปคะแนน
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/report_data.php';

$me    = require_grader();   // คะแนนเป็นสิทธิ์ของครูผู้สอนเท่านั้น
$admin = false;

$mySubjects = subjects_for_teacher((int)$me['id'], $admin);
$subjectIds = array_map('intval', array_column($mySubjects, 'id'));

$studentId  = (int)(input('student', 'GET') ?? 0);
$subjectSel = (int)(input('subject', 'GET') ?? 0);
if ($subjectSel === 0 && $studentId === 0 && $mySubjects) {
    $subjectSel = (int)$mySubjects[0]['id'];
}

$pageTitle    = 'รายงานสรุป';
$pageSubtitle = 'สรุปคะแนนรายบุคคลและภาพรวมทั้งห้อง พร้อมพิมพ์หรือส่งออก';
$activeNav    = 'reports';

$printUrl  = $studentId > 0
    ? url('teacher/print.php?student=' . $studentId)
    : url('teacher/print.php?subject=' . $subjectSel);
$exportUrl = $studentId > 0
    ? url('teacher/export.php?type=student&student=' . $studentId)
    : url('teacher/export.php?type=gradebook&subject=' . $subjectSel);

$pageActions = '<a class="btn btn-light" target="_blank" href="' . e($printUrl) . '">' . icon('print') . ' พิมพ์รายงาน</a>'
             . '<a class="btn btn-light" href="' . e($exportUrl) . '">ส่งออก CSV</a>';
require __DIR__ . '/../includes/header.php';

if (!$mySubjects) {
    echo '<div class="card"><div class="empty"><strong>ยังไม่มีรายวิชา</strong>เพิ่มรายวิชาก่อนดูรายงาน</div></div>';
    require __DIR__ . '/../includes/footer.php';
    exit;
}
?>

<div class="card no-print">
  <div class="card-body">
    <form method="get" class="filters">
      <div class="field" style="flex:1">
        <label for="subject">รายงานทั้งห้อง — เลือกรายวิชา</label>
        <select class="input" id="subject" name="subject" data-auto-submit>
          <?php foreach ($mySubjects as $sub): ?>
            <option value="<?= (int)$sub['id'] ?>"<?= selected($sub['id'], $subjectSel) ?>>
              <?= e($sub['subject_code'] . ' — ' . $sub['subject_name'] . ' (' . ($sub['class_level'] ?? '') . '/' . ($sub['room'] ?? '') . ')') ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <?php if ($studentId > 0): ?>
        <a class="btn btn-light" href="<?= e(url('teacher/reports.php?subject=' . $subjectSel)) ?>">← กลับรายงานทั้งห้อง</a>
      <?php endif; ?>
    </form>
  </div>
</div>

<?php
/* ============================================ รายงานรายบุคคล */
if ($studentId > 0):
    $data = student_report($studentId, $subjectIds);
    if (!$data) {
        echo '<div class="card"><div class="empty"><strong>ไม่พบนักเรียน</strong></div></div>';
        require __DIR__ . '/../includes/footer.php';
        exit;
    }
    $st = $data['student'];
?>
<div class="card">
  <div class="card-head">
    <h2><?= e(student_name($st)) ?>
      <span class="sub">รหัส <?= e($st['student_code']) ?> ·
        <?= e(($st['class_level'] ?? '-') . '/' . ($st['room'] ?? '-')) ?> ·
        เลขที่ <?= e((string)($st['number_in_room'] ?? '-')) ?></span>
    </h2>
  </div>
  <div class="card-body">
    <div class="grid grid-4" style="margin-bottom:4px">
      <div class="stat"><div class="stat-ico ic-blue"><?= icon('file') ?></div>
        <div><div class="v"><?= $data['totals']['items'] ?></div><div class="l">งานทั้งหมด</div></div></div>
      <div class="stat"><div class="stat-ico ic-red"><?= icon('alert') ?></div>
        <div><div class="v"><?= $data['totals']['outstanding'] ?></div><div class="l">งานค้าง</div></div></div>
      <div class="stat"><div class="stat-ico ic-green"><?= icon('check') ?></div>
        <div><div class="v"><?= num($data['totals']['got']) ?>/<?= num($data['totals']['full']) ?></div>
        <div class="l">คะแนนที่ตรวจแล้ว</div></div></div>
      <div class="stat"><div class="stat-ico ic-purple"><?= icon('chart') ?></div>
        <div><div class="v"><?= percent($data['totals']['got'], $data['totals']['full']) ?>%</div>
        <div class="l">ร้อยละ</div></div></div>
    </div>
  </div>
</div>

<?php foreach ($data['subjects'] as $sub): ?>
<div class="card">
  <div class="card-head">
    <h2><?= e($sub['subject_name']) ?>
      <span class="sub"><?= e($sub['subject_code']) ?> ·
        รวม <?= num($sub['got']) ?>/<?= num($sub['full']) ?> คะแนน
        (<?= percent($sub['got'], $sub['full']) ?>%)</span>
    </h2>
  </div>
  <div class="card-body tight">
    <div class="table-wrap"><table class="tbl">
      <thead><tr>
        <th>รายการงาน</th><th class="t-center">ประเภท</th><th class="t-center">คะแนน</th>
        <th class="t-center">สถานะ</th><th class="t-nowrap">กำหนดส่ง</th><th>หมายเหตุ</th>
      </tr></thead>
      <tbody>
      <?php foreach ($sub['items'] as $it): ?>
        <tr>
          <td class="t-strong"><?= e($it['title']) ?></td>
          <td class="t-center t-small"><?= e(type_label($it['type'])) ?></td>
          <td class="t-center t-nowrap">
            <?= $it['score'] !== null ? num((float)$it['score']) : '–' ?>
            <span class="t-muted">/ <?= num((float)$it['max_score']) ?></span>
          </td>
          <td class="t-center"><?= status_badge($it['status'] ?? 'pending') ?></td>
          <td class="t-nowrap t-small"><?= e(thai_date($it['due_date'], false)) ?></td>
          <td class="t-small t-muted cell-wrap"><?= e($it['teacher_note'] ?: '-') ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </div>
</div>
<?php endforeach; ?>

<?php
/* ============================================ รายงานทั้งห้อง */
else:
    $book = gradebook($subjectSel, $subjectIds);
    if (!$book) {
        echo '<div class="card"><div class="empty"><strong>ไม่พบรายวิชา</strong></div></div>';
        require __DIR__ . '/../includes/footer.php';
        exit;
    }
    $subject = $book['subject'];
    $items   = $book['assignments'];
    $rows    = $book['rows'];

    // การกระจายคะแนน (ช่วงละ 10%)
    $buckets = array_fill(0, 10, 0);
    $classGot = 0.0; $classFull = 0.0; $nWith = 0;
    foreach ($rows as $r) {
        if ($r['full'] > 0) {
            $p = percent($r['got'], $r['full']);
            $idx = min(9, (int)floor($p / 10));
            $buckets[$idx]++;
            $classGot += $r['got']; $classFull += $r['full']; $nWith++;
        }
    }
?>
<div class="grid grid-4" style="margin-bottom:20px">
  <div class="stat"><div class="stat-ico ic-blue"><?= icon('users') ?></div>
    <div><div class="v"><?= count($rows) ?></div><div class="l">นักเรียน</div></div></div>
  <div class="stat"><div class="stat-ico ic-cyan"><?= icon('file') ?></div>
    <div><div class="v"><?= count($items) ?></div><div class="l">รายการงาน</div></div></div>
  <div class="stat"><div class="stat-ico ic-green"><?= icon('chart') ?></div>
    <div><div class="v"><?= $nWith ? percent($classGot, $classFull) : 0 ?>%</div>
      <div class="l">คะแนนเฉลี่ยของห้อง</div></div></div>
  <div class="stat"><div class="stat-ico ic-red"><?= icon('alert') ?></div>
    <div><div class="v"><?= array_sum(array_column($rows, 'outstanding')) ?></div>
      <div class="l">ช่องงานที่ยังค้าง</div></div></div>
</div>

<div class="card">
  <div class="card-head"><h2>การกระจายคะแนนของห้อง<span class="sub">จำนวนนักเรียนในแต่ละช่วงร้อยละ</span></h2></div>
  <div class="card-body"><div class="canvas-box"><canvas id="distChart"></canvas></div></div>
</div>

<div class="card">
  <div class="card-head">
    <h2>ตารางคะแนนรวม — <?= e($subject['subject_name']) ?>
      <span class="sub"><?= e($subject['subject_code']) ?> ·
        <?= e(($subject['class_level'] ?? '') . '/' . ($subject['room'] ?? '')) ?> ·
        ภาคเรียนที่ <?= e((string)$subject['term']) ?>/<?= e((string)$subject['academic_year']) ?></span>
    </h2>
    <input class="input no-print" style="max-width:210px" placeholder="ค้นหานักเรียน..." data-filter-table="#bookTable">
  </div>
  <div class="card-body tight">
    <?php if (!$rows): ?>
      <div class="empty"><strong>ยังไม่มีนักเรียนในรายวิชานี้</strong></div>
    <?php else: ?>
    <div class="table-wrap">
      <table class="tbl" id="bookTable">
        <thead>
          <tr>
            <th class="t-center" style="width:40px">ที่</th>
            <th style="min-width:215px">นักเรียน</th>
            <?php foreach ($items as $a): ?>
              <th class="t-center" title="<?= e($a['title']) ?>">
                <div class="t-small"><?= e(mb_strimwidth($a['title'], 0, 26, '…')) ?></div>
                <div class="t-small t-muted">(<?= num((float)$a['max_score']) ?>)</div>
              </th>
            <?php endforeach; ?>
            <th class="t-center">รวม</th>
            <th class="t-center">ร้อยละ</th>
            <th class="t-center">ค้าง</th>
            <th class="no-print col-act"></th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($rows as $i => $r): $p = percent($r['got'], $r['full']); ?>
          <tr>
            <td class="t-center t-muted"><?= e((string)($r['student']['number_in_room'] ?? ($i + 1))) ?></td>
            <td>
              <div class="t-strong"><?= e(student_name($r['student'])) ?></div>
              <div class="t-small t-muted"><?= e($r['student']['student_code']) ?></div>
            </td>
            <?php foreach ($items as $a):
                $cell = $r['cells'][(int)$a['id']] ?? null; ?>
              <td class="t-center t-nowrap">
                <?php if ($cell && $cell['score'] !== null): ?>
                  <?= num((float)$cell['score']) ?>
                <?php elseif ($cell && $cell['status'] === 'not_submitted'): ?>
                  <span class="badge badge-danger">✗</span>
                <?php elseif ($cell && $cell['status'] === 'excused'): ?>
                  <span class="badge badge-info">ยกเว้น</span>
                <?php else: ?>
                  <span class="t-muted">–</span>
                <?php endif; ?>
              </td>
            <?php endforeach; ?>
            <td class="t-center t-strong t-nowrap"><?= num($r['got']) ?>/<?= num($r['full']) ?></td>
            <td class="t-center">
              <div class="bar-row">
                <div class="bar"><i class="<?= e(percent_class($p)) ?>" style="width:<?= $p ?>%"></i></div>
                <span class="pct"><?= $p ?>%</span>
              </div>
            </td>
            <td class="t-center">
              <?= $r['outstanding'] > 0
                    ? '<span class="badge badge-danger">' . $r['outstanding'] . '</span>'
                    : '<span class="badge badge-success">0</span>' ?>
            </td>
            <td class="t-right no-print col-act">
              <a class="btn btn-sm btn-light"
                 href="<?= e(url('teacher/reports.php?student=' . (int)$r['student']['id'] . '&subject=' . $subjectSel)) ?>">รายบุคคล</a>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </div>
</div>

<?php
$extraScripts = '
<script src="' . e(url('assets/js/chart.min.js')) . '"></script>
<script>
(function(){
  if (typeof Chart === "undefined") return;
  Chart.defaults.font.family = "IBM Plex Sans Thai, system-ui, sans-serif";
  Chart.defaults.color = "#697386";
  var el = document.getElementById("distChart");
  if (!el) return;
  new Chart(el, {
    type: "bar",
    data: {
      labels: ["0-9","10-19","20-29","30-39","40-49","50-59","60-69","70-79","80-89","90-100"],
      datasets: [{ label:"จำนวนนักเรียน", data: ' . json_encode(array_values($buckets)) . ',
        backgroundColor: "#7c3aed", borderRadius: 6, maxBarThickness: 46 }]
    },
    options: {
      responsive:true, maintainAspectRatio:false,
      plugins:{ legend:{ display:false } },
      scales:{ y:{ beginAtZero:true, ticks:{ precision:0 }, grid:{ color:"#eef1f6" } },
               x:{ grid:{ display:false } } }
    }
  });
})();
</script>';
endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
