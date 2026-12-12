<?php
/**
 * ครู — ผลการช่วยเหลือ
 *
 * ตอบคำถามที่ระบบเตือนล่วงหน้าทั่วไปตอบไม่ได้: เตือนแล้วเกิดอะไรขึ้นต่อ
 * แสดงกรวย เตือน → ครูเห็น → เปิด AI Coach → บันทึกช่วยเหลือ → ผลหลังติดตาม
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/risk_engine.php';

$me = require_grader();
$teacherId = (int)$me['id'];
$followupReady = risk_followup_ready();
$model = risk_model();

// ปิดงานติดตามที่ครบกำหนดก่อนแสดงผล ไม่งั้นตัวเลขในหน้านี้จะช้ากว่าความจริงหนึ่งรอบ
if ($followupReady) {
    risk_process_followups($teacherId, 50);
}

// ช่วงวันที่ — ค่าเริ่มต้นคือ 30 วันล่าสุด
$today = date('Y-m-d');
$from = (string)input('from', 'GET', '');
$to = (string)input('to', 'GET', '');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $from)) {
    $from = date('Y-m-d', strtotime('-29 days'));
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $to)) {
    $to = $today;
}
if ($from > $to) {
    [$from, $to] = [$to, $from];
}

$funnel = $followupReady ? risk_funnel($teacherId, $from, $to) : ['flagged' => 0, 'seen' => 0, 'coached' => 0, 'intervened' => 0];
$outcomes = $followupReady ? risk_outcome_counts($teacherId, $from, $to) : [];

$rows = [];
$pending = [];
if ($followupReady) {
    $st = db()->prepare(
        'SELECT i.*, st.student_code, st.prefix, st.first_name, st.last_name,
                st.class_level, st.room, s.subject_code
           FROM interventions i
           JOIN students st ON st.id = i.student_id
           LEFT JOIN subjects s ON s.id = i.subject_id
          WHERE i.recorded_by = ? AND DATE(i.created_at) BETWEEN ? AND ?
          ORDER BY i.created_at DESC'
    );
    $st->execute([$teacherId, $from, $to]);
    foreach ($st->fetchAll() as $row) {
        if ($row['outcome_status'] === 'pending') {
            $pending[] = $row;
        } else {
            $rows[] = $row;
        }
    }
}

$pg = paginate(count($rows), 25);
$displayRows = array_slice($rows, $pg['offset'], $pg['per']);

// อัตราการทำตาม — ตัวส่วนคือขั้นก่อนหน้าเสมอ จะได้อ่านเป็นกรวยได้จริง
$measured = $outcomes ? array_sum($outcomes) - ($outcomes['pending'] ?? 0) : 0;
$improved = $outcomes['improved'] ?? 0;

$pageTitle = 'ผลการช่วยเหลือ';
$pageSubtitle = 'ติดตามว่าหลังระบบเตือนแล้ว ครูลงมือกับใคร และงานค้างลดลงหรือไม่';
$activeNav = 'followup';
$pageActions = '<a class="btn btn-light" href="' . e(url('teacher/risk.php')) . '">กลับหน้าคัดกรอง</a>';
require __DIR__ . '/../includes/header.php';
?>

<?php if (!$followupReady): ?>
<div class="alert alert-warning">
  <strong>ยังไม่ได้เปิดวงจรติดตามผล</strong><br>
  ให้นำเข้าไฟล์ <code>database/upgrade_ai2.sql</code> ผ่าน phpMyAdmin หนึ่งครั้ง แล้วเปิดหน้านี้ใหม่
</div>
<?php else: ?>

<div class="alert alert-info">
  ตัวเลขในหน้านี้เป็นการสังเกตก่อน/หลัง ไม่ใช่การพิสูจน์ว่าการช่วยเหลือเป็นสาเหตุที่ทำให้งานค้างลดลง
  เพราะไม่มีกลุ่มเปรียบเทียบ นักเรียนอาจส่งงานเองอยู่แล้วโดยไม่เกี่ยวกับการติดตามของครู
</div>

<div class="card no-print">
  <div class="card-body">
    <form method="get" class="filters">
      <div class="field">
        <label for="from">ตั้งแต่วันที่</label>
        <input class="input" id="from" name="from" type="date" value="<?= e($from) ?>" max="<?= e($today) ?>">
      </div>
      <div class="field">
        <label for="to">ถึงวันที่</label>
        <input class="input" id="to" name="to" type="date" value="<?= e($to) ?>" max="<?= e($today) ?>">
      </div>
      <div class="field">
        <label>&nbsp;</label>
        <button class="btn btn-primary" type="submit">ดูผล</button>
      </div>
    </form>
  </div>
</div>

<div class="card">
  <div class="card-head"><h2>กรวยการติดตาม<span class="sub">นับเป็นจำนวนนักเรียนที่ไม่ซ้ำกันในช่วงที่เลือก</span></h2></div>
  <div class="card-body">
    <?php
    $steps = [
        ['label' => 'ระบบประเมินว่าควรติดตาม', 'value' => $funnel['flagged'], 'hint' => 'ระดับควรติดตามหรือเสี่ยงสูง'],
        ['label' => 'ครูเปิดดูจริง', 'value' => $funnel['seen'], 'hint' => 'อยู่ในหน้าที่ครูเปิด ไม่ใช่แค่ถูกคำนวณไว้'],
        ['label' => 'เปิด AI Coach', 'value' => $funnel['coached'], 'hint' => 'ดูแผนช่วยเหลือรายบุคคล'],
        ['label' => 'บันทึกการช่วยเหลือ', 'value' => $funnel['intervened'], 'hint' => 'ลงมือแล้วจริง'],
    ];
    $top = max(1, (int)$funnel['flagged']);
    ?>
    <?php if ($top <= 1 && !$funnel['flagged']): ?>
      <div class="empty"><strong>ยังไม่มีข้อมูลในช่วงที่เลือก</strong>
        ระบบจะเริ่มเก็บเมื่อคุณเปิดหน้าคัดกรองความเสี่ยง</div>
    <?php else: ?>
    <div class="funnel">
      <?php foreach ($steps as $i => $step):
          $pct = $top > 0 ? round($step['value'] * 100 / $top) : 0;
          $prev = $i > 0 ? (int)$steps[$i - 1]['value'] : null; ?>
      <div class="funnel-step">
        <div class="funnel-head">
          <strong><?= e($step['label']) ?></strong>
          <span><?= number_format($step['value']) ?> คน<?php
            if ($prev !== null && $prev > 0): ?> · <?= round($step['value'] * 100 / $prev) ?>% ของขั้นก่อน<?php
            endif; ?></span>
        </div>
        <div class="funnel-track"><i style="width:<?= max($step['value'] > 0 ? 2 : 0, $pct) ?>%"></i></div>
        <div class="hint"><?= e($step['hint']) ?></div>
      </div>
      <?php endforeach; ?>
    </div>
    <p class="privacy-note">บันทึกแบบสรุปรายวัน หนึ่งคนต่อหนึ่งวันนับครั้งเดียว ไม่ได้เก็บว่าครูเปิดดูเวลาใดบ้าง
      ตัวเลข “ครูเปิดดูจริง” นับเฉพาะแถวที่แสดงในหน้าที่เปิด ถ้ามีหลายหน้าและครูดูหน้าแรกอย่างเดียว
      คนที่อยู่หน้าถัดไปจะไม่ถูกนับว่าเห็น</p>
    <?php endif; ?>
  </div>
</div>

<div class="grid grid-4" style="margin-bottom:20px">
  <div class="stat"><div class="stat-ico ic-green"><?= icon('check') ?></div>
    <div><div class="v"><?= (int)($outcomes['improved'] ?? 0) ?></div><div class="l">งานค้างลดลง</div></div></div>
  <div class="stat"><div class="stat-ico ic-cyan"><?= icon('pulse') ?></div>
    <div><div class="v"><?= (int)($outcomes['unchanged'] ?? 0) ?></div><div class="l">ยังเท่าเดิม</div></div></div>
  <div class="stat"><div class="stat-ico ic-red"><?= icon('alert') ?></div>
    <div><div class="v"><?= (int)($outcomes['worsened'] ?? 0) ?></div><div class="l">งานค้างเพิ่มขึ้น</div></div></div>
  <div class="stat"><div class="stat-ico ic-orange"><?= icon('help') ?></div>
    <div><div class="v"><?= (int)($outcomes['pending'] ?? 0) ?></div><div class="l">รอครบกำหนดติดตาม</div></div></div>
</div>

<?php if ($measured > 0): ?>
<div class="alert alert-success">
  วัดผลแล้ว <?= number_format($measured) ?> รายการ · งานค้างลดลง <?= number_format($improved) ?> รายการ
  (<?= round($improved * 100 / $measured) ?>%)
</div>
<?php endif; ?>

<?php if ($pending): ?>
<div class="card">
  <div class="card-head"><h2>รอครบกำหนดติดตาม<span class="sub"><?= count($pending) ?> รายการ</span></h2></div>
  <div class="card-body tight">
    <div class="table-wrap">
      <table class="tbl">
        <thead><tr>
          <th>นักเรียน</th><th>วิธีช่วยเหลือ</th><th>บันทึกเมื่อ</th>
          <th>ครบกำหนด</th><th class="t-center">งานค้างตอนเริ่ม</th><th class="no-print col-act"></th>
        </tr></thead>
        <tbody>
        <?php foreach ($pending as $row): ?>
          <tr>
            <td><strong><?= e(student_name($row)) ?></strong><br>
              <span class="t-small t-muted"><?= e($row['student_code']) ?><?= $row['subject_code'] ? ' · ' . e($row['subject_code']) : ' · ทุกรายวิชา' ?></span></td>
            <td class="t-small"><?= e(risk_intervention_label((string)$row['intervention_type'])) ?></td>
            <td class="t-small"><?= e(thai_date((string)$row['created_at'], false)) ?></td>
            <td class="t-small"><?= e(thai_date((string)$row['follow_up_due_at'], false)) ?>
              <?= strtotime((string)$row['follow_up_due_at']) <= time() ? '<br><span class="badge badge-warning">กำลังรอวัดผล</span>' : '' ?></td>
            <td class="t-center"><?= $row['baseline_overdue_missing'] === null ? '—' : (int)$row['baseline_overdue_missing'] ?></td>
            <td class="no-print col-act">
              <a class="btn btn-sm btn-light" href="<?= e(url('teacher/risk_history.php?student=' . (int)$row['student_id'])) ?>">ประวัติ</a>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
<?php endif; ?>

<div class="card">
  <div class="card-head"><h2>ผลที่วัดแล้ว<span class="sub"><?= count($rows) ?> รายการ · เทียบก่อน/หลังจากค่าที่บันทึกไว้ตอนเริ่ม</span></h2></div>
  <div class="card-body tight">
    <?php if (!$rows): ?>
      <div class="empty"><strong>ยังไม่มีรายการที่วัดผลแล้วในช่วงนี้</strong>
        ผลจะปรากฏเมื่อครบกำหนดติดตามของแต่ละรายการ</div>
    <?php else: ?>
    <div class="table-wrap">
      <table class="tbl">
        <thead><tr>
          <th>นักเรียน</th><th>วิธีช่วยเหลือ</th><th class="t-center">ผล</th>
          <th class="t-center">งานค้าง ก่อน → หลัง</th><th class="t-center">ปิดได้</th>
          <th class="t-center"><?= $model ? 'ค่าทำนาย ก่อน → หลัง' : 'คะแนน ก่อน → หลัง' ?></th>
          <th>วัดเมื่อ</th><th class="no-print col-act"></th>
        </tr></thead>
        <tbody>
        <?php foreach ($displayRows as $row):
            $base = $row['baseline_overdue_missing'];
            $after = $row['follow_up_overdue_missing'];
            $resolved = $row['resolved_count'];
            $lag = $row['follow_up_lag_hours']; ?>
          <tr>
            <td><strong><?= e(student_name($row)) ?></strong><br>
              <span class="t-small t-muted"><?= e($row['student_code']) ?><?= $row['subject_code'] ? ' · ' . e($row['subject_code']) : ' · ทุกรายวิชา' ?></span></td>
            <td class="t-small"><?= e(risk_intervention_label((string)$row['intervention_type'])) ?></td>
            <td class="t-center"><?= risk_outcome_badge((string)$row['outcome_status']) ?></td>
            <td class="t-center"><?= $base === null || $after === null ? '—' : (int)$base . ' → ' . (int)$after ?></td>
            <td class="t-center"><?= $resolved === null ? '—' : ((int)$resolved > 0 ? '+' . (int)$resolved : (int)$resolved) ?></td>
            <td class="t-center"><?php
              if ($row['baseline_risk_score'] === null || $row['follow_up_risk_score'] === null) {
                  echo '—';
              } else {
                  echo e(num((float)$row['baseline_risk_score'])) . ($model ? '%' : '')
                     . ' → ' . e(num((float)$row['follow_up_risk_score'])) . ($model ? '%' : '');
              } ?></td>
            <td class="t-small"><?= $row['followed_up_at'] ? e(thai_date((string)$row['followed_up_at'], false)) : '—' ?>
              <?php if ($lag !== null && (int)$lag >= 24): ?>
                <br><span class="t-muted">ช้ากว่ากำหนด <?= (int)round((int)$lag / 24) ?> วัน</span>
              <?php endif; ?></td>
            <td class="no-print col-act">
              <a class="btn btn-sm btn-light" href="<?= e(url('teacher/risk_history.php?student=' . (int)$row['student_id'])) ?>">ประวัติ</a>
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

<div class="card">
  <div class="card-head"><h2>อ่านตัวเลขนี้อย่างไร</h2></div>
  <div class="card-body">
    <div class="legend-grid">
      <div class="legend-item"><span class="badge badge-success">งานค้างลดลง</span>
        <span>งานที่ไม่ส่งและเลยกำหนดลดลงอย่างน้อยหนึ่งชิ้น หรือค่าทำนายลดลงตั้งแต่ <?= e(num(RISK_FOLLOW_UP_MARGIN)) ?> จุด</span></div>
      <div class="legend-item"><span class="badge badge-info">ยังเท่าเดิม</span>
        <span>จำนวนงานค้างเท่าเดิมและค่าทำนายเปลี่ยนน้อยกว่าเกณฑ์</span></div>
      <div class="legend-item"><span class="badge badge-danger">งานค้างเพิ่มขึ้น</span>
        <span>มีงานไม่ส่งเลยกำหนดเพิ่ม หรือค่าทำนายสูงขึ้นตั้งแต่ <?= e(num(RISK_FOLLOW_UP_MARGIN)) ?> จุด</span></div>
      <div class="legend-item"><span class="badge badge-muted">ข้อมูลไม่พอเทียบ</span>
        <span>นักเรียนถูกถอนออกจากรายวิชา หรือบันทึกไว้ก่อนเปิดระบบติดตาม</span></div>
    </div>
    <p class="privacy-note">เกณฑ์ <?= e(num(RISK_FOLLOW_UP_MARGIN)) ?> จุดร้อยละตั้งไว้เพื่อกันการแกว่งเล็กน้อย
      ยังไม่ได้ผ่านการตรวจสอบเชิงการศึกษา</p>
    <p class="privacy-note">ถ้าคอลัมน์ “วัดเมื่อ” ขึ้นว่าช้ากว่ากำหนดบ่อย ๆ แปลว่าเซิร์ฟเวอร์ยังไม่ได้ตั้ง cron
      ให้รัน <code>tools/run_followups.php</code> ระบบจะวัดตอนมีคนเปิดหน้าแทน ซึ่งช้ากว่ากำหนดจริง</p>
  </div>
</div>

<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
