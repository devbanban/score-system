<?php
/**
 * ครู — แดชบอร์ด
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me = require_teacher();

// ผู้ดูแลระบบใช้หน้าภาพรวมงานทะเบียนแทน (ไม่มีข้อมูลคะแนน)
if (is_admin()) {
    require __DIR__ . '/admin_dashboard.php';
    exit;
}
$admin = false;   // มาถึงบรรทัดนี้ได้เฉพาะครูผู้สอน

$subjects = subjects_for_teacher((int)$me['id'], $admin);
$ids      = array_column($subjects, 'id');

$stats = [
    'students' => 0, 'assignments' => 0, 'graded' => 0,
    'outstanding' => 0, 'not_submitted' => 0, 'ungraded' => 0,
];
$statusData = ['submitted' => 0, 'late' => 0, 'not_submitted' => 0, 'pending' => 0, 'excused' => 0];
$chartLabels = []; $chartValues = [];
$needGrading = []; $dueSoon = [];

// จำกัดขอบเขตด้วย teacher_id แทนการส่งรายการ id ทั้งหมดเข้า IN (...)
// เมื่อครูดูแลหลายร้อยวิชา รายการ IN จะยาวมากจนฐานข้อมูลเลือกใช้ index ไม่ได้
$scope  = $admin ? '' : ' WHERE sub.teacher_id = ?';
$scopeP = $admin ? [] : [(int)$me['id']];

if ($subjects) {
    $q = db()->prepare("SELECT COUNT(DISTINCT e.student_id)
                        FROM enrollments e JOIN subjects sub ON sub.id = e.subject_id" . $scope);
    $q->execute($scopeP);
    $stats['students'] = (int)$q->fetchColumn();

    $q = db()->prepare("SELECT COUNT(*) FROM assignments a
                        JOIN subjects sub ON sub.id = a.subject_id" . $scope);
    $q->execute($scopeP);
    $stats['assignments'] = (int)$q->fetchColumn();

    // ไล่จาก subjects (กรอง teacher_id ด้วย index) -> assignments -> scores
    // และเช็คการลงทะเบียนด้วย EXISTS  ลำดับนี้ทำให้อ่านจาก index ix_score_asg_stu_status
    // ได้ทั้งหมดโดยไม่ต้องเปิดแถวจริงเลย (วัดแล้ว 52 ms -> 10 ms)
    $q = db()->prepare(
        "SELECT sc.status, COUNT(*) AS n
         FROM subjects sub
         JOIN assignments a ON a.subject_id = sub.id
         JOIN scores sc     ON sc.assignment_id = a.id"
         . $scope . ($scope ? ' AND ' : ' WHERE ') .
         "EXISTS (SELECT 1 FROM enrollments e
                  WHERE e.subject_id = sub.id AND e.student_id = sc.student_id)
         GROUP BY sc.status"
    );
    $q->execute($scopeP);
    foreach ($q->fetchAll() as $r) {
        $statusData[$r['status']] = (int)$r['n'];
    }
    $stats['not_submitted'] = $statusData['not_submitted'];
    $stats['ungraded']      = $statusData['pending'];
    $stats['outstanding']   = $statusData['not_submitted'] + $statusData['pending'];
    $stats['graded']        = $statusData['submitted'] + $statusData['late'];

    // คะแนนเฉลี่ยรายชิ้นงาน — เลือกงานล่าสุด 30 ชิ้นก่อน แล้วค่อยคำนวณค่าเฉลี่ย
    // (ถ้าคำนวณค่าเฉลี่ยของงานทุกชิ้นในโรงเรียนก่อนแล้วค่อยตัด 8 ชิ้น จะช้ามาก)
    $q = db()->prepare(
        "SELECT a.id, a.title, a.max_score, sub.subject_code,
                AVG(sc.score) AS avg_score, COUNT(sc.score) AS n_graded
         FROM (SELECT a2.id FROM assignments a2
               JOIN subjects sub2 ON sub2.id = a2.subject_id"
             . ($admin ? '' : ' WHERE sub2.teacher_id = ?') .
              " ORDER BY a2.id DESC LIMIT 30) recent
         JOIN assignments a ON a.id = recent.id
         JOIN subjects sub  ON sub.id = a.subject_id
         LEFT JOIN scores sc ON sc.assignment_id = a.id AND sc.score IS NOT NULL
         GROUP BY a.id, a.title, a.max_score, sub.subject_code
         HAVING n_graded > 0
         ORDER BY a.id DESC LIMIT 8"
    );
    $q->execute($scopeP);
    foreach (array_reverse($q->fetchAll()) as $r) {
        $chartLabels[] = mb_strimwidth($r['title'], 0, 30, '…');
        $chartValues[] = round(percent((float)$r['avg_score'], (float)$r['max_score']), 1);
    }

    // งานที่ยังบันทึกคะแนนไม่ครบ — คัดงานที่ใกล้กำหนดส่ง 100 ชิ้นแรกมาคำนวณ
    $q = db()->prepare(
        "SELECT a.id, a.title, a.due_date, a.max_score,
                sub.subject_code, sub.subject_name, sub.room,
                COUNT(sc.id) AS total,
                SUM(sc.status = 'pending') AS pending
         FROM (SELECT a2.id FROM assignments a2
               JOIN subjects sub2 ON sub2.id = a2.subject_id"
             . ($admin ? '' : ' WHERE sub2.teacher_id = ?') .
              " ORDER BY a2.due_date IS NULL, a2.due_date ASC LIMIT 100) pick
         JOIN assignments a ON a.id = pick.id
         JOIN subjects sub  ON sub.id = a.subject_id
         LEFT JOIN scores sc ON sc.assignment_id = a.id
         GROUP BY a.id, a.title, a.due_date, a.max_score,
                  sub.subject_code, sub.subject_name, sub.room
         HAVING pending > 0
         ORDER BY a.due_date IS NULL, a.due_date ASC LIMIT 8"
    );
    $q->execute($scopeP);
    $needGrading = $q->fetchAll();

    // นักเรียนที่ค้างงานมากที่สุด — คิดจากงานล่าสุด 200 ชิ้น
    // (ถ้าไล่ทุกชิ้นงานของทั้งโรงเรียนจะใช้เวลาหลายวินาที)
    $q = db()->prepare(
        "SELECT st.id, st.student_code, st.prefix, st.first_name, st.last_name,
                st.class_level, st.room, COUNT(*) AS n_out
         FROM (SELECT a2.id FROM assignments a2
               JOIN subjects sub2 ON sub2.id = a2.subject_id"
             . ($admin ? '' : ' WHERE sub2.teacher_id = ?') .
              " ORDER BY a2.id DESC LIMIT 200) pick
         JOIN assignments a  ON a.id = pick.id
         JOIN scores sc      ON sc.assignment_id = a.id
         JOIN enrollments e  ON e.subject_id = a.subject_id AND e.student_id = sc.student_id
         JOIN students st    ON st.id = sc.student_id
         WHERE sc.status IN ('pending','not_submitted')
         GROUP BY st.id, st.student_code, st.prefix, st.first_name, st.last_name,
                  st.class_level, st.room
         ORDER BY n_out DESC, st.student_code ASC LIMIT 8"
    );
    $q->execute($scopeP);
    $dueSoon = $q->fetchAll();
}

$pageTitle    = 'แดชบอร์ด';
$pageSubtitle = 'ภาพรวมคะแนนและงานค้างของรายวิชาที่คุณดูแล';
$activeNav    = 'dashboard';
$pageActions  = '<a class="btn btn-primary" href="' . e(url('teacher/grade.php')) . '">' . icon('check') . ' บันทึกคะแนน</a>';
require __DIR__ . '/../includes/header.php';
?>

<?php if (!$subjects): ?>
  <div class="card"><div class="empty">
    <strong>ยังไม่มีรายวิชาที่คุณดูแล</strong>
    เริ่มต้นด้วยการเพิ่มรายวิชา แล้วลงทะเบียนนักเรียนเข้าเรียน
    <div style="margin-top:14px"><a class="btn btn-primary" href="<?= e(url('teacher/subjects.php')) ?>">เพิ่มรายวิชา</a></div>
  </div></div>
<?php else: ?>

<div class="grid grid-4" style="margin-bottom:20px">
  <div class="stat">
    <div class="stat-ico ic-blue"><?= icon('book') ?></div>
    <div><div class="v"><?= count($subjects) ?></div><div class="l">รายวิชาที่ดูแล</div></div>
  </div>
  <div class="stat">
    <div class="stat-ico ic-purple"><?= icon('users') ?></div>
    <div><div class="v"><?= $stats['students'] ?></div><div class="l">นักเรียนทั้งหมด</div></div>
  </div>
  <div class="stat">
    <div class="stat-ico ic-cyan"><?= icon('file') ?></div>
    <div><div class="v"><?= $stats['assignments'] ?></div><div class="l">รายการงาน</div></div>
  </div>
  <div class="stat">
    <div class="stat-ico ic-red"><?= icon('alert') ?></div>
    <div><div class="v"><?= $stats['outstanding'] ?></div><div class="l">ช่องงานที่ยังค้าง/ยังไม่ตรวจ</div></div>
  </div>
</div>

<div class="grid grid-2">
  <div class="card">
    <div class="card-head"><h2>สัดส่วนสถานะการส่งงาน<span class="sub">นับจากทุกช่องคะแนนในรายวิชาที่ดูแล</span></h2></div>
    <div class="card-body"><div class="canvas-box"><canvas id="statusChart"></canvas></div></div>
  </div>

  <div class="card">
    <div class="card-head"><h2>คะแนนเฉลี่ยรายชิ้นงาน<span class="sub">คิดเป็นร้อยละของคะแนนเต็ม (8 ชิ้นล่าสุด)</span></h2></div>
    <div class="card-body">
      <div class="canvas-box">
        <?php if ($chartValues): ?><canvas id="avgChart"></canvas>
        <?php else: ?><div class="empty">ยังไม่มีคะแนนที่บันทึก</div><?php endif; ?>
      </div>
    </div>
  </div>
</div>

<div class="grid grid-2">
  <div class="card">
    <div class="card-head">
      <h2>งานที่ยังบันทึกคะแนนไม่ครบ</h2>
      <a class="btn btn-light btn-sm" href="<?= e(url('teacher/assignments.php')) ?>">ดูทั้งหมด</a>
    </div>
    <div class="card-body tight">
      <?php if (!$needGrading): ?>
        <div class="empty"><strong>บันทึกครบทุกชิ้นแล้ว 🎉</strong></div>
      <?php else: ?>
      <div class="table-wrap"><table class="tbl">
        <thead><tr><th>งาน</th><th class="t-center">ค้างตรวจ</th><th class="t-nowrap">กำหนดส่ง</th><th class="col-act"></th></tr></thead>
        <tbody>
        <?php foreach ($needGrading as $r): ?>
          <tr>
            <td>
              <div class="t-strong"><?= e($r['title']) ?></div>
              <div class="t-small t-muted"><?= e($r['subject_code'] . ' · ' . $r['subject_name']) ?> (ห้อง <?= e($r['room']) ?>)</div>
            </td>
            <td class="t-center"><span class="badge badge-warning"><?= (int)$r['pending'] ?>/<?= (int)$r['total'] ?></span></td>
            <td class="t-nowrap t-small"><?= e(thai_date($r['due_date'], false)) ?></td>
            <td class="t-right">
              <a class="btn btn-sm btn-primary" href="<?= e(url('teacher/grade.php?assignment=' . (int)$r['id'])) ?>">บันทึก</a>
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
      <h2>นักเรียนที่ค้างงานมากที่สุด<span class="sub">จากชิ้นงานล่าสุด 200 ชิ้น</span></h2>
      <a class="btn btn-light btn-sm" href="<?= e(url('teacher/pending.php')) ?>">ติดตามงานค้าง</a>
    </div>
    <div class="card-body tight">
      <?php if (!$dueSoon): ?>
        <div class="empty"><strong>ไม่มีนักเรียนค้างงาน 🎉</strong></div>
      <?php else: ?>
      <div class="table-wrap"><table class="tbl">
        <thead><tr><th>นักเรียน</th><th class="t-center">ชั้น/ห้อง</th><th class="t-center">งานค้าง</th></tr></thead>
        <tbody>
        <?php foreach ($dueSoon as $r): ?>
          <tr>
            <td>
              <div class="t-strong"><?= e(student_name($r)) ?></div>
              <div class="t-small t-muted">รหัส <?= e($r['student_code']) ?></div>
            </td>
            <td class="t-center t-small"><?= e(($r['class_level'] ?? '-') . '/' . ($r['room'] ?? '-')) ?></td>
            <td class="t-center"><span class="badge badge-danger"><?= (int)$r['n_out'] ?></span></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php endif; ?>
    </div>
  </div>
</div>

<?php
$extraScripts = '
<script src="' . e(url('assets/js/chart.min.js')) . '"></script>
<script>
(function(){
  if (typeof Chart === "undefined") return;
  Chart.defaults.font.family = "IBM Plex Sans Thai, system-ui, sans-serif";
  Chart.defaults.color = "#697386";

  var sEl = document.getElementById("statusChart");
  if (sEl) new Chart(sEl, {
    type: "doughnut",
    data: {
      labels: ["ส่งแล้ว","ส่งช้า","ยังไม่ส่ง","รอบันทึก","ยกเว้น"],
      datasets: [{
        data: ' . json_encode([
            $statusData['submitted'], $statusData['late'], $statusData['not_submitted'],
            $statusData['pending'], $statusData['excused'],
        ]) . ',
        backgroundColor: ["#16a34a","#d97706","#dc2626","#94a3b8","#0891b2"],
        borderWidth: 0
      }]
    },
    options: {
      responsive:true, maintainAspectRatio:false, cutout:"62%",
      plugins:{ legend:{ position:"bottom", labels:{ boxWidth:12, padding:14 } } }
    }
  });

  var aEl = document.getElementById("avgChart");
  if (aEl) new Chart(aEl, {
    type: "bar",
    data: {
      labels: ' . json_encode($chartLabels, JSON_UNESCAPED_UNICODE) . ',
      datasets: [{
        label: "คะแนนเฉลี่ย (%)",
        data: ' . json_encode($chartValues) . ',
        backgroundColor: "#2563eb", borderRadius: 6, maxBarThickness: 42
      }]
    },
    options: {
      responsive:true, maintainAspectRatio:false,
      plugins:{ legend:{ display:false } },
      scales:{
        y:{ beginAtZero:true, max:100, ticks:{ callback:function(v){return v+"%";} },
            grid:{ color:"#eef1f6" } },
        x:{ grid:{ display:false }, ticks:{ maxRotation:35, minRotation:0, font:{size:11} } }
      }
    }
  });
})();
</script>';
?>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
