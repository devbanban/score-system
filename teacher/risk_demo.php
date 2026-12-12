<?php
/** Authenticated synthetic sandbox. It never inserts fictional students into MySQL. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/risk_engine.php';
$me = require_grader();
$model = risk_model();
$casesPath = __DIR__ . '/../ml/artifacts/parity_cases.json';
$cases = [];
if ($model && is_readable($casesPath)) {
    try {
        $cases = json_decode(file_get_contents($casesPath), true, 32, JSON_THROW_ON_ERROR);
        $expectedCases = min(1000, (int)$model['dataset']['rows']);
        if (!is_array($cases) || count($cases) !== $expectedCases) $cases = [];
    } catch (Throwable $ex) { $cases = []; }
}
if (input('download', 'GET') === 'dataset' && $model && $cases) {
    $path = __DIR__ . '/../ml/artifacts/synthetic_students.csv';
    if (is_readable($path) && hash_file('sha256', $path) === $model['dataset']['sha256']) {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="scorecheck_SYNTHETIC_' . (int)$model['dataset']['rows'] . '.csv"');
        header('Cache-Control: no-store');
        readfile($path);
        exit;
    }
    http_response_code(503);
    exit('ชุดข้อมูลกับโมเดลไม่ตรงกัน กรุณาสร้างข้อมูลและฝึกโมเดลใหม่');
}
$split = (string)input('split', 'GET', 'test');
if (!in_array($split, ['all', 'train', 'validation', 'test'], true)) $split = 'test';
$selected = array_values(array_filter($cases, static fn($c) => $split === 'all' || $c['row']['split'] === $split));
$pg = paginate(count($selected), 25);
$selected = array_slice($selected, $pg['offset'], $pg['per']);
$sampleCounts = ['all' => count($cases), 'train' => 0, 'validation' => 0, 'test' => 0];
foreach ($cases as $case) {
    $caseSplit = $case['row']['split'] ?? '';
    if (isset($sampleCounts[$caseSplit])) $sampleCounts[$caseSplit]++;
}
$splitLabels = [
    'all' => 'ตัวอย่างทั้งหมด ' . number_format($sampleCounts['all']) . ' รายการ',
    'train' => 'ตัวอย่างจากชุดฝึก ' . number_format($sampleCounts['train']) . ' รายการ',
    'validation' => 'ตัวอย่างจากชุดเลือกเกณฑ์ ' . number_format($sampleCounts['validation']) . ' รายการ',
    'test' => 'ตัวอย่างจากชุดทดสอบ ' . number_format($sampleCounts['test']) . ' รายการ',
];
$highlightCase = null;
foreach ($cases as $case) {
    if (($case['row']['split'] ?? '') === 'test'
        && ($highlightCase === null || (float)$case['probability'] > (float)$highlightCase['probability'])) {
        $highlightCase = $case;
    }
}
$pageTitle = 'ทดลอง AI ด้วยข้อมูลสังเคราะห์';
$pageSubtitle = 'ดูผลที่ PHP คำนวณจากโมเดลที่ฝึกแล้ว และเปรียบเทียบกับผลลัพธ์ที่จำลองไว้';
$activeNav = 'risk';
$metricIcons = [
    'accuracy'  => ['check', 'ic-green'],
    'precision' => ['pulse', 'ic-blue'],
    'recall'    => ['chart', 'ic-cyan'],
    'f1'        => ['grid',  'ic-purple'],
];
$splitNames = ['train' => 'ชุดฝึก', 'validation' => 'ชุดเลือกเกณฑ์', 'test' => 'ชุดทดสอบ'];
$pageActions = '<a class="btn btn-light" href="' . e(url('teacher/risk.php')) . '">กลับหน้าวิเคราะห์</a>';
require __DIR__ . '/../includes/header.php';
?>
<?php if (!$model || !$cases): ?>
  <div class="alert alert-warning">โมเดลหรือชุดข้อมูลสาธิตยังไม่พร้อมใช้งาน กรุณาตรวจผลการฝึกโมเดล</div>
<?php else: ?>
<div class="alert alert-warning"><strong>ข้อมูลทุกแถวเป็นข้อมูลสังเคราะห์ ไม่ใช่นักเรียนจริง</strong><br>
  โมเดลเรียนรู้จากตัวอย่างที่จำลองขึ้น ผลทดสอบนี้ใช้ตรวจการทำงานของระบบเท่านั้น
  ยังใช้สรุปความแม่นยำหรือประโยชน์กับนักเรียนจริงในบทความวิจัยไม่ได้</div>
<div class="card">
  <div class="card-head"><h2>Logistic Regression ที่ผ่านการฝึกแล้ว<span class="sub"><?= e($model['model_version']) ?></span></h2></div>
  <div class="card-body">
    <p>จำลองนักเรียน <?= number_format($model['dataset']['rows']) ?> คน คนละหนึ่งช่วงสังเกต แบ่งเป็นฝึก <?= number_format($model['dataset']['splits']['train']) ?>
      · เลือกเกณฑ์ <?= number_format($model['dataset']['splits']['validation']) ?> · ทดสอบ <?= number_format($model['dataset']['splits']['test']) ?> รายการ โดยไม่มีคนซ้ำข้ามชุด</p>
    <p>สิ่งที่ทำนาย: มีงานใหม่อย่างน้อยหนึ่งชิ้นส่งไม่ทันใน 7 วันถัดไป
      ข้อมูลผลในอนาคตใช้เป็นคำตอบสำหรับฝึกและทดสอบ ไม่ได้ส่งเข้าโมเดลเป็นตัวแปร</p>
    <p class="t-small t-muted">Python ใช้ฝึกโมเดลครั้งเดียว ส่วนผลในตารางนี้คำนวณด้วย PHP จากค่าสัมประสิทธิ์ที่เรียนรู้
      ไม่ต้องเชื่อมต่อบริการ AI ภายนอก</p>
    <div class="btn-group">
      <?php if ($highlightCase): ?><a class="btn btn-primary" href="<?= e(url('teacher/risk_coach.php?demo=' . $highlightCase['row']['synthetic_id'])) ?>">เปิด AI Coach ตัวอย่าง</a><?php endif; ?>
      <a class="btn btn-light" href="<?= e(url('teacher/risk_demo.php?download=dataset')) ?>">ดาวน์โหลดข้อมูลสังเคราะห์ <?= number_format($model['dataset']['rows']) ?> รายการ</a>
    </div>
  </div>
</div>
<div class="grid grid-4" style="margin-bottom:20px">
  <?php foreach (['accuracy' => 'Accuracy', 'precision' => 'Precision', 'recall' => 'Recall', 'f1' => 'F1-score'] as $key => $label): ?>
    <div class="stat">
      <div class="stat-ico <?= e($metricIcons[$key][1]) ?>"><?= icon($metricIcons[$key][0]) ?></div>
      <div><div class="v"><?= number_format($model['test'][$key] * 100, 1) ?>%</div>
        <div class="l"><?= e($label) ?></div></div>
    </div>
  <?php endforeach; ?>
</div>

<div class="card">
  <div class="card-head"><h2>ผลบนชุดทดสอบสังเคราะห์<span class="sub">ตัวเลขทั้งสี่ด้านบนวัดจากชุดนี้ชุดเดียว</span></h2></div>
  <div class="card-body">
    <p>ROC AUC: <strong><?= number_format($model['test']['roc_auc'], 3) ?></strong>
      · เกณฑ์ติดตาม: <?= number_format($model['thresholds']['medium'] * 100) ?>%
      · ระดับสูง: <?= number_format($model['thresholds']['high'] * 100) ?>%</p>
    <?php $cm = $model['test']['confusion_matrix']; ?>
    <p class="t-small">ทำนายว่ามีและมีจริง <?= (int)$cm[1][1] ?> · ทำนายว่าไม่มีและไม่มีจริง <?= (int)$cm[0][0] ?>
      · แจ้งเตือนเกิน <?= (int)$cm[0][1] ?> · พลาดการแจ้งเตือน <?= (int)$cm[1][0] ?> รายการ</p>
    <p class="t-small t-muted">เลือกเกณฑ์จาก F1 บนชุดเลือกเกณฑ์เท่านั้น ระดับสูงเป็นเกณฑ์สาธิต
      ค่าร้อยละที่โมเดลให้ยังไม่ได้ตรวจสอบความเที่ยงตรงกับข้อมูลนักเรียนจริง</p>
  </div>
</div>
<div class="card">
  <div class="card-head">
    <h2>ตัวอย่างและผลทำนาย<span class="sub">สุ่มแบบคงที่ 1,000 แถวจากข้อมูลทั้งหมด เพื่อให้หน้าเว็บทำงานเร็ว</span></h2>
    <form method="get" class="filters no-print">
      <select class="input" id="split" name="split" data-auto-submit aria-label="เลือกชุดข้อมูล" style="max-width:280px">
        <?php foreach ($splitLabels as $key => $label): ?>
          <option value="<?= e($key) ?>"<?= selected($key, $split) ?>><?= e($label) ?></option>
        <?php endforeach; ?>
      </select>
    </form>
  </div>
  <div class="card-body tight">
    <div class="table-wrap">
      <table class="tbl">
        <thead><tr>
          <th>รหัสสมมติ</th><th>ชุดข้อมูล</th>
          <th class="t-center">งานไม่ส่ง</th><th class="t-center">ส่งช้า</th><th class="t-center">ครบกำหนดใน 7 วัน</th>
          <th class="t-center">ค่าทำนาย PHP</th><th class="t-center">ระดับ</th><th>ผลจำลองในอนาคต</th>
          <th class="no-print col-act"></th>
        </tr></thead>
        <tbody>
        <?php foreach ($selected as $case): $row = $case['row']; $risk = risk_ml_assess($row, $model); ?>
          <tr>
            <td class="t-strong"><?= e($row['synthetic_id']) ?></td>
            <td class="t-small t-muted"><?= e($splitNames[$row['split']] ?? $row['split']) ?></td>
            <td class="t-center"><?= (int)$row['missing_count'] ?></td>
            <td class="t-center"><?= (int)$row['late_count'] ?></td>
            <td class="t-center"><?= (int)$row['due_soon_count'] ?></td>
            <td class="t-center"><?= $risk['score'] !== null ? number_format($risk['score'], 2) . '%' : '—' ?></td>
            <td class="t-center"><?= risk_level_badge($risk['level']) ?></td>
            <td><?= $row['missed_new_deadline_next_7d']
                    ? '<span class="badge badge-danger">มีงานส่งไม่ทัน</span>'
                    : '<span class="badge badge-success">ไม่มีงานส่งไม่ทัน</span>' ?></td>
            <td class="no-print col-act">
              <a class="btn btn-sm btn-primary" href="<?= e(url('teacher/risk_coach.php?demo=' . $row['synthetic_id'])) ?>">AI Coach</a>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?= pager_html($pg) ?>
  </div>
</div>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
