<?php
/**
 * ครู — บันทึกคะแนนแบบตาราง (grid)
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/risk_engine.php';

$me    = require_grader();   // คะแนนเป็นสิทธิ์ของครูผู้สอนเท่านั้น
$admin = false;

$mySubjects = subjects_for_teacher((int)$me['id'], $admin);
$subjectIds = array_map('intval', array_column($mySubjects, 'id'));

/** ดึงงานพร้อมตรวจสิทธิ์ */
function load_assignment(int $aid, array $subjectIds): ?array
{
    if ($aid <= 0) return null;
    $st = db()->prepare(
        "SELECT a.*, sub.subject_code, sub.subject_name, sub.class_level, sub.room, sub.teacher_id
         FROM assignments a JOIN subjects sub ON sub.id = a.subject_id WHERE a.id = ?"
    );
    $st->execute([$aid]);
    $row = $st->fetch();
    if (!$row || !in_array((int)$row['subject_id'], $subjectIds, true)) return null;
    return $row;
}

/* ------------------------------------------------ บันทึก */
if (is_post()) {
    csrf_verify();
    $aid = (int)input('assignment_id');
    $a   = load_assignment($aid, $subjectIds);
    if (!$a) {
        flash('danger', 'ไม่พบรายการงาน หรือคุณไม่มีสิทธิ์แก้ไข');
        redirect('teacher/grade.php');
    }

    $scores   = (array)($_POST['score']  ?? []);
    $statuses = (array)($_POST['status'] ?? []);
    $notes    = (array)($_POST['note']   ?? []);
    $maxScore = (float)$a['max_score'];
    $saved    = 0;
    $invalid  = [];

    $upd = db()->prepare(
        "UPDATE scores SET score = ?, status = ?, teacher_note = ?, graded_by = ?,
                graded_at = CASE WHEN ? IS NULL THEN graded_at ELSE NOW() END
         WHERE assignment_id = ? AND student_id = ?"
    );
    $oldSt = db()->prepare(
        'SELECT score, status, teacher_note FROM scores WHERE assignment_id = ? AND student_id = ?'
    );

    db()->beginTransaction();
    try {
        foreach ($statuses as $studentId => $status) {
            $studentId = (int)$studentId;
            $status    = is_string($status) && array_key_exists($status, STATUS_LABELS) ? $status : 'pending';

            $rawIn = $scores[$studentId] ?? '';
            $raw   = is_scalar($rawIn) ? trim((string)$rawIn) : '';

            if ($raw === '') {
                $value = null;                       // ยังไม่กรอกคะแนน
            } elseif (!is_numeric($raw)) {
                // กรอกเป็นตัวอักษร: ข้ามแถวนี้ไป ไม่บันทึกเป็น 0 โดยไม่ตั้งใจ
                $invalid[] = $studentId;
                continue;
            } else {
                $value = max(0.0, min((float)$raw, $maxScore));
            }

            $noteIn = $notes[$studentId] ?? '';
            $note   = is_scalar($noteIn) ? mb_substr(trim((string)$noteIn), 0, 500) : '';

            $oldSt->execute([$aid, $studentId]);
            $old = $oldSt->fetch() ?: ['score' => null, 'status' => 'pending', 'teacher_note' => null];

            $upd->execute([
                $value, $status, ($note !== '' ? $note : null),
                (int)$me['id'], $value, $aid, $studentId,
            ]);
            $newNote = $note !== '' ? $note : null;
            $scoreChanged = (string)($old['score'] ?? '') !== (string)($value ?? '');
            $statusChanged = (string)($old['status'] ?? '') !== $status;
            $noteChanged = (string)($old['teacher_note'] ?? '') !== (string)($newNote ?? '');
            if ($scoreChanged || $statusChanged || $noteChanged) {
                log_student_event(
                    $studentId,
                    $statusChanged ? 'status_changed' : 'score_changed',
                    $aid,
                    (int)$me['id'],
                    [
                        'old_score' => $old['score'], 'new_score' => $value,
                        'old_status' => $old['status'], 'new_status' => $status,
                    ]
                );
            }
            $saved++;
        }
        db()->commit();
        flash('success', 'บันทึกคะแนน ' . $saved . ' รายการเรียบร้อยแล้ว');
        if ($invalid) {
            flash('warning', 'ข้าม ' . count($invalid) . ' รายการ เพราะคะแนนที่กรอกไม่ใช่ตัวเลข');
        }
    } catch (Throwable $ex) {
        db()->rollBack();
        flash('danger', 'บันทึกไม่สำเร็จ: ' . $ex->getMessage());
    }
    redirect('teacher/grade.php?assignment=' . $aid);
}

/* ------------------------------------------------ แสดงผล */
$assignmentId = (int)(input('assignment', 'GET') ?? 0);
$assignment   = load_assignment($assignmentId, $subjectIds);
$subjectSel   = (int)($assignment['subject_id'] ?? (input('subject', 'GET') ?? 0));

$assignmentList = [];
if ($subjectIds) {
    $sql = "SELECT a.id, a.title, a.max_score, a.due_date, a.subject_id,
                   sub.subject_code, sub.subject_name, sub.room
            FROM assignments a JOIN subjects sub ON sub.id = a.subject_id
            WHERE a.subject_id IN (" . implode(',', array_fill(0, count($subjectIds), '?')) . ")";
    $params = $subjectIds;
    if ($subjectSel > 0) { $sql .= " AND a.subject_id = ?"; $params[] = $subjectSel; }
    $sql .= " ORDER BY a.due_date IS NULL, a.due_date DESC, a.id DESC";
    $st = db()->prepare($sql);
    $st->execute($params);
    $assignmentList = $st->fetchAll();
}

$rows = [];
if ($assignment) {
    sync_scores_for_assignment((int)$assignment['id'], (int)$assignment['subject_id']);
    $st = db()->prepare(
        "SELECT st.id, st.student_code, st.prefix, st.first_name, st.last_name,
                st.class_level, st.room, st.number_in_room,
                sc.score, sc.status, sc.teacher_note, sc.graded_at
         FROM enrollments e
         JOIN students st  ON st.id = e.student_id
         LEFT JOIN scores sc ON sc.assignment_id = ? AND sc.student_id = st.id
         WHERE e.subject_id = ?
         ORDER BY st.number_in_room IS NULL, st.number_in_room, st.student_code"
    );
    $st->execute([(int)$assignment['id'], (int)$assignment['subject_id']]);
    $rows = $st->fetchAll();
}

$pageTitle    = 'บันทึกคะแนน';
$pageSubtitle = 'กรอกคะแนนและสถานะการส่งงานของนักเรียนทั้งห้องในตารางเดียว';
$activeNav    = 'grade';
$pageActions  = '<a class="btn btn-light" href="' . e(url('teacher/import.php?tab=scores')) . '">'
              . icon('upload') . ' นำเข้าคะแนน CSV</a>'
              . ($assignment
                 ? '<a class="btn btn-light" href="' . e(url('teacher/export.php?assignment=' . (int)$assignment['id'])) . '">ส่งออก CSV</a>'
                 : '');
require __DIR__ . '/../includes/header.php';
?>

<div class="card no-print">
  <div class="card-body">
    <form method="get" class="filters">
      <div class="field">
        <label for="subject">รายวิชา</label>
        <select class="input" id="subject" name="subject" data-auto-submit style="min-width:250px">
          <option value="0">— ทุกรายวิชา —</option>
          <?php foreach ($mySubjects as $sub): ?>
            <option value="<?= (int)$sub['id'] ?>"<?= selected($sub['id'], $subjectSel) ?>>
              <?= e($sub['subject_code'] . ' — ' . $sub['subject_name'] . ' (' . ($sub['class_level'] ?? '') . '/' . ($sub['room'] ?? '') . ')') ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field" style="flex:1">
        <label for="assignment">รายการงาน</label>
        <select class="input" id="assignment" name="assignment" data-auto-submit>
          <option value="0">— เลือกงานที่ต้องการบันทึกคะแนน —</option>
          <?php foreach ($assignmentList as $a): ?>
            <option value="<?= (int)$a['id'] ?>"<?= selected($a['id'], $assignmentId) ?>>
              <?= e($a['subject_code'] . ' · ' . $a['title'] . ' (เต็ม ' . num((float)$a['max_score']) . ')') ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <noscript><button class="btn btn-primary" type="submit">แสดง</button></noscript>
    </form>
  </div>
</div>

<?php if (!$assignment): ?>
  <div class="card"><div class="empty">
    <strong>เลือกรายการงานด้านบน</strong>ระบบจะแสดงรายชื่อนักเรียนทั้งห้องให้กรอกคะแนนในตารางเดียว
  </div></div>
<?php else:
    $sumScore = 0.0; $nScored = 0; $nMissing = 0;
    foreach ($rows as $r) {
        if ($r['score'] !== null) { $sumScore += (float)$r['score']; $nScored++; }
        if ($r['status'] === 'not_submitted') $nMissing++;
    }
?>

<div class="grid grid-4" style="margin-bottom:20px">
  <div class="stat">
    <div class="stat-ico ic-blue"><?= icon('users') ?></div>
    <div><div class="v"><?= count($rows) ?></div><div class="l">นักเรียนในวิชา</div></div>
  </div>
  <div class="stat">
    <div class="stat-ico ic-green"><?= icon('check') ?></div>
    <div><div class="v"><?= $nScored ?></div><div class="l">บันทึกคะแนนแล้ว</div></div>
  </div>
  <div class="stat">
    <div class="stat-ico ic-red"><?= icon('alert') ?></div>
    <div><div class="v"><?= $nMissing ?></div><div class="l">ยังไม่ส่งงาน</div></div>
  </div>
  <div class="stat">
    <div class="stat-ico ic-purple"><?= icon('chart') ?></div>
    <div>
      <div class="v"><?= $nScored ? num($sumScore / $nScored) : '-' ?></div>
      <div class="l">คะแนนเฉลี่ย (เต็ม <?= num((float)$assignment['max_score']) ?>)</div>
    </div>
  </div>
</div>

<form method="post" id="gradeForm">
  <?= csrf_field() ?>
  <input type="hidden" name="assignment_id" value="<?= (int)$assignment['id'] ?>">

  <div class="card">
    <div class="card-head">
      <h2><?= e($assignment['title']) ?>
        <span class="sub"><?= e($assignment['subject_code'] . ' · ' . $assignment['subject_name']) ?>
          (<?= e(($assignment['class_level'] ?? '') . '/' . ($assignment['room'] ?? '')) ?>)
          · <?= e(type_label($assignment['type'])) ?>
          · คะแนนเต็ม <?= num((float)$assignment['max_score']) ?>
          · กำหนดส่ง <?= e(thai_date($assignment['due_date'])) ?></span>
      </h2>
      <div class="filters no-print">
        <select class="input" id="bulkStatus" style="min-width:180px">
          <option value="">ตั้งสถานะทั้งห้อง...</option>
          <?php foreach (STATUS_LABELS as $k => $label): ?>
            <option value="<?= e($k) ?>"><?= e($label) ?></option>
          <?php endforeach; ?>
        </select>
        <input class="input" style="max-width:190px" placeholder="ค้นหานักเรียน..." data-filter-table="#gradeTable">
      </div>
    </div>

    <div class="card-body tight">
      <?php if (!$rows): ?>
        <div class="empty">
          <strong>ยังไม่มีนักเรียนในรายวิชานี้</strong>
          <a class="btn btn-primary" style="margin-top:12px"
             href="<?= e(url('teacher/subjects.php?action=enroll&id=' . (int)$assignment['subject_id'])) ?>">ลงทะเบียนนักเรียน</a>
        </div>
      <?php else: ?>
      <div class="table-wrap">
        <table class="tbl" id="gradeTable">
          <thead>
            <tr>
              <th style="width:46px" class="t-center">เลขที่</th>
              <th style="width:110px">รหัส</th>
              <th>ชื่อ - สกุล</th>
              <th class="t-center" style="width:130px">คะแนน (เต็ม <?= num((float)$assignment['max_score']) ?>)</th>
              <th class="t-center" style="width:160px">สถานะการส่ง</th>
              <th style="min-width:200px">หมายเหตุจากครู</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($rows as $r): $sid = (int)$r['id']; ?>
            <tr>
              <td class="t-center t-muted"><?= e((string)($r['number_in_room'] ?? '-')) ?></td>
              <td class="t-nowrap"><?= e($r['student_code']) ?></td>
              <td><?= e(student_name($r)) ?></td>
              <td class="t-center">
                <input class="input score-input" type="number" step="0.5" min="0"
                       max="<?= e(num((float)$assignment['max_score'])) ?>"
                       name="score[<?= $sid ?>]"
                       value="<?= $r['score'] !== null ? e(num((float)$r['score'])) : '' ?>"
                       placeholder="–">
              </td>
              <td class="t-center">
                <select class="input status-select" name="status[<?= $sid ?>]">
                  <?php foreach (STATUS_LABELS as $k => $label): ?>
                    <option value="<?= e($k) ?>"<?= selected($k, $r['status'] ?? 'pending') ?>><?= e($label) ?></option>
                  <?php endforeach; ?>
                </select>
              </td>
              <td>
                <input class="input note-input" name="note[<?= $sid ?>]"
                       value="<?= e($r['teacher_note'] ?? '') ?>" placeholder="เช่น ส่งช้า 2 วัน">
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
    </div>

    <?php if ($rows): ?>
    <div class="card-head no-print" style="border-top:1px solid var(--border);border-bottom:0">
      <button class="btn btn-primary" type="submit"><?= icon('check') ?> บันทึกคะแนนทั้งหมด</button>
      <a class="btn btn-light" href="<?= e(url('teacher/assignments.php?subject=' . (int)$assignment['subject_id'])) ?>">กลับรายการงาน</a>
      <span class="t-small t-muted">เคล็ดลับ: กรอกคะแนนแล้วกด Enter เพื่อไปยังนักเรียนคนถัดไป · เมื่อกรอกคะแนน ระบบตั้งสถานะเป็น “ส่งแล้ว” ให้อัตโนมัติ</span>
    </div>
    <?php endif; ?>
  </div>
</form>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
