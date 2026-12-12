<?php
/**
 * ครู — นำเข้าข้อมูลจากไฟล์ CSV
 *   1) รายชื่อนักเรียน (พร้อมลงทะเบียนเข้ารายวิชาได้ในขั้นตอนเดียว)
 *   2) คะแนนของงาน 1 ชิ้น
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/risk_engine.php';

/**
 * สิทธิ์ต่างกันตามชนิดข้อมูล
 *   - รายชื่อนักเรียน = งานทะเบียน  -> ผู้ดูแลระบบเท่านั้น
 *   - คะแนนของงาน     = งานวิชาการ -> ครูผู้สอนเท่านั้น
 */
$tab = input('tab', 'GET') === 'scores' ? 'scores' : 'students';
if (is_post()) {
    $tab = input('form') === 'scores' ? 'scores' : 'students';
}

$me    = ($tab === 'scores') ? require_grader() : require_admin();
$admin = is_admin();

$mySubjects = subjects_for_teacher((int)$me['id'], $admin);
$subjectIds = array_map('intval', array_column($mySubjects, 'id'));

$results = null;

/** อ่านไฟล์ CSV ที่อัปโหลดเป็น array */
function read_csv_upload(string $field): array
{
    if (!isset($_FILES[$field]) || !is_array($_FILES[$field])) {
        throw new RuntimeException('ไม่พบไฟล์ที่อัปโหลด');
    }
    $file = $_FILES[$field];

    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException(match ((int)$file['error']) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'ไฟล์มีขนาดใหญ่เกินกว่าที่เซิร์ฟเวอร์รับได้',
            UPLOAD_ERR_NO_FILE                        => 'กรุณาเลือกไฟล์ก่อนกดนำเข้า',
            UPLOAD_ERR_PARTIAL                        => 'อัปโหลดไม่สมบูรณ์ กรุณาลองใหม่',
            default                                   => 'อัปโหลดไฟล์ไม่สำเร็จ',
        });
    }

    $tmp = (string)$file['tmp_name'];
    if (!is_uploaded_file($tmp)) {
        throw new RuntimeException('ไฟล์ไม่ถูกต้อง');
    }

    // จำกัดขนาดไฟล์ ไม่ให้ไฟล์ใหญ่ผิดปกติทำให้หน่วยความจำเซิร์ฟเวอร์เต็ม
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0) {
        throw new RuntimeException('ไฟล์ว่างเปล่า');
    }
    if ($size > MAX_UPLOAD_BYTES) {
        throw new RuntimeException('ไฟล์มีขนาดเกิน ' . (int)(MAX_UPLOAD_BYTES / 1048576) . ' MB');
    }

    // รับเฉพาะไฟล์ข้อความ .csv / .txt เท่านั้น
    $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    if (!in_array($ext, ['csv', 'txt'], true)) {
        throw new RuntimeException('รองรับเฉพาะไฟล์นามสกุล .csv เท่านั้น');
    }

    $raw = (string)file_get_contents($tmp);
    if (str_starts_with($raw, "\xEF\xBB\xBF")) {
        $raw = substr($raw, 3);                       // ตัด BOM
    }
    if (!mb_check_encoding($raw, 'UTF-8')) {          // รองรับไฟล์ TIS-620 / Windows-874
        $raw = mb_convert_encoding($raw, 'UTF-8', 'TIS-620');
    }

    $fh = fopen('php://memory', 'r+');
    fwrite($fh, $raw);
    rewind($fh);

    $rows = [];
    while (($line = fgetcsv($fh, 0, ',', '"', '\\')) !== false) {
        if ($line === [null] || (count($line) === 1 && trim((string)$line[0]) === '')) {
            continue;                                  // ข้ามบรรทัดว่าง
        }
        $rows[] = array_map(fn($v) => is_string($v) ? trim($v) : $v, $line);
    }
    fclose($fh);
    return $rows;
}

/* ------------------------------------------------ ประมวลผลการนำเข้า */
if (is_post()) {
    csrf_verify();
    $form = input('form');

    try {
        $rows = read_csv_upload('csv_file');
        if (!$rows) {
            throw new RuntimeException('ไฟล์ว่างเปล่า');
        }

        /* ---------- นำเข้ารายชื่อนักเรียน ---------- */
        if ($form === 'students') {
            $enrollTo  = (int)input('enroll_subject');
            $updateOld = (bool)input('update_existing');

            // ข้ามบรรทัดหัวตาราง
            $first = mb_strtolower((string)($rows[0][0] ?? ''));
            if (in_array($first, ['student_code', 'รหัสนักเรียน', 'รหัส'], true)) {
                array_shift($rows);
            }

            $added = $updated = $skipped = 0;
            $errors = [];
            $ids = [];

            $find   = db()->prepare('SELECT id FROM students WHERE student_code = ?');
            $insert = db()->prepare(
                "INSERT INTO students (student_code, prefix, first_name, last_name, class_level,
                        room, number_in_room, email, phone, password_hash, must_change_password)
                 VALUES (?,?,?,?,?,?,?,?,?,?,1)"
            );
            $update = db()->prepare(
                "UPDATE students SET prefix=?, first_name=?, last_name=?, class_level=?,
                        room=?, number_in_room=?, email=?, phone=? WHERE id=?"
            );

            foreach ($rows as $n => $r) {
                $code = (string)($r[0] ?? '');
                $fn   = (string)($r[2] ?? '');
                $ln   = (string)($r[3] ?? '');
                if ($code === '' || $fn === '') {
                    $errors[] = 'บรรทัดที่ ' . ($n + 1) . ': ไม่มีรหัสนักเรียนหรือชื่อ';
                    continue;
                }
                $vals = [
                    (string)($r[1] ?? ''), $fn, $ln,
                    (string)($r[4] ?? ''), (string)($r[5] ?? ''),
                    ($r[6] ?? '') !== '' ? (int)$r[6] : null,
                    ($r[7] ?? '') !== '' ? (string)$r[7] : null,
                    ($r[8] ?? '') !== '' ? (string)$r[8] : null,
                ];

                $find->execute([$code]);
                $existing = $find->fetchColumn();

                if ($existing) {
                    if ($updateOld) {
                        $update->execute([...$vals, (int)$existing]);
                        $updated++;
                    } else {
                        $skipped++;
                    }
                    $ids[] = (int)$existing;
                } else {
                    $insert->execute([$code, ...$vals, password_hash($code, PASSWORD_DEFAULT)]);
                    $ids[] = (int)db()->lastInsertId();
                    $added++;
                }
            }

            $enrolled = 0;
            if ($enrollTo > 0 && in_array($enrollTo, $subjectIds, true) && $ids) {
                $ins = db()->prepare('INSERT IGNORE INTO enrollments (subject_id, student_id) VALUES (?,?)');
                foreach ($ids as $sid) {
                    $ins->execute([$enrollTo, $sid]);
                    $enrolled += $ins->rowCount();
                }
                sync_scores_for_subject($enrollTo);
            }

            // ตัวเลขสรุปในหน้าภาพรวมของผู้ดูแลเปลี่ยนไปแล้ว ต้องคำนวณใหม่
            cache_forget('admin_overview');

            $results = [
                'title' => 'ผลการนำเข้ารายชื่อนักเรียน',
                'stats' => [
                    'เพิ่มใหม่'          => $added,
                    'อัปเดตข้อมูลเดิม'   => $updated,
                    'ข้าม (มีอยู่แล้ว)'  => $skipped,
                    'ลงทะเบียนเข้าวิชา'  => $enrolled,
                ],
                'errors' => $errors,
            ];
            $tab = 'students';
        }

        /* ---------- นำเข้าคะแนน ---------- */
        if ($form === 'scores') {
            $aid = (int)input('assignment_id');
            $st  = db()->prepare(
                "SELECT a.*, sub.teacher_id FROM assignments a
                 JOIN subjects sub ON sub.id = a.subject_id WHERE a.id = ?"
            );
            $st->execute([$aid]);
            $a = $st->fetch();
            if (!$a || !in_array((int)$a['subject_id'], $subjectIds, true)) {
                throw new RuntimeException('ไม่พบรายการงาน หรือคุณไม่มีสิทธิ์');
            }
            sync_scores_for_assignment($aid, (int)$a['subject_id']);

            $first = mb_strtolower((string)($rows[0][0] ?? ''));
            if (in_array($first, ['student_code', 'รหัสนักเรียน', 'รหัส', 'เลขที่'], true)) {
                array_shift($rows);
            }

            $ok = 0; $errors = [];
            $max = (float)$a['max_score'];
            $find = db()->prepare('SELECT id FROM students WHERE student_code = ?');
            $upd  = db()->prepare(
                "UPDATE scores SET score = ?, status = ?, teacher_note = ?, graded_by = ?, graded_at = NOW()
                 WHERE assignment_id = ? AND student_id = ?"
            );
            $oldSt = db()->prepare(
                'SELECT score, status FROM scores WHERE assignment_id = ? AND student_id = ?'
            );

            foreach ($rows as $n => $r) {
                $code = (string)($r[0] ?? '');
                if ($code === '') continue;

                $find->execute([$code]);
                $sid = $find->fetchColumn();
                if (!$sid) {
                    $errors[] = 'บรรทัดที่ ' . ($n + 1) . ': ไม่พบรหัสนักเรียน ' . $code;
                    continue;
                }

                $rawScore = trim((string)($r[1] ?? ''));
                $score = $rawScore === '' ? null : max(0.0, min((float)$rawScore, $max));

                $status = (string)($r[2] ?? '');
                if (!array_key_exists($status, STATUS_LABELS)) {
                    $status = array_search($status, STATUS_LABELS, true) ?: ($score !== null ? 'submitted' : 'pending');
                }
                $note = ($r[3] ?? '') !== '' ? (string)$r[3] : null;

                $oldSt->execute([$aid, (int)$sid]);
                $old = $oldSt->fetch() ?: ['score' => null, 'status' => 'pending'];
                $upd->execute([$score, $status, $note, (int)$me['id'], $aid, (int)$sid]);
                if ((string)($old['score'] ?? '') !== (string)($score ?? '')
                    || (string)($old['status'] ?? '') !== $status) {
                    log_student_event(
                        (int)$sid,
                        'score_imported',
                        $aid,
                        (int)$me['id'],
                        [
                            'old_score' => $old['score'], 'new_score' => $score,
                            'old_status' => $old['status'], 'new_status' => $status,
                        ]
                    );
                }
                $ok++;
            }

            $results = [
                'title'  => 'ผลการนำเข้าคะแนน — ' . $a['title'],
                'stats'  => ['บันทึกสำเร็จ' => $ok, 'ข้อผิดพลาด' => count($errors)],
                'errors' => $errors,
            ];
            $tab = 'scores';
        }
    } catch (Throwable $ex) {
        flash('danger', 'นำเข้าไม่สำเร็จ: ' . $ex->getMessage());
    }
}

/* รายการงานทั้งหมดสำหรับ dropdown — ใช้เฉพาะแท็บ "คะแนน" เท่านั้น
   ผู้ดูแลระบบไม่มีแท็บนี้ จึงไม่ต้องดึงงานของทุกวิชาในโรงเรียนมาโดยเปล่าประโยชน์ */
$assignmentList = [];
if ($tab === 'scores' && $subjectIds) {
    $in = implode(',', array_fill(0, count($subjectIds), '?'));
    $st = db()->prepare(
        "SELECT a.id, a.title, a.max_score, sub.subject_code
         FROM assignments a JOIN subjects sub ON sub.id = a.subject_id
         WHERE a.subject_id IN ($in)
         ORDER BY a.id DESC"
    );
    $st->execute($subjectIds);
    $assignmentList = $st->fetchAll();
}

/* รายวิชาที่จะแสดงในช่อง "ลงทะเบียนเข้ารายวิชา"
   ถ้าทั้งโรงเรียนมีรายวิชาเป็นพันวิชา การใส่ทุกวิชาลงใน <select> เดียว
   จะทำให้หน้าเว็บใหญ่หลักร้อย KB และเลื่อนหาไม่เจอ จึงให้เลือกชั้น/ห้องก่อน */
const SUBJECT_PICK_LIMIT = 200;

$subjectClasses = [];
foreach ($mySubjects as $sub) {
    $c = trim((string)($sub['class_level'] ?? '')) . '/' . trim((string)($sub['room'] ?? ''));
    if ($c !== '/') $subjectClasses[$c] = true;
}
$subjectClasses = array_keys($subjectClasses);
sort($subjectClasses, SORT_NATURAL);

$sfc = (string)(input('sfc', 'GET') ?? '');
$subjectChoices = $mySubjects;
if ($sfc !== '') {
    $subjectChoices = array_values(array_filter($mySubjects, static function (array $s) use ($sfc): bool {
        return trim((string)($s['class_level'] ?? '')) . '/' . trim((string)($s['room'] ?? '')) === $sfc;
    }));
}
$subjectPickNeedsClass = ($sfc === '' && count($mySubjects) > SUBJECT_PICK_LIMIT);
if ($subjectPickNeedsClass) {
    $subjectChoices = [];
}

$pageTitle    = 'นำเข้าข้อมูล';
$pageSubtitle = $admin
    ? 'อัปโหลดไฟล์ CSV เพื่อเพิ่มรายชื่อนักเรียนเข้าทะเบียนจำนวนมากในครั้งเดียว'
    : 'อัปโหลดไฟล์ CSV เพื่อบันทึกคะแนนของงานทั้งห้องในครั้งเดียว';
$activeNav    = $admin ? 'import' : 'grade';
require __DIR__ . '/../includes/header.php';
?>

<?php /* หลังแยกบทบาทแล้ว แต่ละบทบาทมีแท็บเดียว จึงไม่ต้องมีแถบแท็บที่กดไปไหนไม่ได้
         ชื่อหน้าและคำอธิบายบนแถบด้านบนบอกอยู่แล้วว่าหน้านี้นำเข้าอะไร */ ?>

<?php if ($results): ?>
<div class="card">
  <div class="card-head"><h2><?= e($results['title']) ?></h2></div>
  <div class="card-body">
    <div class="chip-row" style="margin-bottom:14px">
      <?php foreach ($results['stats'] as $label => $value): ?>
        <span class="badge <?= $value > 0 ? 'badge-success' : 'badge-muted' ?>"><?= e($label) ?>: <?= (int)$value ?></span>
      <?php endforeach; ?>
    </div>
    <?php if ($results['errors']): ?>
      <div class="alert alert-warning">
        <strong>พบข้อผิดพลาด <?= count($results['errors']) ?> รายการ</strong>
        <ul style="margin:8px 0 0;padding-left:20px">
          <?php foreach (array_slice($results['errors'], 0, 20) as $err): ?>
            <li><?= e($err) ?></li>
          <?php endforeach; ?>
          <?php if (count($results['errors']) > 20): ?><li>… และอีก <?= count($results['errors']) - 20 ?> รายการ</li><?php endif; ?>
        </ul>
      </div>
    <?php else: ?>
      <div class="alert alert-success">นำเข้าข้อมูลเรียบร้อย ไม่พบข้อผิดพลาด</div>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<?php if ($tab === 'students'): ?>
<div class="grid grid-2">
  <div class="card">
    <div class="card-head"><h2>อัปโหลดรายชื่อนักเรียน</h2></div>
    <div class="card-body">
      <?php if ($subjectClasses): ?>
      <form class="filters" method="get" style="margin-bottom:14px">
        <div class="field" style="margin-bottom:0">
          <label for="sfc">ชั้น/ห้อง ของรายวิชาที่จะให้ลงทะเบียน</label>
          <select class="input" id="sfc" name="sfc" style="max-width:200px" onchange="this.form.submit()">
            <option value="">— ทุกชั้น/ห้อง —</option>
            <?php foreach ($subjectClasses as $c): ?>
              <option value="<?= e($c) ?>"<?= $sfc === $c ? ' selected' : '' ?>><?= e($c) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </form>
      <?php endif; ?>

      <form method="post" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <input type="hidden" name="form" value="students">

        <div class="field">
          <label for="csv_file">ไฟล์ CSV *</label>
          <input class="input" id="csv_file" name="csv_file" type="file" accept=".csv,text/csv" required>
          <div class="hint">รองรับไฟล์ที่บันทึกจาก Excel (CSV UTF-8) และ TIS-620</div>
        </div>

        <div class="field">
          <label for="enroll_subject">ลงทะเบียนเข้ารายวิชา (ไม่บังคับ)</label>
          <?php if ($subjectPickNeedsClass): ?>
            <div class="hint" style="margin-bottom:6px">
              โรงเรียนนี้มีรายวิชา <?= number_format(count($mySubjects)) ?> วิชา —
              เลือกชั้น/ห้องด้านบนก่อน แล้วรายวิชาของชั้นนั้นจะขึ้นมาให้เลือก
            </div>
          <?php endif; ?>
          <select class="input" id="enroll_subject" name="enroll_subject"<?= $subjectChoices ? '' : ' disabled' ?>>
            <option value="0">— ไม่ลงทะเบียน —</option>
            <?php foreach ($subjectChoices as $sub): ?>
              <option value="<?= (int)$sub['id'] ?>">
                <?= e($sub['subject_code'] . ' — ' . $sub['subject_name'] . ' (' . ($sub['class_level'] ?? '') . '/' . ($sub['room'] ?? '') . ')') ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="field">
          <label><input type="checkbox" name="update_existing" value="1"> อัปเดตข้อมูลของนักเรียนที่มีอยู่แล้ว</label>
          <div class="hint">ถ้าไม่เลือก ระบบจะข้ามรหัสนักเรียนที่ซ้ำ (ไม่แตะรหัสผ่านเดิม)</div>
        </div>

        <button class="btn btn-primary" type="submit"><?= icon('upload') ?> นำเข้าข้อมูล</button>
      </form>
    </div>
  </div>

  <div class="card">
    <div class="card-head"><h2>รูปแบบไฟล์<span class="sub">เรียงคอลัมน์ตามลำดับนี้ บรรทัดแรกเป็นหัวตารางได้</span></h2></div>
    <div class="card-body">
      <div class="table-wrap">
        <table class="tbl t-small">
          <thead><tr><th>คอลัมน์</th><th>ความหมาย</th><th>จำเป็น</th></tr></thead>
          <tbody>
            <tr><td>1</td><td>student_code — รหัสนักเรียน</td><td>✓</td></tr>
            <tr><td>2</td><td>prefix — คำนำหน้า</td><td></td></tr>
            <tr><td>3</td><td>first_name — ชื่อ</td><td>✓</td></tr>
            <tr><td>4</td><td>last_name — นามสกุล</td><td></td></tr>
            <tr><td>5</td><td>class_level — ระดับชั้น</td><td></td></tr>
            <tr><td>6</td><td>room — ห้อง</td><td></td></tr>
            <tr><td>7</td><td>number_in_room — เลขที่</td><td></td></tr>
            <tr><td>8</td><td>email — อีเมล</td><td></td></tr>
            <tr><td>9</td><td>phone — เบอร์โทร</td><td></td></tr>
          </tbody>
        </table>
      </div>
      <div class="alert alert-info" style="margin-top:14px">
        รหัสผ่านเริ่มต้นของนักเรียนที่เพิ่มใหม่ = <strong>รหัสนักเรียน</strong>
        และระบบจะขอให้เปลี่ยนรหัสผ่านเมื่อเข้าใช้งานครั้งแรก
      </div>
      <a class="btn btn-light" href="<?= e(url('teacher/sample_students.csv')) ?>" download>ดาวน์โหลดไฟล์ตัวอย่าง</a>
    </div>
  </div>
</div>

<?php else: ?>
<div class="grid grid-2">
  <div class="card">
    <div class="card-head"><h2>อัปโหลดคะแนนของงาน</h2></div>
    <div class="card-body">
      <?php if (!$assignmentList): ?>
        <div class="empty"><strong>ยังไม่มีรายการงาน</strong>สร้างรายการงานก่อนนำเข้าคะแนน</div>
      <?php else: ?>
      <form method="post" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <input type="hidden" name="form" value="scores">

        <div class="field">
          <label for="assignment_id">เลือกรายการงาน *</label>
          <select class="input" id="assignment_id" name="assignment_id" required>
            <?php foreach ($assignmentList as $a): ?>
              <option value="<?= (int)$a['id'] ?>">
                <?= e($a['subject_code'] . ' · ' . $a['title'] . ' (เต็ม ' . num((float)$a['max_score']) . ')') ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="field">
          <label for="csv_file2">ไฟล์ CSV *</label>
          <input class="input" id="csv_file2" name="csv_file" type="file" accept=".csv,text/csv" required>
        </div>

        <button class="btn btn-primary" type="submit"><?= icon('upload') ?> นำเข้าคะแนน</button>
      </form>
      <?php endif; ?>
    </div>
  </div>

  <div class="card">
    <div class="card-head"><h2>รูปแบบไฟล์คะแนน</h2></div>
    <div class="card-body">
      <div class="table-wrap">
        <table class="tbl t-small">
          <thead><tr><th>คอลัมน์</th><th>ความหมาย</th></tr></thead>
          <tbody>
            <tr><td>1</td><td>student_code — รหัสนักเรียน (จำเป็น)</td></tr>
            <tr><td>2</td><td>score — คะแนน (เว้นว่างได้)</td></tr>
            <tr><td>3</td><td>status — submitted / late / not_submitted / excused / pending</td></tr>
            <tr><td>4</td><td>note — หมายเหตุจากครู</td></tr>
          </tbody>
        </table>
      </div>
      <div class="alert alert-info" style="margin-top:14px">
        ถ้าไม่ระบุสถานะ ระบบจะตั้งเป็น “ส่งแล้ว” อัตโนมัติเมื่อมีคะแนน
        และคะแนนที่เกินคะแนนเต็มจะถูกปรับลงให้เท่ากับคะแนนเต็ม
      </div>
      <a class="btn btn-light" href="<?= e(url('teacher/sample_scores.csv')) ?>" download>ดาวน์โหลดไฟล์ตัวอย่าง</a>
    </div>
  </div>
</div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
