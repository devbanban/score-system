<?php
/**
 * ผู้ดูแลระบบ — ภาพรวมระบบ (งานธุรการ/ทะเบียน)
 * ไม่แสดงคะแนนหรือสถานะการส่งงานของนักเรียน ตามหลักการแยกหน้าที่
 * งานวิชาการเป็นสิทธิ์ของครูผู้สอนรายวิชานั้น ๆ
 */
declare(strict_types=1);

/* ไฟล์นี้ถูก require จาก teacher/index.php เท่านั้น ห้ามเปิดตรงผ่าน URL
   (ถ้าเปิดตรง จะพังที่ db() ซึ่งยังไม่ถูกโหลด แล้วข้อความ Fatal error
    จะเผย path เต็มของเซิร์ฟเวอร์ออกมา เพราะพังก่อน APP_DEBUG จะมีผล) */
if (realpath(__FILE__) === realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''))) {
    http_response_code(403);
    exit('Forbidden');
}

$pdo = db();

$stats = [
    'teachers' => (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'teacher'")->fetchColumn(),
    'admins'   => (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn(),
    'students' => (int)$pdo->query("SELECT COUNT(*) FROM students WHERE is_active = 1")->fetchColumn(),
    'subjects' => (int)$pdo->query("SELECT COUNT(*) FROM subjects")->fetchColumn(),
];

// รายวิชาที่ยังไม่มีครูผู้สอน — ต้องมอบหมายก่อนจึงจะเริ่มบันทึกคะแนนได้
$noTeacher = $pdo->query(
    "SELECT id, subject_code, subject_name, class_level, room
     FROM subjects WHERE teacher_id IS NULL
     ORDER BY subject_code LIMIT 10"
)->fetchAll();
$noTeacherCount = (int)$pdo->query("SELECT COUNT(*) FROM subjects WHERE teacher_id IS NULL")->fetchColumn();

/* ตัวเลข "ตรวจความเรียบร้อยของข้อมูล" ด้านล่างนี้ต้องกวาดทะเบียนทั้งโรงเรียน
   (ที่นักเรียน 10,000 คน / ลงทะเบียน 40,000 รายการ ใช้เวลารวมราว 50 ms)
   ตัวเลขพวกนี้ไม่จำเป็นต้องสดเป็นวินาที จึงเก็บแคชไว้ 2 นาที
   และมีปุ่ม "คำนวณใหม่" ให้กดได้ทันทีหลังนำเข้าข้อมูล */
const ADMIN_STATS_TTL = 120;
if (input('refresh', 'GET') === '1') {
    cache_forget('admin_overview');
    redirect('teacher/index.php');
}

$overview = cached('admin_overview', ADMIN_STATS_TTL, static function () use ($pdo): array {
    // รายวิชาที่ยังไม่มีนักเรียนลงทะเบียน
    $noStudent = $pdo->query(
        "SELECT s.id, s.subject_code, s.subject_name, s.class_level, s.room, u.full_name AS teacher_name
         FROM subjects s
         LEFT JOIN users u ON u.id = s.teacher_id
         WHERE NOT EXISTS (SELECT 1 FROM enrollments e WHERE e.subject_id = s.id)
         ORDER BY s.subject_code LIMIT 10"
    )->fetchAll();
    $noStudentCount = (int)$pdo->query(
        "SELECT COUNT(*) FROM subjects s
         WHERE NOT EXISTS (SELECT 1 FROM enrollments e WHERE e.subject_id = s.id)"
    )->fetchColumn();

    // นักเรียนที่ยังไม่ได้ลงทะเบียนรายวิชาใดเลย
    // ใช้ LEFT JOIN ... IS NULL แทน NOT EXISTS — ผลลัพธ์เท่ากันแต่ฐานข้อมูลกวาด index
    // ครั้งเดียวแทนการค้นทีละคน (วัดที่นักเรียน 10,000 คน: 44 ms -> 26 ms)
    $noEnroll = (int)$pdo->query(
        "SELECT COUNT(*) FROM students st
         LEFT JOIN enrollments e ON e.student_id = st.id
         WHERE st.is_active = 1 AND e.student_id IS NULL"
    )->fetchColumn();

    // ภาระงานของครูแต่ละคน
    // นับด้วย subquery แยกกัน แทนการ LEFT JOIN สองชั้นแล้ว COUNT(DISTINCT ...)
    // (การ join subjects × enrollments ทำให้เกิดแถวคูณกันหลายหมื่นแถวก่อนนับ: 20 ms -> 9 ms)
    $teacherLoad = $pdo->query(
        "SELECT u.id, u.username, u.full_name, u.is_active, u.last_login_at,
                (SELECT COUNT(*) FROM subjects s WHERE s.teacher_id = u.id) AS n_subjects,
                (SELECT COUNT(DISTINCT e.student_id)
                   FROM enrollments e JOIN subjects s2 ON s2.id = e.subject_id
                  WHERE s2.teacher_id = u.id) AS n_students
         FROM users u
         WHERE u.role = 'teacher'
         ORDER BY n_subjects DESC, u.full_name LIMIT 10"
    )->fetchAll();

    return compact('noStudent', 'noStudentCount', 'noEnroll', 'teacherLoad');
});

$noStudent      = $overview['noStudent'];
$noStudentCount = $overview['noStudentCount'];
$noEnroll       = $overview['noEnroll'];
$teacherLoad    = $overview['teacherLoad'];
$statsAt        = cache_time('admin_overview');

$pageTitle    = 'ภาพรวมระบบ';
$pageSubtitle = 'งานทะเบียนและบัญชีผู้ใช้ — คะแนนนักเรียนเป็นสิทธิ์ของครูผู้สอนรายวิชา';
$activeNav    = 'dashboard';
$pageActions  = '<a class="btn btn-light" href="' . e(url('teacher/index.php?refresh=1')) . '" title="'
              . ($statsAt ? 'ตัวเลขตรวจสอบข้อมูลคำนวณเมื่อ ' . date('H:i:s', $statsAt) : 'คำนวณใหม่')
              . '">' . icon('chart') . ' คำนวณใหม่</a>'
              . '<a class="btn btn-light" href="' . e(url('teacher/import.php')) . '">' . icon('upload') . ' นำเข้าข้อมูล</a>'
              . '<a class="btn btn-primary" href="' . e(url('teacher/users.php?action=form')) . '">+ เพิ่มผู้ใช้</a>';
require __DIR__ . '/../includes/header.php';
?>

<div class="grid grid-4" style="margin-bottom:20px">
  <div class="stat">
    <div class="stat-ico ic-blue"><?= icon('users') ?></div>
    <div><div class="v"><?= number_format($stats['students']) ?></div><div class="l">นักเรียนที่ใช้งานอยู่</div></div>
  </div>
  <div class="stat">
    <div class="stat-ico ic-green"><?= icon('shield') ?></div>
    <div><div class="v"><?= number_format($stats['teachers']) ?></div>
      <div class="l">ครูผู้สอน (+ ผู้ดูแล <?= $stats['admins'] ?> คน)</div></div>
  </div>
  <div class="stat">
    <div class="stat-ico ic-cyan"><?= icon('book') ?></div>
    <div><div class="v"><?= number_format($stats['subjects']) ?></div><div class="l">รายวิชาทั้งหมด</div></div>
  </div>
  <div class="stat">
    <div class="stat-ico ic-orange"><?= icon('alert') ?></div>
    <div><div class="v"><?= number_format($noEnroll) ?></div><div class="l">นักเรียนที่ยังไม่ได้ลงทะเบียนวิชาใดเลย</div></div>
  </div>
</div>

<div class="alert alert-info">
  บัญชี <strong>ผู้ดูแลระบบ</strong> ดูแลบัญชีผู้ใช้ ทะเบียนนักเรียน และรายวิชา
  ส่วน <strong>คะแนนและงานค้างรายบุคคล</strong> เห็นได้เฉพาะครูผู้สอนของรายวิชานั้น
  เพื่อคุ้มครองข้อมูลส่วนบุคคลของนักเรียน
</div>

<div class="grid grid-2">
  <div class="card">
    <div class="card-head">
      <h2>รายวิชาที่ยังไม่มีครูผู้สอน<span class="sub">ต้องมอบหมายครูก่อน จึงจะเริ่มบันทึกคะแนนได้</span></h2>
      <span class="badge <?= $noTeacherCount ? 'badge-danger' : 'badge-success' ?>"><?= number_format($noTeacherCount) ?></span>
    </div>
    <div class="card-body tight">
      <?php if (!$noTeacher): ?>
        <div class="empty"><strong>ทุกรายวิชามีครูผู้สอนแล้ว 🎉</strong></div>
      <?php else: ?>
      <div class="table-wrap"><table class="tbl">
        <thead><tr><th>รหัส</th><th>ชื่อวิชา</th><th class="t-center">ชั้น/ห้อง</th><th class="col-act"></th></tr></thead>
        <tbody>
        <?php foreach ($noTeacher as $r): ?>
          <tr>
            <td class="t-nowrap t-strong"><?= e($r['subject_code']) ?></td>
            <td><?= e($r['subject_name']) ?></td>
            <td class="t-center t-small"><?= e(($r['class_level'] ?? '-') . '/' . ($r['room'] ?? '-')) ?></td>
            <td class="t-right">
              <a class="btn btn-sm btn-primary"
                 href="<?= e(url('teacher/subjects.php?action=form&id=' . (int)$r['id'])) ?>">มอบหมายครู</a>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php endif; ?>
    </div>
  </div>

  <div class="card">
    <div class="card-head">
      <h2>รายวิชาที่ยังไม่มีนักเรียน<span class="sub">ยังไม่ได้ลงทะเบียนเรียน</span></h2>
      <span class="badge <?= $noStudentCount ? 'badge-warning' : 'badge-success' ?>"><?= number_format($noStudentCount) ?></span>
    </div>
    <div class="card-body tight">
      <?php if (!$noStudent): ?>
        <div class="empty"><strong>ทุกรายวิชามีนักเรียนแล้ว 🎉</strong></div>
      <?php else: ?>
      <div class="table-wrap"><table class="tbl">
        <thead><tr><th>รหัส</th><th>ชื่อวิชา</th><th>ครูผู้สอน</th><th class="col-act"></th></tr></thead>
        <tbody>
        <?php foreach ($noStudent as $r): ?>
          <tr>
            <td class="t-nowrap t-strong"><?= e($r['subject_code']) ?></td>
            <td><?= e($r['subject_name']) ?>
              <div class="t-small t-muted"><?= e(($r['class_level'] ?? '-') . '/' . ($r['room'] ?? '-')) ?></div></td>
            <td class="t-small"><?= e($r['teacher_name'] ?? '—') ?></td>
            <td class="t-right">
              <a class="btn btn-sm btn-light"
                 href="<?= e(url('teacher/subjects.php?action=enroll&id=' . (int)$r['id'])) ?>">ลงทะเบียน</a>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php endif; ?>
    </div>
  </div>
</div>

<div class="card">
  <div class="card-head">
    <h2>ภาระงานของครูผู้สอน<span class="sub">จำนวนรายวิชาและนักเรียนที่ดูแล (10 อันดับแรก)</span></h2>
    <a class="btn btn-light btn-sm" href="<?= e(url('teacher/users.php')) ?>">จัดการผู้ใช้</a>
  </div>
  <div class="card-body tight">
    <?php if (!$teacherLoad): ?>
      <div class="empty"><strong>ยังไม่มีบัญชีครูผู้สอน</strong>
        <div style="margin-top:12px"><a class="btn btn-primary" href="<?= e(url('teacher/users.php?action=form')) ?>">เพิ่มผู้ใช้</a></div>
      </div>
    <?php else: ?>
    <div class="table-wrap"><table class="tbl">
      <thead><tr>
        <th>ครูผู้สอน</th><th>ชื่อผู้ใช้</th>
        <th class="t-center">รายวิชา</th><th class="t-center">นักเรียน</th>
        <th class="t-center">สถานะ</th><th class="t-nowrap">เข้าใช้ล่าสุด</th>
      </tr></thead>
      <tbody>
      <?php foreach ($teacherLoad as $r): ?>
        <tr>
          <td class="t-strong"><?= e($r['full_name']) ?></td>
          <td class="t-small t-muted"><?= e($r['username']) ?></td>
          <td class="t-center"><span class="badge badge-primary"><?= (int)$r['n_subjects'] ?></span></td>
          <td class="t-center"><span class="badge badge-muted"><?= number_format((int)$r['n_students']) ?></span></td>
          <td class="t-center">
            <?= (int)$r['is_active'] === 1
                  ? '<span class="badge badge-success">ใช้งาน</span>'
                  : '<span class="badge badge-muted">ระงับ</span>' ?>
          </td>
          <td class="t-small t-muted t-nowrap"><?= e(thai_date($r['last_login_at'], false)) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
  </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
