<?php
/** ครู — วิเคราะห์ความเสี่ยงการส่งงานและบันทึกการช่วยเหลือ */
declare(strict_types=1);
require_once __DIR__ . '/../includes/risk_engine.php';

$me = require_grader();
$teacherId = (int)$me['id'];
$mySubjects = subjects_for_teacher($teacherId, false);
$subjectIds = array_map('intval', array_column($mySubjects, 'id'));
$subjectSel = (int)(is_post() ? input('subject_id', 'POST', 0) : input('subject', 'GET', 0));
if ($subjectSel < 0 || ($subjectSel > 0 && !in_array($subjectSel, $subjectIds, true))) {
    http_response_code(403);
    require __DIR__ . '/../includes/forbidden.php';
    exit;
}

$schemaReady = risk_schema_ready();
$followupReady = risk_followup_ready();
$model = risk_model();

// ปิดงานติดตามที่ครบกำหนดทีละน้อยระหว่างที่ครูใช้งาน เผื่อโรงเรียนไม่ได้ตั้ง cron
// (ถ้าตั้ง cron ไว้ ตัวนี้จะไม่เจออะไรให้ทำและจบทันที)
if ($followupReady) {
    risk_process_followups($teacherId, 25);
}

if (is_post() && $schemaReady) {
    csrf_verify();
    $action = (string)input('action');

    if ($action === 'capacity' && $followupReady) {
        set_teacher_weekly_capacity($teacherId, (int)input('weekly_capacity'));
        flash('success', 'บันทึกจำนวนนักเรียนที่ตามไหวต่อสัปดาห์แล้ว');
        redirect('teacher/risk.php' . ($subjectSel ? '?subject=' . $subjectSel : ''));
    }

    if ($action === 'snapshot') {
        $rowsToSave = risk_build_rows($teacherId, $subjectSel);
        db()->beginTransaction();
        try {
            $saved = $skipped = 0;
            foreach ($rowsToSave as $row) {
                if ($row['risk']['score'] === null) { $skipped++; continue; }
                risk_save_snapshot($teacherId, $subjectSel, $row);
                $saved++;
            }
            db()->commit();
            flash('success', 'บันทึกผล ' . $saved . ' คน · ยังไม่ประเมิน ' . $skipped . ' คน');
        } catch (Throwable $ex) {
            db()->rollBack();
            error_log('Risk snapshot failed: ' . $ex->getMessage());
            flash('danger', 'บันทึกผลประเมินไม่สำเร็จ กรุณาลองใหม่');
        }
        redirect('teacher/risk.php' . ($subjectSel ? '?subject=' . $subjectSel : ''));
    }

    if ($action === 'intervention') {
        $studentId = (int)input('student_id');
        $type = (string)input('intervention_type');
        $note = mb_substr(trim((string)input('note')), 0, 1000);
        $outcome = mb_substr(trim((string)input('outcome')), 0, 500);
        $allowedTypes = ['reminder', 'planning', 'consultation', 'parent_contact', 'other'];

        $check = db()->prepare(
            'SELECT COUNT(*) FROM enrollments e JOIN subjects s ON s.id = e.subject_id
             JOIN students st ON st.id = e.student_id
             WHERE e.student_id = ? AND s.teacher_id = ? AND s.is_active = 1 AND st.is_active = 1'
             . ($subjectSel ? ' AND s.id = ?' : '')
        );
        $check->execute($subjectSel ? [$studentId, $teacherId, $subjectSel] : [$studentId, $teacherId]);
        if (!$check->fetchColumn() || !in_array($type, $allowedTypes, true)) {
            flash('danger', 'ข้อมูลการช่วยเหลือไม่ถูกต้อง หรือคุณไม่มีสิทธิ์');
        } else {
            $pred = db()->prepare(
                'SELECT id FROM risk_predictions
                 WHERE student_id = ? AND generated_by = ?
                   AND scope_subject_id <=> ?
                 ORDER BY predicted_at DESC, id DESC LIMIT 1'
            );
            $pred->execute([$studentId, $teacherId, $subjectSel ?: null]);
            $predictionId = $pred->fetchColumn() ?: null;

            if (!$followupReady) {
                $st = db()->prepare(
                    'INSERT INTO interventions
                        (student_id, prediction_id, recorded_by, intervention_type, note, outcome)
                     VALUES (?,?,?,?,?,?)'
                );
                $st->execute([
                    $studentId, $predictionId, $teacherId, $type,
                    $note !== '' ? $note : null, $outcome !== '' ? $outcome : null,
                ]);
                flash('success', 'บันทึกการช่วยเหลือนักเรียนเรียบร้อยแล้ว');
            } else {
                // เก็บสภาพ ณ วินาทีที่ครูกดบันทึกไว้เป็นจุดตั้งต้น
                // ถ้าไม่เก็บตอนนี้ จะเทียบก่อน/หลังไม่ได้เลย เพราะข้อมูลเดิมถูกทับไปแล้ว
                $days = (int)input('follow_up_days');
                $days = in_array($days, [3, 7, 14], true) ? $days : RISK_FOLLOW_UP_DAYS;

                $baseRows = risk_feature_rows($teacherId, $subjectSel, $studentId);
                $baseRisk = $baseRows ? risk_assess($baseRows[0]) : null;

                $st = db()->prepare(
                    'INSERT INTO interventions
                        (student_id, subject_id, prediction_id, recorded_by, intervention_type,
                         note, outcome,
                         baseline_risk_score, baseline_risk_level,
                         baseline_missing, baseline_overdue_missing, baseline_late,
                         follow_up_days, follow_up_due_at)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?, DATE_ADD(NOW(), INTERVAL ' . $days . ' DAY))'
                );
                $st->execute([
                    $studentId,
                    $subjectSel > 0 ? $subjectSel : null,
                    $predictionId,
                    $teacherId,
                    $type,
                    $note !== '' ? $note : null,
                    $outcome !== '' ? $outcome : null,
                    $baseRisk['score'] ?? null,
                    $baseRisk['level'] ?? null,
                    $baseRows ? (int)$baseRows[0]['missing_count'] : null,
                    $baseRows ? (int)$baseRows[0]['overdue_missing_count'] : null,
                    $baseRows ? (int)$baseRows[0]['late_count'] : null,
                    $days,
                ]);

                risk_mark_alert_step(
                    $teacherId,
                    $studentId,
                    $subjectSel,
                    'intervened',
                    $baseRisk['level'] ?? null,
                    isset($baseRisk['score']) ? (float)$baseRisk['score'] : null
                );
                flash('success', 'บันทึกการช่วยเหลือแล้ว ระบบจะติดตามผลอัตโนมัติในอีก ' . $days . ' วัน');
            }
        }
        $qs = $subjectSel ? '?subject=' . $subjectSel . '&student=' . $studentId : '?student=' . $studentId;
        redirect('teacher/risk.php' . $qs . '#intervention');
    }
}

$rows = $schemaReady ? risk_build_rows($teacherId, $subjectSel) : [];
$summary = ['high' => 0, 'medium' => 0, 'low' => 0, 'unknown' => 0];
foreach ($rows as $row) {
    $summary[$row['risk']['level']]++;
}

$lastSnapshot = null;
$interventionMap = [];
if ($schemaReady) {
    $st = db()->prepare('SELECT MAX(predicted_at) FROM risk_predictions
        WHERE generated_by = ? AND scope_subject_id <=> ? AND model_version = ?');
    $st->execute([$teacherId, $subjectSel ?: null, $model['model_version'] ?? RISK_MODEL_VERSION]);
    $lastSnapshot = $st->fetchColumn() ?: null;

    $st = db()->prepare(
        'SELECT i.student_id, COUNT(*) AS total, MAX(i.created_at) AS last_at
         FROM interventions i WHERE i.recorded_by = ? GROUP BY i.student_id'
    );
    $st->execute([$teacherId]);
    foreach ($st->fetchAll() as $it) {
        $interventionMap[(int)$it['student_id']] = $it;
    }
}

$selectedStudentId = (int)(input('student', 'GET') ?? 0);
$selectedStudent = null;
foreach ($rows as $row) {
    if ((int)$row['id'] === $selectedStudentId) {
        $selectedStudent = $row;
        break;
    }
}
$pg = paginate(count($rows), 50);
$displayRows = array_slice($rows, $pg['offset'], $pg['per']);

// รายชื่อที่ควรตามสัปดาห์นี้ตามเวลาที่ครูมีจริง และบันทึกว่าวันนี้เตือนใครบ้าง
$capacity = 0;
$helpedThisWeek = [];
$focusRows = [];
if ($followupReady) {
    $capacity = teacher_weekly_capacity($teacherId);
    $helpedThisWeek = risk_helped_this_week($teacherId);
    $focusRows = risk_focus_list($rows, $capacity, $helpedThisWeek);

    $flagged = array_values(array_filter(
        $rows,
        static fn(array $r): bool => in_array($r['risk']['level'], ['high', 'medium'], true)
    ));
    risk_log_alerts($teacherId, $subjectSel, $flagged, array_column($displayRows, 'id'));
}

$pageTitle = 'วิเคราะห์ความเสี่ยง';
$pageSubtitle = 'คัดกรองนักเรียนที่ควรติดตาม พร้อมแสดงเหตุผลและบันทึกผลการช่วยเหลือ';
$activeNav = 'risk';
$pageActions = '<a class="btn btn-light" href="' . e(url('teacher/risk_demo.php')) . '">ทดลองด้วยข้อมูลสังเคราะห์</a>';
if ($schemaReady) {
    $pageActions .= '<form method="post">' . csrf_field()
        . '<input type="hidden" name="action" value="snapshot">'
        . '<input type="hidden" name="subject_id" value="' . $subjectSel . '">'
        . '<button class="btn btn-primary" type="submit">ประเมินและบันทึกผล</button></form>';
}
require __DIR__ . '/../includes/header.php';
?>

<?php if (!$schemaReady): ?>
<div class="alert alert-warning">
  <strong>ฐานข้อมูลยังไม่มีตารางสำหรับระบบวิเคราะห์ความเสี่ยง</strong><br>
  ให้นำเข้าไฟล์ <code>database/upgrade_ai.sql</code> ผ่าน phpMyAdmin หนึ่งครั้ง แล้วเปิดหน้านี้ใหม่
</div>
<?php else: ?>

<div class="alert alert-info">
  <?php if ($model): ?>
    <strong>AI สาธิต — ฝึกจากข้อมูลสังเคราะห์ <?= number_format($model['dataset']['rows']) ?> รายการ</strong><br>
    ทำนายโอกาสมีงานใหม่ส่งไม่ทันใน 7 วันถัดไป ผลที่แสดงกับนักเรียนในระบบเป็นการทดลอง
    ยังไม่ได้ยืนยันความแม่นยำด้วยข้อมูลนักเรียนจริง คำแนะนำให้ครูพิจารณามาจากกฎประกอบ
  <?php else: ?>
    <strong>โหมดกฎเดิม — โมเดล AI ไม่พร้อมใช้งาน</strong><br>
    กำลังใช้ <?= e(RISK_MODEL_VERSION) ?> คะแนน 0–100 เป็นคะแนนตามเกณฑ์ ไม่ใช่ความน่าจะเป็นจากโมเดล
  <?php endif; ?>
  <?= $lastSnapshot ? '<br>บันทึกผลประเมินล่าสุด: ' . e(thai_date((string)$lastSnapshot)) : '' ?>
</div>

<?php if (!$followupReady): ?>
<div class="alert alert-warning">
  <strong>ยังไม่ได้เปิดวงจรติดตามผลการช่วยเหลือ</strong><br>
  ให้นำเข้าไฟล์ <code>database/upgrade_ai2.sql</code> ผ่าน phpMyAdmin หนึ่งครั้ง
  ระบบจึงจะเก็บได้ว่าหลังครูเข้าไปช่วยแล้วงานค้างลดลงจริงหรือไม่
</div>
<?php endif; ?>

<div class="card no-print">
  <div class="card-body">
    <form method="get" class="filters">
      <div class="field">
        <label for="subject">ขอบเขตการประเมิน</label>
        <select class="input" id="subject" name="subject" data-auto-submit style="min-width:280px">
          <option value="0">— ทุกรายวิชาที่ฉันสอน —</option>
          <?php foreach ($mySubjects as $sub): ?>
            <option value="<?= (int)$sub['id'] ?>"<?= selected($sub['id'], $subjectSel) ?>>
              <?= e($sub['subject_code'] . ' — ' . $sub['subject_name'] . ' (' . $sub['class_level'] . '/' . $sub['room'] . ')') ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
    </form>
  </div>
</div>

<div class="grid grid-4" style="margin-bottom:20px">
  <div class="stat"><div class="stat-ico ic-red"><?= icon('alert') ?></div><div><div class="v"><?= $summary['high'] ?></div><div class="l">เสี่ยงสูง</div></div></div>
  <div class="stat"><div class="stat-ico ic-orange"><?= icon('alert') ?></div><div><div class="v"><?= $summary['medium'] ?></div><div class="l">ควรติดตาม</div></div></div>
  <div class="stat"><div class="stat-ico ic-green"><?= icon('check') ?></div><div><div class="v"><?= $summary['low'] ?></div><div class="l">ค่าทำนายต่ำ</div></div></div>
  <div class="stat"><div class="stat-ico ic-blue"><?= icon('help') ?></div><div><div class="v"><?= $summary['unknown'] ?></div><div class="l">ยังไม่ประเมิน</div></div></div>
</div>

<?php if ($followupReady): ?>
<div class="card">
  <div class="card-head">
    <h2>ควรตามสัปดาห์นี้<span class="sub">คัดจากค่าทำนายสูงสุด เท่าจำนวนที่คุณตามไหว ไม่นับคนที่ตามไปแล้ว</span></h2>
    <form method="post" class="filters no-print">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="capacity">
      <input type="hidden" name="subject_id" value="<?= $subjectSel ?>">
      <label for="weekly_capacity" class="t-small">ตามไหวสัปดาห์ละ</label>
      <input class="input" id="weekly_capacity" name="weekly_capacity" type="number"
             min="0" max="50" value="<?= $capacity ?>" style="max-width:90px">
      <button class="btn btn-light" type="submit">บันทึก</button>
    </form>
  </div>
  <div class="card-body tight">
    <?php if ($capacity < 1): ?>
      <div class="empty"><strong>ยังไม่ได้ตั้งจำนวนที่ตามไหว</strong>ใส่ตัวเลขด้านบนเพื่อให้ระบบคัดรายชื่อให้</div>
    <?php elseif (!$focusRows): ?>
      <div class="empty"><strong>สัปดาห์นี้ตามครบแล้ว</strong>
        ไม่มีนักเรียนระดับควรติดตามหรือเสี่ยงสูงที่ยังไม่ได้บันทึกการช่วยเหลือ
        <?= $helpedThisWeek ? ' · ตามไปแล้ว ' . count($helpedThisWeek) . ' คน' : '' ?></div>
    <?php else: ?>
    <div class="table-wrap">
      <table class="tbl">
        <thead><tr>
          <th class="t-center">ลำดับ</th><th>นักเรียน</th><th class="t-center">ระดับ</th>
          <th class="t-center"><?= $model ? 'ค่าทำนาย' : 'คะแนน' ?></th>
          <th class="t-center">ไม่ส่ง</th><th class="cell-wrap">เหตุผลหลัก</th>
          <th class="no-print col-act"></th>
        </tr></thead>
        <tbody>
        <?php foreach ($focusRows as $i => $row): $risk = $row['risk']; ?>
          <tr>
            <td class="t-center t-strong"><?= $i + 1 ?></td>
            <td><strong><?= e(student_name($row)) ?></strong><br>
              <span class="t-small t-muted"><?= e($row['student_code']) ?> · <?= e($row['class_level'] . '/' . $row['room']) ?></span></td>
            <td class="t-center"><?= risk_level_badge($risk['level']) ?></td>
            <td class="t-center"><?= $risk['score'] === null ? '—' : e(num((float)$risk['score'])) . ($model ? '%' : '') ?></td>
            <td class="t-center"><?= (int)$row['missing_count'] ?></td>
            <td class="cell-wrap t-small"><?= e($risk['reasons'][0] ?? '—') ?></td>
            <td class="no-print col-act"><div class="btn-group">
              <a class="btn btn-sm btn-primary" href="<?= e(url('teacher/risk.php?' . ($subjectSel ? 'subject=' . $subjectSel . '&' : '') . 'student=' . (int)$row['id'] . '#intervention')) ?>">บันทึกช่วยเหลือ</a>
            </div></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<?php if ($selectedStudent): ?>
<div class="card" id="intervention">
  <div class="card-head"><h2>บันทึกการช่วยเหลือ — <?= e(student_name($selectedStudent)) ?></h2></div>
  <div class="card-body">
    <?php if ($selectedStudent['risk']['recommendations']): ?>
      <div class="alert alert-info">
        <strong>ข้อเสนอให้ครูพิจารณา</strong>
        <ul class="alert-list">
          <?php foreach ($selectedStudent['risk']['recommendations'] as $advice): ?>
            <li><?= e($advice) ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php endif; ?>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="intervention">
      <input type="hidden" name="student_id" value="<?= (int)$selectedStudent['id'] ?>">
      <input type="hidden" name="subject_id" value="<?= $subjectSel ?>">
      <div class="form-row">
        <div class="field">
          <label for="intervention_type">วิธีช่วยเหลือ</label>
          <select class="input" id="intervention_type" name="intervention_type" required>
            <option value="reminder">แจ้งเตือนนักเรียน</option>
            <option value="planning">ช่วยวางแผนส่งงาน</option>
            <option value="consultation">นัดให้คำปรึกษา</option>
            <option value="parent_contact">ติดต่อผู้ปกครอง</option>
            <option value="other">วิธีอื่น</option>
          </select>
        </div>
        <div class="field">
          <label for="outcome">ผลเบื้องต้น (ถ้ามี)</label>
          <input class="input" id="outcome" name="outcome" maxlength="500" placeholder="เช่น นักเรียนรับทราบและนัดส่งวันศุกร์">
        </div>
        <?php if ($followupReady): ?>
        <div class="field">
          <label for="follow_up_days">ติดตามผลอีกครั้งใน</label>
          <select class="input" id="follow_up_days" name="follow_up_days">
            <option value="3">3 วัน</option>
            <option value="7" selected>7 วัน (เท่าช่วงที่โมเดลทำนาย)</option>
            <option value="14">14 วัน</option>
          </select>
          <div class="hint">ระบบจะวัดงานค้างและค่าทำนายซ้ำเองเมื่อครบกำหนด</div>
        </div>
        <?php endif; ?>
      </div>
      <div class="field">
        <label for="note">รายละเอียด</label>
        <textarea class="input" id="note" name="note" maxlength="1000" placeholder="บันทึกสิ่งที่ครูดำเนินการ โดยหลีกเลี่ยงข้อมูลส่วนบุคคลที่ไม่จำเป็น"></textarea>
      </div>
      <div class="btn-group">
        <button class="btn btn-primary" type="submit">บันทึกการช่วยเหลือ</button>
        <a class="btn btn-light" href="<?= e(url('teacher/risk.php' . ($subjectSel ? '?subject=' . $subjectSel : ''))) ?>">ยกเลิก</a>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<div class="card">
  <div class="card-head"><h2>ผลคัดกรอง<span class="sub"><?= count($rows) ?> คน เรียงตามระดับความเสี่ยง</span></h2></div>
  <div class="card-body tight">
    <?php if (!$rows): ?>
      <?php if ($subjectSel): ?>
        <div class="empty"><strong>ไม่พบนักเรียนในรายวิชาที่เลือก</strong>
          ลองเลือกรายวิชาอื่น หรือดูภาพรวมทุกรายวิชาที่คุณสอน
          <div style="margin-top:14px">
            <a class="btn btn-light" href="<?= e(url('teacher/risk.php')) ?>">ล้างตัวกรอง</a>
          </div>
        </div>
      <?php else: ?>
        <div class="empty"><strong>ยังไม่มีข้อมูลนักเรียน</strong>ตรวจสอบการลงทะเบียนและรายการงานในรายวิชาของคุณ</div>
      <?php endif; ?>
    <?php else: ?>
    <div class="table-wrap">
      <table class="tbl">
        <thead><tr>
          <th>นักเรียน</th><th class="t-center">ระดับ</th><th><?= $model ? 'ค่าทำนาย AI (สาธิต)' : 'คะแนนตามกฎ' ?></th>
          <th>เหตุผล</th><th class="t-center">ไม่ส่ง</th><th class="t-center">ส่งช้า</th>
          <th class="t-center">คะแนนเฉลี่ย</th><th>การช่วยเหลือ</th><th class="no-print col-act"></th>
        </tr></thead>
        <tbody>
        <?php foreach ($displayRows as $row): $risk = $row['risk']; $it = $interventionMap[(int)$row['id']] ?? null; ?>
          <tr>
            <td><strong><?= e(student_name($row)) ?></strong><br><span class="t-small t-muted"><?= e($row['student_code']) ?> · <?= e($row['class_level'] . '/' . $row['room']) ?></span></td>
            <td class="t-center"><?= risk_level_badge($risk['level']) ?></td>
            <td>
              <?php if ($risk['score'] === null): ?><span class="t-muted">—</span><?php else: ?>
              <div class="bar-row"><div class="bar"><i class="risk-<?= e($risk['level']) ?>" style="width:<?= (float)$risk['score'] ?>%"></i></div><span class="pct"><?= e(num((float)$risk['score'])) ?><?= $model ? '%' : '/100' ?></span></div>
              <?php endif; ?>
            </td>
            <td class="cell-wrap t-small"><?= e(implode(' · ', $risk['reasons'])) ?></td>
            <td class="t-center"><?= (int)$row['missing_count'] ?></td>
            <td class="t-center"><?= (int)$row['late_count'] ?></td>
            <td class="t-center"><?= $risk['features']['average_percent'] !== null ? e((string)$risk['features']['average_percent']) . '%' : '—' ?></td>
            <td class="t-small">
              <?= $it ? (int)$it['total'] . ' ครั้ง<br><span class="t-muted">ล่าสุด ' . e(thai_date($it['last_at'], false)) . '</span>' : '<span class="t-muted">ยังไม่มี</span>' ?>
            </td>
            <td class="no-print col-act"><div class="btn-group">
              <a class="btn btn-sm btn-primary" href="<?= e(url('teacher/risk_coach.php?student=' . (int)$row['id'] . '&subject=' . $subjectSel)) ?>">AI Coach</a>
              <a class="btn btn-sm btn-light" href="<?= e(url('teacher/risk.php?' . ($subjectSel ? 'subject=' . $subjectSel . '&' : '') . 'student=' . (int)$row['id'] . '#intervention')) ?>">บันทึกช่วยเหลือ</a>
              <?php if ($followupReady): ?>
              <a class="btn btn-sm btn-ghost" href="<?= e(url('teacher/risk_history.php?student=' . (int)$row['id'] . '&subject=' . $subjectSel)) ?>">ประวัติ</a>
              <?php endif; ?>
            </div></td>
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
  <div class="card-head"><h2>ความหมายของผลประเมิน</h2></div>
  <div class="card-body">
    <div class="legend-grid">
      <?php $mediumCutoff = $model ? $model['thresholds']['medium'] * 100 : 30;
            $highCutoff = $model ? $model['thresholds']['high'] * 100 : 60; ?>
      <div class="legend-item"><span class="badge badge-danger">เสี่ยงสูง</span><span>ตั้งแต่ <?= e(num((float)$highCutoff)) ?><?= $model ? '%' : ' คะแนน' ?> ขึ้นไป</span></div>
      <div class="legend-item"><span class="badge badge-warning">ควรติดตาม</span><span>ตั้งแต่ <?= e(num((float)$mediumCutoff)) ?> ถึงน้อยกว่า <?= e(num((float)$highCutoff)) ?><?= $model ? '%' : ' คะแนน' ?></span></div>
      <div class="legend-item"><span class="badge badge-success">ค่าทำนายต่ำ</span><span>ต่ำกว่า <?= e(num((float)$mediumCutoff)) ?><?= $model ? '%' : ' คะแนน' ?></span></div>
      <div class="legend-item"><span class="badge badge-muted">ยังไม่ประเมิน</span><span>ข้อมูลไม่พอ หรือไม่มีงานเปิดที่ครบกำหนดใน 7 วัน</span></div>
    </div>
    <?php if ($model): ?><p class="privacy-note">เกณฑ์ติดตามเลือกจากชุดตรวจสอบสังเคราะห์ ส่วนระดับสูงเป็นเกณฑ์แสดงผลสำหรับสาธิต
      เหตุผลแสดงส่วนร่วมของตัวแปรในโมเดล ไม่ใช่ข้อสรุปเชิงสาเหตุ</p><?php endif; ?>
    <p class="privacy-note">ผลคัดกรองเป็นข้อมูลช่วยตัดสินใจ ครูควรตรวจสอบบริบทจริงก่อนดำเนินการทุกครั้ง และไม่ควรใช้ผลนี้เพื่อลงโทษหรือตัดสินนักเรียนโดยอัตโนมัติ</p>
  </div>
</div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
