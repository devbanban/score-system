<?php
/** Teacher-facing AI Coach and counterfactual simulator. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/risk_engine.php';

$me = require_grader();
$teacherId = (int)$me['id'];
$model = risk_model();
$demoId = (string)input('demo', 'GET', '');
$isDemo = $demoId !== '';
$subjectId = max(0, (int)input('subject', 'GET', 0));
$row = null;
$titleName = '';
$backUrl = 'teacher/risk.php' . ($subjectId ? '?subject=' . $subjectId : '');

if ($isDemo) {
    if (!preg_match('/^SYN-[0-9]{4,9}$/D', $demoId)) {
        http_response_code(404);
    } else {
        $path = __DIR__ . '/../ml/artifacts/parity_cases.json';
        try {
            $cases = json_decode((string)file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
            foreach ($cases as $case) {
                if (($case['row']['synthetic_id'] ?? '') === $demoId) {
                    $row = $case['row'];
                    break;
                }
            }
        } catch (Throwable $ex) {
            $row = null;
        }
    }
    $titleName = $demoId;
    $backUrl = 'teacher/risk_demo.php';
} else {
    $studentId = max(0, (int)input('student', 'GET', 0));
    $mySubjects = subjects_for_teacher($teacherId, false);
    $subjectIds = array_map('intval', array_column($mySubjects, 'id'));
    if ($subjectId > 0 && !in_array($subjectId, $subjectIds, true)) {
        http_response_code(403);
        require __DIR__ . '/../includes/forbidden.php';
        exit;
    }
    $found = $studentId > 0 ? risk_feature_rows($teacherId, $subjectId, $studentId) : [];
    $row = $found[0] ?? null;
    $titleName = $row ? student_name($row) : '';
}

if (!$model || !$row) {
    if (!$row) http_response_code(404);
    $pageTitle = 'AI Coach';
    $pageSubtitle = 'ไม่พบข้อมูลที่ใช้สร้างแผน';
    $activeNav = 'risk';
    $pageActions = '<a class="btn btn-light" href="' . e(url($backUrl)) . '">ย้อนกลับ</a>';
    require __DIR__ . '/../includes/header.php';
    echo '<div class="alert alert-warning">ไม่พบโมเดลหรือข้อมูลในขอบเขตที่คุณเข้าถึงได้</div>';
    require __DIR__ . '/../includes/footer.php';
    exit;
}

$risk = risk_ml_assess($row, $model);
$coach = risk_ml_coach($row, $risk);

// นับเป็นขั้น "เปิด AI Coach" ของกรวยการติดตาม (ไม่นับเคสสาธิตที่เป็นบุคคลสังเคราะห์)
if (!$isDemo) {
    risk_mark_alert_step(
        $teacherId,
        (int)$row['id'],
        $subjectId,
        'coach_opened',
        $risk['level'],
        $risk['score'] === null ? null : (float)$risk['score']
    );
}
$available = min(10, (int)$row['missing_count'], (int)$row['overdue_missing_count']);
$resolved = max(0, min($available, (int)input('resolve', 'GET', 0)));
$simulated = $resolved > 0 ? risk_ml_simulate_resolved($row, $resolved, $model) : null;
$scenarioOptions = [];
for ($i = 1; $i <= min(3, $available); $i++) {
    $scenarioOptions[$i] = risk_ml_simulate_resolved($row, $i, $model);
}
$maxEffect = 0.0;
foreach ($coach['factors'] as $factor) $maxEffect = max($maxEffect, abs($factor['effect']));

$queryBase = $isDemo ? ['demo' => $demoId] : ['student' => (int)$row['id'], 'subject' => $subjectId];
$pageTitle = 'AI Coach รายบุคคล';
$pageSubtitle = $isDemo ? 'สถานการณ์ข้อมูลสังเคราะห์ ' . $demoId : 'แผนช่วยเหลือสำหรับ ' . $titleName;
$activeNav = 'risk';
$pageActions = '<a class="btn btn-light" href="' . e(url($backUrl)) . '">ย้อนกลับ</a>';
require __DIR__ . '/../includes/header.php';
?>

<?php if ($isDemo): ?>
<div class="alert alert-warning"><strong>ตัวอย่างนี้เป็นบุคคลสังเคราะห์</strong> ใช้สาธิตการทำงานของ AI Coach และ What-if เท่านั้น</div>
<?php else: ?>
<div class="alert alert-info"><strong>AI สาธิตจากข้อมูลสังเคราะห์</strong> ให้ครูใช้เป็นข้อมูลประกอบและตรวจบริบทจริงก่อนช่วยเหลือนักเรียน</div>
<?php endif; ?>

<section class="ai-coach-hero">
  <div class="ai-coach-mark"><?= icon('pulse') ?></div>
  <div class="ai-coach-copy">
    <span class="ai-kicker">AI COACH · <?= e($model['model_version']) ?></span>
    <h2><?= e($titleName) ?></h2>
    <p><?= e($coach['headline']) ?></p>
  </div>
  <div class="ai-probability">
    <span><?= $risk['score'] !== null ? e(num((float)$risk['score'])) . '%' : '—' ?></span>
    <small>โอกาสส่งงานใหม่ไม่ทัน<br>ใน 7 วันถัดไป</small>
    <?= risk_level_badge($risk['level']) ?>
  </div>
</section>

<div class="grid grid-2">
  <section class="card">
    <div class="card-head"><h2>แผนที่ AI Coach เสนอ<span class="sub">สร้างจากค่าทำนายและกฎช่วยเหลือที่ตรวจสอบได้</span></h2></div>
    <div class="card-body coach-steps">
      <?php foreach ($coach['steps'] as $index => $step): ?>
      <div class="coach-step"><span><?= $index + 1 ?></span><div><strong><?= e($step['title']) ?></strong><p><?= e($step['detail']) ?></p></div></div>
      <?php endforeach; ?>
    </div>
  </section>

  <section class="card">
    <div class="card-head"><h2>เหตุผลจากโมเดล<span class="sub">ขนาดส่วนร่วมต่อ log-odds เทียบกับค่าเฉลี่ยชุดฝึก</span></h2></div>
    <div class="card-body factor-list">
      <?php if (!$coach['factors']): ?><p class="t-muted">ยังไม่มีค่าทำนายสำหรับอธิบาย</p><?php endif; ?>
      <?php foreach (array_slice($coach['factors'], 0, 5) as $factor):
        $width = $maxEffect > 0 ? max(2, abs($factor['effect']) * 100 / $maxEffect) : 2; ?>
      <div class="factor-row">
        <div><strong><?= e($factor['label']) ?></strong><span class="factor-<?= e($factor['direction']) ?>"><?= $factor['effect'] > 0 ? 'เพิ่ม' : ($factor['effect'] < 0 ? 'ลด' : 'คงที่') ?></span></div>
        <div class="factor-track"><i class="factor-<?= e($factor['direction']) ?>" style="width:<?= $width ?>%"></i></div>
      </div>
      <?php endforeach; ?>
      <p class="privacy-note">ส่วนร่วมอธิบายการคำนวณของโมเดล ไม่ได้พิสูจน์ว่าปัจจัยนั้นเป็นสาเหตุของพฤติกรรม</p>
    </div>
  </section>
</div>

<section class="card" id="what-if">
  <div class="card-head"><h2>What-if Simulation<span class="sub">ทดลองปิดงานค้างที่เลยกำหนดและบันทึกเป็น “ส่งช้า”</span></h2></div>
  <div class="card-body">
    <?php if ($available < 1 || $risk['score'] === null): ?>
      <div class="empty"><strong>ยังไม่มีสถานการณ์ที่จำลองได้</strong>ต้องมีงานไม่ส่งที่เลยกำหนดและข้อมูลเพียงพอสำหรับทำนาย</div>
    <?php else: ?>
      <form method="get" class="what-if-form">
        <?php foreach ($queryBase as $key => $value): ?><input type="hidden" name="<?= e($key) ?>" value="<?= e((string)$value) ?>"><?php endforeach; ?>
        <div class="field">
          <label for="resolve">สมมติว่าส่งงานค้างแล้ว <output id="resolveOutput"><?= $resolved ?></output> ชิ้น</label>
          <input id="resolve" name="resolve" type="range" min="0" max="<?= $available ?>" value="<?= $resolved ?>"
                 oninput="document.getElementById('resolveOutput').value=this.value">
          <div class="hint">สูงสุด <?= $available ?> ชิ้นจากข้อมูลปัจจุบัน งานที่ส่งหลังวันกำหนดจะเปลี่ยนเป็นสถานะส่งช้า</div>
        </div>
        <button class="btn btn-primary" type="submit">ให้ AI คำนวณใหม่</button>
      </form>

      <?php if ($simulated && $simulated['score'] !== null):
        $change = (float)$simulated['score'] - (float)$risk['score']; ?>
      <div class="what-if-result">
        <div><small>ก่อนจำลอง</small><strong><?= e(num((float)$risk['score'])) ?>%</strong><?= risk_level_badge($risk['level']) ?></div>
        <div class="what-if-arrow">→</div>
        <div><small>หลังส่งงานค้าง <?= $resolved ?> ชิ้น</small><strong><?= e(num((float)$simulated['score'])) ?>%</strong><?= risk_level_badge($simulated['level']) ?></div>
        <div class="what-if-delta <?= $change <= 0 ? 'is-down' : 'is-up' ?>"><?= $change > 0 ? '+' : '' ?><?= e(num($change)) ?> จุดร้อยละ</div>
      </div>
      <?php endif; ?>

      <?php if ($scenarioOptions): ?><div class="scenario-grid">
        <?php foreach ($scenarioOptions as $count => $scenario): ?>
        <a href="?<?= e(http_build_query($queryBase + ['resolve' => $count])) ?>#what-if">
          <span>ถ้าส่ง <?= $count ?> ชิ้น</span><strong><?= $scenario['score'] !== null ? e(num((float)$scenario['score'])) . '%' : '—' ?></strong>
        </a>
        <?php endforeach; ?>
      </div><?php endif; ?>
      <p class="privacy-note">ระบบเปลี่ยนเฉพาะจำนวนงานตามสมมติฐานและคำนวณโมเดลใหม่ ตัวเลขนี้ไม่รับรองว่าการส่งงานจะทำให้ผลจริงลดลงเท่ากัน</p>
    <?php endif; ?>
  </div>
</section>

<div class="card">
  <div class="card-head"><h2>ข้อมูลที่ AI ใช้<span class="sub">ตัวเลขที่ป้อนเข้าโมเดลสำหรับรายนี้</span></h2></div>
  <div class="card-body">
    <div class="legend-grid">
      <div class="legend-item"><span class="badge badge-danger">ยังไม่ส่ง</span>
        <span><?= (int)$row['missing_count'] ?> ชิ้น · เลยกำหนด <?= (int)$row['overdue_missing_count'] ?> ชิ้น</span></div>
      <div class="legend-item"><span class="badge badge-warning">ส่งช้า</span>
        <span><?= (int)$row['late_count'] ?> ชิ้น</span></div>
      <div class="legend-item"><span class="badge badge-primary">7 วันถัดไป</span>
        <span>มีงานครบกำหนด <?= (int)$row['due_soon_count'] ?> ชิ้น</span></div>
      <div class="legend-item"><span class="badge badge-info">คะแนนเฉลี่ย</span>
        <span><?= $risk['features']['average_percent'] !== null ? e(num((float)$risk['features']['average_percent'])) . '%' : 'ยังไม่มีข้อมูล' ?></span></div>
    </div>
  </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
