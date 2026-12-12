<?php
/**
 * ครู — จัดการรายการงาน / การบ้าน / แบบทดสอบ
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me    = require_grader();   // คะแนนเป็นสิทธิ์ของครูผู้สอนเท่านั้น
$admin = false;

$mySubjects = subjects_for_teacher((int)$me['id'], $admin);
$subjectIds = array_map('intval', array_column($mySubjects, 'id'));

$action     = input('action', 'GET') ?: 'list';
$id         = (int)(input('id', 'GET') ?? 0);
$subjectSel = (int)(input('subject', 'GET') ?? 0);

/* ------------------------------------------------ บันทึก */
if (is_post()) {
    csrf_verify();
    $form = input('form');

    if ($form === 'save') {
        $aid  = (int)input('id');
        $subj = (int)input('subject_id');
        if (!in_array($subj, $subjectIds, true)) {
            flash('danger', 'คุณไม่มีสิทธิ์เพิ่มงานในรายวิชานี้');
            redirect('teacher/assignments.php');
        }
        $title = (string)input('title');
        if ($title === '') {
            flash('danger', 'กรุณากรอกชื่องาน');
            redirect('teacher/assignments.php?action=form' . ($aid ? '&id=' . $aid : ''));
        }
        // ตรวจรูปแบบวันที่จาก input[type=datetime-local] ก่อนส่งเข้าฐานข้อมูล
        $due     = (string)input('due_date');
        $dueSql  = null;
        if ($due !== '') {
            $dt = DateTime::createFromFormat('Y-m-d\TH:i', $due)
               ?: DateTime::createFromFormat('Y-m-d\TH:i:s', $due);
            if (!$dt) {
                flash('danger', 'รูปแบบวันกำหนดส่งไม่ถูกต้อง');
                redirect('teacher/assignments.php?action=form' . ($aid ? '&id=' . $aid : ''));
            }
            $dueSql = $dt->format('Y-m-d H:i:s');
        }

        // คะแนนเต็มต้องเป็นตัวเลขไม่ติดลบ และไม่เกินขอบเขตของคอลัมน์ DECIMAL(6,2)
        $rawMax = (string)input('max_score');
        if ($rawMax === '' || !is_numeric($rawMax)) {
            flash('danger', 'คะแนนเต็มต้องเป็นตัวเลข');
            redirect('teacher/assignments.php?action=form' . ($aid ? '&id=' . $aid : ''));
        }
        $maxScore = max(0.0, min((float)$rawMax, 9999.99));

        $type = (string)input('type');
        if (!array_key_exists($type, TYPE_LABELS)) {
            $type = 'homework';
        }

        $params = [
            $subj,
            mb_substr($title, 0, 200),
            $type,
            $maxScore,
            $dueSql,
            ((string)input('description')) ?: null,
            input('is_published') ? 1 : 0,
        ];

        if ($aid > 0) {
            $st = db()->prepare(
                "UPDATE assignments SET subject_id=?, title=?, type=?, max_score=?,
                        due_date=?, description=?, is_published=? WHERE id=?"
            );
            $st->execute([...$params, $aid]);
            flash('success', 'แก้ไขรายการงานเรียบร้อยแล้ว');
        } else {
            $st = db()->prepare(
                "INSERT INTO assignments (subject_id, title, type, max_score, due_date, description, is_published)
                 VALUES (?,?,?,?,?,?,?)"
            );
            $st->execute($params);
            $aid = (int)db()->lastInsertId();
            flash('success', 'เพิ่มรายการงานเรียบร้อยแล้ว');
        }
        sync_scores_for_assignment($aid, $subj);
        redirect('teacher/assignments.php?subject=' . $subj);
    }

    if ($form === 'delete') {
        $aid = (int)input('id');
        $st  = db()->prepare(
            "SELECT a.*, s.teacher_id FROM assignments a JOIN subjects s ON s.id = a.subject_id WHERE a.id = ?"
        );
        $st->execute([$aid]);
        $row = $st->fetch();
        if ($row && ($admin || (int)$row['teacher_id'] === (int)$me['id'])) {
            db()->prepare('DELETE FROM assignments WHERE id = ?')->execute([$aid]);
            flash('success', 'ลบรายการงานเรียบร้อยแล้ว');
        }
        redirect('teacher/assignments.php?subject=' . (int)($row['subject_id'] ?? 0));
    }
}

/* ------------------------------------------------ แสดงผล */
$assignment = null;
if ($id > 0) {
    $st = db()->prepare(
        "SELECT a.*, s.teacher_id FROM assignments a JOIN subjects s ON s.id = a.subject_id WHERE a.id = ?"
    );
    $st->execute([$id]);
    $assignment = $st->fetch() ?: null;
    if (!$assignment || (!$admin && (int)$assignment['teacher_id'] !== (int)$me['id'])) {
        redirect('teacher/assignments.php');
    }
    $subjectSel = (int)$assignment['subject_id'];
}

$pageTitle    = 'รายการงาน';
$pageSubtitle = 'เพิ่มงาน การบ้าน รายงาน หรือแบบทดสอบ พร้อมคะแนนเต็มและกำหนดส่ง';
$activeNav    = 'assignments';
$pageActions  = $action === 'list' && $mySubjects
    ? '<a class="btn btn-primary" href="' . e(url('teacher/assignments.php?action=form' . ($subjectSel ? '&subject=' . $subjectSel : ''))) . '">+ เพิ่มรายการงาน</a>'
    : '<a class="btn btn-light" href="' . e(url('teacher/assignments.php')) . '">← กลับรายการ</a>';
require __DIR__ . '/../includes/header.php';

if (!$mySubjects) {
    echo '<div class="card"><div class="empty"><strong>ยังไม่มีรายวิชา</strong>'
       . 'กรุณาเพิ่มรายวิชาก่อนสร้างรายการงาน<div style="margin-top:14px">'
       . '<a class="btn btn-primary" href="' . e(url('teacher/subjects.php?action=form')) . '">เพิ่มรายวิชา</a>'
       . '</div></div></div>';
    require __DIR__ . '/../includes/footer.php';
    exit;
}

/* ================================================ ฟอร์ม */
if ($action === 'form'):
    $dueValue = !empty($assignment['due_date'])
        ? date('Y-m-d\TH:i', strtotime($assignment['due_date'])) : '';
?>
<div class="card" style="max-width:760px">
  <div class="card-head"><h2><?= $assignment ? 'แก้ไขรายการงาน' : 'เพิ่มรายการงานใหม่' ?></h2></div>
  <div class="card-body">
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="form" value="save">
      <input type="hidden" name="id" value="<?= (int)($assignment['id'] ?? 0) ?>">

      <div class="field">
        <label for="subject_id">รายวิชา *</label>
        <select class="input" id="subject_id" name="subject_id" required>
          <?php foreach ($mySubjects as $sub): ?>
            <option value="<?= (int)$sub['id'] ?>"<?= selected($sub['id'], $assignment['subject_id'] ?? $subjectSel) ?>>
              <?= e($sub['subject_code'] . ' — ' . $sub['subject_name'] . ' (' . ($sub['class_level'] ?? '') . '/' . ($sub['room'] ?? '') . ')') ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="field">
        <label for="title">ชื่องาน *</label>
        <input class="input" id="title" name="title" required
               value="<?= e($assignment['title'] ?? '') ?>" placeholder="เช่น ใบงานที่ 1 ผังงานเบื้องต้น">
      </div>

      <div class="form-row">
        <div class="field">
          <label for="type">ประเภทงาน</label>
          <select class="input" id="type" name="type">
            <?php foreach (TYPE_LABELS as $k => $label): ?>
              <option value="<?= e($k) ?>"<?= selected($k, $assignment['type'] ?? 'homework') ?>><?= e($label) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field">
          <label for="max_score">คะแนนเต็ม</label>
          <input class="input" id="max_score" name="max_score" type="number" step="0.5" min="0"
                 value="<?= e(num((float)($assignment['max_score'] ?? 10), '10')) ?>">
        </div>
        <div class="field">
          <label for="due_date">วันและเวลากำหนดส่ง</label>
          <input class="input" id="due_date" name="due_date" type="datetime-local" value="<?= e($dueValue) ?>">
        </div>
      </div>

      <div class="field">
        <label for="description">คำอธิบาย / หมายเหตุ</label>
        <textarea class="input" id="description" name="description"
                  placeholder="เช่น ส่งเป็นเอกสารกระดาษที่ห้องพักครู"><?= e($assignment['description'] ?? '') ?></textarea>
      </div>

      <div class="field">
        <label><input type="checkbox" name="is_published" value="1"<?= checked((int)($assignment['is_published'] ?? 1) === 1) ?>>
          เผยแพร่ให้นักเรียนเห็น</label>
      </div>

      <div class="btn-group">
        <button class="btn btn-primary" type="submit">บันทึก</button>
        <a class="btn btn-light" href="<?= e(url('teacher/assignments.php')) ?>">ยกเลิก</a>
      </div>
    </form>
  </div>
</div>

<?php
/* ================================================ รายการ */
else:
    // กรองด้วย teacher_id ผ่าน index แทน IN (รหัสวิชาทั้งหมด)
    $scope  = $admin ? '' : ' AND sub.teacher_id = ?';
    $params = $admin ? [] : [(int)$me['id']];
    $cond   = '1=1' . $scope;
    if ($subjectSel > 0) { $cond .= " AND a.subject_id = ?"; $params[] = $subjectSel; }

    $cnt = db()->prepare("SELECT COUNT(*) FROM assignments a
                          JOIN subjects sub ON sub.id = a.subject_id WHERE $cond");
    $cnt->execute($params);
    $pg = paginate((int)$cnt->fetchColumn(), 50);

    // เลือกรหัสงานของหน้านี้ก่อน แล้วค่อยรวมยอดคะแนนเฉพาะงานเหล่านั้น
    // (ถ้ารวมยอดของงานทุกชิ้นทั้งโรงเรียนก่อนแล้วค่อยตัด 50 แถว จะช้ามาก)
    $pick = db()->prepare(
        "SELECT a.id FROM assignments a
         JOIN subjects sub ON sub.id = a.subject_id
         WHERE $cond
         ORDER BY a.due_date IS NULL, a.due_date DESC, a.id DESC
         LIMIT {$pg['per']} OFFSET {$pg['offset']}"
    );
    $pick->execute($params);
    $ids = $pick->fetchAll(PDO::FETCH_COLUMN);

    $rows = [];
    if ($ids) {
        $ph  = implode(',', array_fill(0, count($ids), '?'));
        $sql = "SELECT a.*, sub.subject_code, sub.subject_name, sub.room,
                       COUNT(sc.id) AS n_total,
                       SUM(sc.status = 'pending')       AS n_pending,
                       SUM(sc.status = 'not_submitted') AS n_missing,
                       SUM(sc.score IS NOT NULL)        AS n_scored,
                       AVG(sc.score)                    AS avg_score
                FROM assignments a
                JOIN subjects sub   ON sub.id = a.subject_id
                LEFT JOIN scores sc ON sc.assignment_id = a.id
                WHERE a.id IN ($ph)
                GROUP BY a.id, a.subject_id, a.title, a.type, a.max_score, a.weight, a.due_date,
                         a.description, a.is_published, a.created_at,
                         sub.subject_code, sub.subject_name, sub.room
                ORDER BY a.due_date IS NULL, a.due_date DESC, a.id DESC";
        $params = $ids;
    } else {
        $sql = "SELECT NULL LIMIT 0";
        $params = [];
    }
    $st = db()->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll();
?>
<div class="card">
  <div class="card-head">
    <h2>รายการงานทั้งหมด<span class="sub"><?= number_format($pg['total']) ?> รายการ</span></h2>
    <form method="get" class="filters">
      <select class="input" name="subject" data-auto-submit style="max-width:280px">
        <option value="0">— ทุกรายวิชา —</option>
        <?php foreach ($mySubjects as $sub): ?>
          <option value="<?= (int)$sub['id'] ?>"<?= selected($sub['id'], $subjectSel) ?>>
            <?= e($sub['subject_code'] . ' — ' . $sub['subject_name']) ?>
          </option>
        <?php endforeach; ?>
      </select>
      <noscript><button class="btn btn-light" type="submit">กรอง</button></noscript>
    </form>
  </div>
  <div class="card-body tight">
    <?php if (!$rows): ?>
      <?php if ($subjectSel): ?>
        <div class="empty"><strong>รายวิชานี้ยังไม่มีรายการงาน</strong>
          คลิก “เพิ่มรายการงาน” เพื่อสร้างชิ้นแรก
          <div style="margin-top:14px">
            <a class="btn btn-light" href="<?= e(url('teacher/assignments.php')) ?>">ดูทุกรายวิชา</a>
          </div>
        </div>
      <?php else: ?>
        <div class="empty"><strong>ยังไม่มีรายการงาน</strong>คลิก “เพิ่มรายการงาน” เพื่อเริ่มต้น</div>
      <?php endif; ?>
    <?php else: ?>
    <div class="table-wrap">
      <table class="tbl">
        <thead>
          <tr>
            <th>ชื่องาน</th><th>รายวิชา</th><th class="t-center">ประเภท</th>
            <th class="t-center">เต็ม</th><th class="t-nowrap">กำหนดส่ง</th>
            <th class="t-center">บันทึกแล้ว</th><th class="t-center">ยังไม่ส่ง</th>
            <th class="t-center">เฉลี่ย</th><th class="t-center">แสดงผล</th><th class="col-act"></th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
          <tr>
            <td>
              <div class="t-strong"><?= e($r['title']) ?></div>
              <?php if (!empty($r['description'])): ?>
                <div class="t-small t-muted"><?= e(mb_strimwidth($r['description'], 0, 70, '…')) ?></div>
              <?php endif; ?>
            </td>
            <td class="t-small"><?= e($r['subject_code']) ?><br>
              <span class="t-muted"><?= e($r['subject_name']) ?> (ห้อง <?= e($r['room']) ?>)</span></td>
            <td class="t-center t-small"><?= e(type_label($r['type'])) ?></td>
            <td class="t-center"><?= num((float)$r['max_score']) ?></td>
            <td class="t-nowrap t-small">
              <?= e(thai_date($r['due_date'])) ?>
              <?php if (is_overdue($r['due_date'])): ?><br><span class="badge badge-muted">เลยกำหนด</span><?php endif; ?>
            </td>
            <td class="t-center"><span class="badge badge-primary"><?= (int)$r['n_scored'] ?>/<?= (int)$r['n_total'] ?></span></td>
            <td class="t-center">
              <?= (int)$r['n_missing'] > 0
                    ? '<span class="badge badge-danger">' . (int)$r['n_missing'] . '</span>'
                    : '<span class="badge badge-success">0</span>' ?>
            </td>
            <td class="t-center t-small"><?= $r['avg_score'] !== null ? num((float)$r['avg_score']) : '-' ?></td>
            <td class="t-center">
              <?= (int)$r['is_published'] === 1
                    ? '<span class="badge badge-success">เผยแพร่</span>'
                    : '<span class="badge badge-muted">ซ่อน</span>' ?>
            </td>
            <td class="t-right t-nowrap col-act">
              <div class="btn-group" style="justify-content:flex-end">
                <a class="btn btn-sm btn-primary" href="<?= e(url('teacher/grade.php?assignment=' . (int)$r['id'])) ?>">บันทึกคะแนน</a>
                <a class="btn btn-sm btn-light" href="<?= e(url('teacher/assignments.php?action=form&id=' . (int)$r['id'])) ?>">แก้ไข</a>
                <form method="post" style="display:inline" data-confirm="ยืนยันการลบงานนี้? คะแนนทั้งหมดของงานนี้จะถูกลบด้วย">
                  <?= csrf_field() ?>
                  <input type="hidden" name="form" value="delete">
                  <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                  <button class="btn btn-sm btn-danger" type="submit">ลบ</button>
                </form>
              </div>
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
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
