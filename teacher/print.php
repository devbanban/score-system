<?php
/**
 * ครู — หน้าพิมพ์รายงาน (A4)  ?subject=N หรือ ?student=N
 * บันทึกเป็น PDF ได้จากหน้าต่างพิมพ์ของเบราว์เซอร์ (เลือก "Save as PDF")
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/report_data.php';

$me    = require_grader();   // คะแนนเป็นสิทธิ์ของครูผู้สอนเท่านั้น
$admin = false;

$subjectIds = array_map('intval', array_column(subjects_for_teacher((int)$me['id'], $admin), 'id'));

$studentId = (int)(input('student', 'GET') ?? 0);
$subjectId = (int)(input('subject', 'GET') ?? 0);

$mode = $studentId > 0 ? 'student' : 'subject';
$data = $mode === 'student'
    ? student_report($studentId, $subjectIds)
    : gradebook($subjectId, $subjectIds);

if (!$data) {
    http_response_code(404);
    exit('ไม่พบข้อมูลรายงาน หรือคุณไม่มีสิทธิ์เข้าถึง');
}
?>
<!doctype html>
<html lang="th">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>รายงานคะแนน · <?= e(APP_NAME) ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Thai:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= e(url('assets/css/style.css')) ?>">
<style>
  body{background:#fff}
  .sheet{max-width:1000px;margin:0 auto;padding:26px}
  .doc-head{text-align:center;margin-bottom:18px}
  .doc-head h1{font-size:20px;margin-bottom:2px}
  .doc-head p{margin:2px 0;color:var(--muted);font-size:14px}
  .meta{display:flex;justify-content:space-between;gap:16px;flex-wrap:wrap;
        font-size:13.5px;margin:14px 0 10px;padding-bottom:8px;border-bottom:1.5px solid var(--text)}
  .sign{margin-top:34px;display:flex;justify-content:flex-end}
  .sign div{text-align:center;font-size:13.5px;color:var(--muted)}
  .sign .line{border-top:1px dotted #94a3b8;width:230px;margin-bottom:6px;padding-top:26px}
  .toolbar{max-width:1000px;margin:0 auto;padding:16px 26px 0;display:flex;gap:8px;justify-content:flex-end}
  @media print{ .toolbar{display:none} .sheet{padding:0;max-width:100%} }
</style>
</head>
<body>

<div class="toolbar no-print">
  <button class="btn btn-primary" onclick="window.print()">พิมพ์ / บันทึกเป็น PDF</button>
  <a class="btn btn-light" href="<?= e(url('teacher/reports.php' . ($mode === 'student' ? '?student=' . $studentId : '?subject=' . $subjectId))) ?>">กลับ</a>
</div>

<div class="sheet">
<?php if ($mode === 'subject'):
    $subject = $data['subject'];
    $items   = $data['assignments'];
    $rows    = $data['rows'];
    $fullTotal = array_sum(array_map(fn($a) => (float)$a['max_score'], $items));
?>
  <div class="doc-head">
    <h1><?= e(SCHOOL_NAME) ?></h1>
    <p>แบบสรุปคะแนนรายบุคคล — <?= e($subject['subject_name']) ?> (<?= e($subject['subject_code']) ?>)</p>
  </div>
  <div class="meta">
    <span>ระดับชั้น <?= e(($subject['class_level'] ?? '-') . '/' . ($subject['room'] ?? '-')) ?></span>
    <span>ภาคเรียนที่ <?= e((string)$subject['term']) ?> ปีการศึกษา <?= e((string)$subject['academic_year']) ?></span>
    <span>ครูผู้สอน <?= e($subject['teacher_name'] ?? '-') ?></span>
    <span>พิมพ์เมื่อ <?= e(thai_date(date('Y-m-d H:i:s'))) ?></span>
  </div>

  <table class="tbl">
    <thead>
      <tr>
        <th class="t-center" style="width:34px">ที่</th>
        <th style="width:86px">รหัส</th>
        <th>ชื่อ - สกุล</th>
        <?php foreach ($items as $a): ?>
          <th class="t-center"><?= e(mb_strimwidth($a['title'], 0, 22, '…')) ?><br>
            <span class="t-muted">(<?= num((float)$a['max_score']) ?>)</span></th>
        <?php endforeach; ?>
        <th class="t-center">รวม<br><span class="t-muted">(<?= num($fullTotal) ?>)</span></th>
        <th class="t-center">ร้อยละ</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($rows as $i => $r): ?>
      <tr>
        <td class="t-center"><?= e((string)($r['student']['number_in_room'] ?? ($i + 1))) ?></td>
        <td><?= e($r['student']['student_code']) ?></td>
        <td><?= e(student_name($r['student'])) ?></td>
        <?php foreach ($items as $a): $c = $r['cells'][(int)$a['id']] ?? null; ?>
          <td class="t-center">
            <?= $c && $c['score'] !== null
                  ? num((float)$c['score'])
                  : (($c && $c['status'] === 'not_submitted') ? '✗' : '–') ?>
          </td>
        <?php endforeach; ?>
        <td class="t-center t-strong"><?= num($r['got']) ?></td>
        <td class="t-center"><?= percent($r['got'], $r['full']) ?>%</td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <p class="t-small t-muted" style="margin-top:8px">หมายเหตุ: ✗ = ยังไม่ส่งงาน, – = ยังไม่บันทึกคะแนน · ร้อยละคำนวณจากงานที่บันทึกคะแนนแล้วเท่านั้น</p>

<?php else:
    $st  = $data['student'];
    $tot = $data['totals'];
?>
  <div class="doc-head">
    <h1><?= e(SCHOOL_NAME) ?></h1>
    <p>ใบรายงานผลคะแนนรายบุคคล</p>
  </div>
  <div class="meta">
    <span>ชื่อ - สกุล <?= e(student_name($st)) ?></span>
    <span>รหัสนักเรียน <?= e($st['student_code']) ?></span>
    <span>ชั้น <?= e(($st['class_level'] ?? '-') . '/' . ($st['room'] ?? '-')) ?> เลขที่ <?= e((string)($st['number_in_room'] ?? '-')) ?></span>
    <span>พิมพ์เมื่อ <?= e(thai_date(date('Y-m-d H:i:s'))) ?></span>
  </div>

  <?php foreach ($data['subjects'] as $sub): ?>
    <h3 style="margin:16px 0 8px;font-size:15px">
      <?= e($sub['subject_code'] . ' — ' . $sub['subject_name']) ?>
      <span class="t-muted" style="font-weight:400">
        (รวม <?= num($sub['got']) ?>/<?= num($sub['full']) ?> = <?= percent($sub['got'], $sub['full']) ?>%,
        งานค้าง <?= (int)$sub['outstanding'] ?> ชิ้น)</span>
    </h3>
    <table class="tbl">
      <thead><tr>
        <th style="width:32px" class="t-center">ที่</th><th>รายการงาน</th>
        <th class="t-center" style="width:80px">ประเภท</th>
        <th class="t-center" style="width:80px">คะแนน</th>
        <th class="t-center" style="width:82px">สถานะ</th>
        <th style="width:150px">หมายเหตุ</th>
      </tr></thead>
      <tbody>
      <?php foreach ($sub['items'] as $i => $it): ?>
        <tr>
          <td class="t-center"><?= $i + 1 ?></td>
          <td><?= e($it['title']) ?></td>
          <td class="t-center"><?= e(type_label($it['type'])) ?></td>
          <td class="t-center"><?= $it['score'] !== null ? num((float)$it['score']) : '–' ?> / <?= num((float)$it['max_score']) ?></td>
          <td class="t-center"><?= e(status_label($it['status'] ?? 'pending')) ?></td>
          <td class="t-small"><?= e($it['teacher_note'] ?: '') ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endforeach; ?>

  <p style="margin-top:16px;font-weight:600">
    สรุปรวมทุกรายวิชา: <?= num($tot['got']) ?> / <?= num($tot['full']) ?> คะแนน
    (<?= percent($tot['got'], $tot['full']) ?>%) · งานค้าง <?= (int)$tot['outstanding'] ?> ชิ้น
  </p>

  <div class="sign">
    <div><div class="line"></div>ลงชื่อครูผู้สอน</div>
  </div>
<?php endif; ?>
</div>

<script>window.addEventListener('load', function(){ if (location.hash === '#auto') window.print(); });</script>
</body>
</html>
