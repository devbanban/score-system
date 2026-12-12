<?php
/**
 * ครู — ประวัติความเสี่ยงรายบุคคล
 *
 * แสดงค่าทำนายที่บันทึกไว้ตามเวลา พร้อมหมุดว่าครูเข้าไปช่วยเหลือตรงจุดไหน
 * ใช้ดูว่าความเสี่ยงขึ้นลงอย่างไรรอบ ๆ ช่วงที่ครูลงมือ
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/risk_engine.php';

$me = require_grader();
$teacherId = (int)$me['id'];
$studentId = max(0, (int)input('student', 'GET', 0));
$subjectId = max(0, (int)input('subject', 'GET', 0));
$model = risk_model();
$followupReady = risk_followup_ready();

// สิทธิ์: ครูเห็นได้เฉพาะนักเรียนในรายวิชาที่ตนสอน
// risk_feature_rows กรองด้วย sub.teacher_id อยู่แล้ว ถ้าไม่มีสิทธิ์จะได้อาร์เรย์ว่าง
$found = $studentId > 0 ? risk_feature_rows($teacherId, $subjectId, $studentId) : [];
if (!$found) {
    http_response_code(404);
    $pageTitle = 'ประวัติความเสี่ยง';
    $pageSubtitle = 'ไม่พบนักเรียนในขอบเขตที่คุณเข้าถึงได้';
    $activeNav = 'risk';
    $pageActions = '<a class="btn btn-light" href="' . e(url('teacher/risk.php')) . '">กลับหน้าคัดกรอง</a>';
    require __DIR__ . '/../includes/header.php';
    echo '<div class="alert alert-warning">ไม่พบนักเรียนคนนี้ในรายวิชาที่คุณสอน</div>';
    require __DIR__ . '/../includes/footer.php';
    exit;
}

$student = $found[0];
$current = risk_assess($student);

// ประวัติค่าทำนายที่ครูคนนี้เคยกด "ประเมินและบันทึกผล" ไว้
$st = db()->prepare(
    'SELECT risk_score, risk_level, model_kind, model_version, predicted_at
       FROM risk_predictions
      WHERE student_id = ? AND generated_by = ?
      ORDER BY predicted_at ASC, id ASC
      LIMIT 500'
);
$st->execute([$studentId, $teacherId]);
$history = $st->fetchAll();

// การช่วยเหลือทั้งหมดของนักเรียนคนนี้ที่ครูคนนี้บันทึก
$cols = $followupReady
    ? 'id, intervention_type, note, outcome, created_at, follow_up_due_at, followed_up_at,
       baseline_risk_score, follow_up_risk_score, baseline_overdue_missing,
       follow_up_overdue_missing, resolved_count, outcome_status'
    : 'id, intervention_type, note, outcome, created_at';
$st = db()->prepare(
    "SELECT {$cols} FROM interventions
      WHERE student_id = ? AND recorded_by = ?
      ORDER BY created_at DESC LIMIT 100"
);
$st->execute([$studentId, $teacherId]);
$interventions = $st->fetchAll();

// ข้อมูลสำหรับกราฟ — วันที่กับค่าทำนาย และเส้นแนวตั้งของวันที่ครูลงมือ
$chartLabels = [];
$chartScores = [];
foreach ($history as $point) {
    $chartLabels[] = thai_date((string)$point['predicted_at'], false);
    $chartScores[] = (float)$point['risk_score'];
}
$markerDates = [];
foreach ($interventions as $item) {
    $markerDates[] = thai_date((string)$item['created_at'], false);
}
$markerDates = array_values(array_unique($markerDates));

$pageTitle = 'ประวัติความเสี่ยง';
$pageSubtitle = student_name($student) . ' · ' . $student['student_code'];
$activeNav = 'risk';
$pageActions = '<a class="btn btn-light" href="'
    . e(url('teacher/risk.php' . ($subjectId ? '?subject=' . $subjectId : ''))) . '">กลับหน้าคัดกรอง</a>'
    . '<a class="btn btn-primary" href="'
    . e(url('teacher/risk_coach.php?student=' . $studentId . '&subject=' . $subjectId)) . '">AI Coach</a>';

if ($chartLabels) {
    $extraScripts = '<script src="' . e(url('assets/js/chart.min.js')) . '"></script>'
        . '<script>(function(){'
        . 'if (typeof Chart === "undefined") return;'
        . 'Chart.defaults.font.family = "IBM Plex Sans Thai, system-ui, sans-serif";'
        . 'Chart.defaults.color = "#697386";'
        . 'var el = document.getElementById("riskChart"); if (!el) return;'
        . 'var labels = ' . json_encode($chartLabels, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . ';'
        . 'var scores = ' . json_encode($chartScores) . ';'
        . 'var marks = ' . json_encode($markerDates, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . ';'
        . 'new Chart(el, {type:"line", data:{labels:labels, datasets:[{'
        . 'label:' . json_encode($model ? 'ค่าทำนาย (%)' : 'คะแนนตามกฎ', JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . ','
        . 'data:scores, borderColor:"#2563eb", backgroundColor:"rgba(37,99,235,.12)",'
        . 'fill:true, tension:.25,'
        . 'pointBackgroundColor:labels.map(function(l){return marks.indexOf(l)>=0?"#dc2626":"#2563eb";}),'
        . 'pointRadius:labels.map(function(l){return marks.indexOf(l)>=0?6:3;})'
        . '}]}, options:{responsive:true, maintainAspectRatio:false,'
        . 'scales:{y:{beginAtZero:true, max:100}},'
        . 'plugins:{legend:{display:false}}}});'
        . '})();</script>';
}

require __DIR__ . '/../includes/header.php';
?>

<div class="grid grid-4" style="margin-bottom:20px">
  <div class="stat"><div class="stat-ico ic-blue"><?= icon('pulse') ?></div>
    <div><div class="v"><?= $current['score'] === null ? '—' : e(num((float)$current['score'])) . ($model ? '%' : '') ?></div>
      <div class="l">ค่าปัจจุบัน</div></div></div>
  <div class="stat"><div class="stat-ico ic-red"><?= icon('alert') ?></div>
    <div><div class="v"><?= (int)$student['overdue_missing_count'] ?></div><div class="l">งานค้างเลยกำหนด</div></div></div>
  <div class="stat"><div class="stat-ico ic-orange"><?= icon('file') ?></div>
    <div><div class="v"><?= (int)$student['late_count'] ?></div><div class="l">ส่งช้าสะสม</div></div></div>
  <div class="stat"><div class="stat-ico ic-green"><?= icon('users') ?></div>
    <div><div class="v"><?= count($interventions) ?></div><div class="l">ครั้งที่ช่วยเหลือ</div></div></div>
</div>

<div class="card">
  <div class="card-head">
    <h2>ค่าทำนายตามเวลา<span class="sub">จุดสีแดงคือวันที่ครูบันทึกการช่วยเหลือ</span></h2>
    <span class="badge <?= $current['level'] === 'high' ? 'badge-danger' : ($current['level'] === 'medium' ? 'badge-warning' : 'badge-success') ?>">
      ตอนนี้: <?= e(risk_level_label($current['level'])) ?></span>
  </div>
  <div class="card-body">
    <?php if (!$history): ?>
      <div class="empty"><strong>ยังไม่มีประวัติที่บันทึกไว้</strong>
        กราฟจะขึ้นเมื่อกด “ประเมินและบันทึกผล” ในหน้าคัดกรองอย่างน้อยสองครั้งคนละวัน</div>
    <?php else: ?>
      <div class="canvas-box"><canvas id="riskChart"></canvas></div>
      <p class="privacy-note">กราฟนี้แสดงเฉพาะค่าที่ถูกบันทึกไว้ ไม่ใช่ค่าต่อเนื่องทุกวัน
        ช่วงที่ครูไม่ได้กดบันทึก จะไม่มีจุดข้อมูล และเส้นจะลากข้ามช่วงนั้นไปตรง ๆ
        อย่าตีความความชันของเส้นเป็นอัตราการเปลี่ยนแปลงจริง</p>
    <?php endif; ?>
  </div>
</div>

<div class="card">
  <div class="card-head"><h2>บันทึกการช่วยเหลือ<span class="sub"><?= count($interventions) ?> ครั้ง</span></h2></div>
  <div class="card-body tight">
    <?php if (!$interventions): ?>
      <div class="empty"><strong>ยังไม่เคยบันทึกการช่วยเหลือนักเรียนคนนี้</strong>
        <div style="margin-top:14px">
          <a class="btn btn-primary" href="<?= e(url('teacher/risk.php?' . ($subjectId ? 'subject=' . $subjectId . '&' : '') . 'student=' . $studentId . '#intervention')) ?>">บันทึกการช่วยเหลือ</a>
        </div>
      </div>
    <?php else: ?>
    <div class="table-wrap">
      <table class="tbl">
        <thead><tr>
          <th>เมื่อ</th><th>วิธี</th>
          <?php if ($followupReady): ?>
            <th class="t-center">ผล</th><th class="t-center">งานค้าง ก่อน → หลัง</th>
          <?php endif; ?>
          <th class="cell-wrap">รายละเอียด</th>
        </tr></thead>
        <tbody>
        <?php foreach ($interventions as $item): ?>
          <tr>
            <td class="t-small"><?= e(thai_date((string)$item['created_at'], false)) ?></td>
            <td class="t-small"><?= e(risk_intervention_label((string)$item['intervention_type'])) ?></td>
            <?php if ($followupReady): ?>
              <td class="t-center"><?= risk_outcome_badge((string)($item['outcome_status'] ?? 'pending')) ?></td>
              <td class="t-center"><?php
                $b = $item['baseline_overdue_missing'] ?? null;
                $a = $item['follow_up_overdue_missing'] ?? null;
                echo $b === null || $a === null ? '—' : (int)$b . ' → ' . (int)$a; ?></td>
            <?php endif; ?>
            <td class="cell-wrap t-small">
              <?= $item['note'] !== null && $item['note'] !== '' ? e((string)$item['note']) : '<span class="t-muted">ไม่มีบันทึก</span>' ?>
              <?php if (!empty($item['outcome'])): ?>
                <br><span class="t-muted">ผลที่ครูบันทึกไว้: <?= e((string)$item['outcome']) ?></span>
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

<?php require __DIR__ . '/../includes/footer.php'; ?>
