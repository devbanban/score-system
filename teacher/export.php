<?php
/**
 * ครู — ส่งออกข้อมูลเป็น CSV (เปิดด้วย Excel ได้ทันที มี BOM UTF-8)
 *
 *   ?type=gradebook&subject=N   ตารางคะแนนรวมของรายวิชา
 *   ?assignment=N               คะแนนของงานชิ้นเดียว
 *   ?type=student&student=N     คะแนนรายบุคคลทุกวิชา
 *   ?type=pending[&subject=N]   รายการงานค้าง
 *   ?type=students              รายชื่อนักเรียนทั้งหมด
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/report_data.php';

$type0 = (string)($_GET['type'] ?? '');
// รายชื่อนักเรียนเป็นงานทะเบียน (ผู้ดูแล) ส่วนไฟล์คะแนนเป็นงานวิชาการ (ครูผู้สอน)
$me    = ($type0 === 'students') ? require_admin() : require_grader();
$admin = is_admin();

$subjectIds = array_map('intval', array_column(subjects_for_teacher((int)$me['id'], $admin), 'id'));

$type         = (string)(input('type', 'GET') ?? '');
$subjectId    = (int)(input('subject', 'GET') ?? 0);
$studentId    = (int)(input('student', 'GET') ?? 0);
$assignmentId = (int)(input('assignment', 'GET') ?? 0);
if ($assignmentId > 0) $type = 'assignment';

/** ส่งไฟล์ CSV ออกไป */
function send_csv(string $filename, array $rows): never
{
    // ทำความสะอาดชื่อไฟล์เสมอ กันการแทรกอักขระลงในหัว HTTP
    $filename = safe_filename($filename, 'export') . '.csv';

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');
    header('Pragma: no-cache');
    header('Expires: 0');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");           // BOM ให้ Excel อ่านภาษาไทยถูกต้อง
    foreach ($rows as $row) {
        fputcsv($out, $row, ',', '"', '\\');   // ระบุครบทุกพารามิเตอร์ให้รองรับ PHP 8.4
    }
    fclose($out);
    exit;
}

$stamp = date('Ymd_Hi');

switch ($type) {

    /* ---------------------------------------- ตารางคะแนนรวมของรายวิชา */
    case 'gradebook':
        $book = gradebook($subjectId, $subjectIds);
        if (!$book) { http_response_code(404); exit('ไม่พบรายวิชา'); }

        $items = $book['assignments'];
        $rows  = [];
        $rows[] = ['สรุปคะแนนรายวิชา', $book['subject']['subject_code'] . ' ' . $book['subject']['subject_name']];
        $rows[] = ['ชั้น/ห้อง', ($book['subject']['class_level'] ?? '') . '/' . ($book['subject']['room'] ?? ''),
                   'ภาคเรียน', $book['subject']['term'], 'ปีการศึกษา', $book['subject']['academic_year']];
        $rows[] = [];

        $head = ['เลขที่', 'รหัสนักเรียน', 'ชื่อ-สกุล'];
        foreach ($items as $a) {
            $head[] = $a['title'] . ' (' . num((float)$a['max_score']) . ')';
        }
        array_push($head, 'คะแนนรวม', 'คะแนนเต็มที่ตรวจแล้ว', 'ร้อยละ', 'งานค้าง');
        $rows[] = $head;

        foreach ($book['rows'] as $i => $r) {
            $line = [
                $r['student']['number_in_room'] ?? ($i + 1),
                $r['student']['student_code'],
                student_name($r['student']),
            ];
            foreach ($items as $a) {
                $c = $r['cells'][(int)$a['id']] ?? null;
                $line[] = ($c && $c['score'] !== null)
                    ? num((float)$c['score'])
                    : (($c && $c['status'] === 'not_submitted') ? 'ยังไม่ส่ง' : '');
            }
            array_push($line, num($r['got']), num($r['full']), percent($r['got'], $r['full']), $r['outstanding']);
            $rows[] = $line;
        }
        send_csv('gradebook_' . $book['subject']['subject_code'] . '_' . $stamp, $rows);

    /* ---------------------------------------- คะแนนของงานชิ้นเดียว */
    case 'assignment':
        $st = db()->prepare(
            "SELECT a.*, sub.subject_code, sub.subject_name, sub.class_level, sub.room
             FROM assignments a JOIN subjects sub ON sub.id = a.subject_id WHERE a.id = ?"
        );
        $st->execute([$assignmentId]);
        $a = $st->fetch();
        if (!$a || !in_array((int)$a['subject_id'], $subjectIds, true)) {
            http_response_code(404); exit('ไม่พบรายการงาน');
        }

        $st = db()->prepare(
            "SELECT stu.student_code, stu.prefix, stu.first_name, stu.last_name,
                    stu.class_level, stu.room, stu.number_in_room,
                    sc.score, sc.status, sc.teacher_note, sc.graded_at
             FROM enrollments e
             JOIN students stu   ON stu.id = e.student_id
             LEFT JOIN scores sc ON sc.assignment_id = ? AND sc.student_id = stu.id
             WHERE e.subject_id = ?
             ORDER BY stu.number_in_room IS NULL, stu.number_in_room, stu.student_code"
        );
        $st->execute([$assignmentId, (int)$a['subject_id']]);

        $rows   = [];
        $rows[] = ['งาน', $a['title'], 'ประเภท', type_label($a['type']), 'คะแนนเต็ม', num((float)$a['max_score'])];
        $rows[] = ['รายวิชา', $a['subject_code'] . ' ' . $a['subject_name'],
                   'ห้อง', ($a['class_level'] ?? '') . '/' . ($a['room'] ?? ''),
                   'กำหนดส่ง', thai_date($a['due_date'])];
        $rows[] = [];
        $rows[] = ['เลขที่', 'รหัสนักเรียน', 'ชื่อ-สกุล', 'คะแนน', 'สถานะ', 'หมายเหตุ', 'บันทึกเมื่อ'];
        foreach ($st->fetchAll() as $r) {
            $rows[] = [
                $r['number_in_room'] ?? '',
                $r['student_code'],
                student_name($r),
                $r['score'] !== null ? num((float)$r['score']) : '',
                status_label($r['status'] ?? 'pending'),
                $r['teacher_note'] ?? '',
                $r['graded_at'] ? thai_date($r['graded_at']) : '',
            ];
        }
        send_csv('scores_' . $a['title'] . '_' . $stamp, $rows);

    /* ---------------------------------------- คะแนนรายบุคคล */
    case 'student':
        $data = student_report($studentId, $subjectIds);
        if (!$data) { http_response_code(404); exit('ไม่พบนักเรียน'); }
        $s = $data['student'];

        $rows   = [];
        $rows[] = ['รายงานคะแนนรายบุคคล'];
        $rows[] = ['รหัสนักเรียน', $s['student_code'], 'ชื่อ-สกุล', student_name($s),
                   'ชั้น/ห้อง', ($s['class_level'] ?? '') . '/' . ($s['room'] ?? '')];
        $rows[] = [];
        $rows[] = ['รายวิชา', 'รายการงาน', 'ประเภท', 'คะแนน', 'คะแนนเต็ม', 'สถานะ', 'กำหนดส่ง', 'หมายเหตุ'];
        foreach ($data['subjects'] as $sub) {
            foreach ($sub['items'] as $it) {
                $rows[] = [
                    $sub['subject_code'] . ' ' . $sub['subject_name'],
                    $it['title'], type_label($it['type']),
                    $it['score'] !== null ? num((float)$it['score']) : '',
                    num((float)$it['max_score']),
                    status_label($it['status'] ?? 'pending'),
                    thai_date($it['due_date'], false),
                    $it['teacher_note'] ?? '',
                ];
            }
        }
        $rows[] = [];
        $rows[] = ['รวม', '', '', num($data['totals']['got']), num($data['totals']['full']),
                   percent($data['totals']['got'], $data['totals']['full']) . '%',
                   'งานค้าง ' . $data['totals']['outstanding'] . ' ชิ้น'];
        send_csv('student_' . $s['student_code'] . '_' . $stamp, $rows);

    /* ---------------------------------------- งานค้าง */
    case 'pending':
        if (!$subjectIds) { send_csv('pending_' . $stamp, [['ไม่มีข้อมูล']]); }
        $in     = implode(',', array_fill(0, count($subjectIds), '?'));
        $params = $subjectIds;
        $where  = "a.subject_id IN ($in) AND sc.status IN ('pending','not_submitted')
                   AND EXISTS (SELECT 1 FROM enrollments en
                               WHERE en.subject_id = a.subject_id AND en.student_id = sc.student_id)";
        if ($subjectId > 0 && in_array($subjectId, $subjectIds, true)) {
            $where .= ' AND a.subject_id = ?';
            $params[] = $subjectId;
        }
        $st = db()->prepare(
            "SELECT stu.student_code, stu.prefix, stu.first_name, stu.last_name,
                    stu.class_level, stu.room, stu.phone,
                    sub.subject_code, sub.subject_name, a.title, a.due_date, sc.status
             FROM scores sc
             JOIN assignments a ON a.id = sc.assignment_id
             JOIN subjects sub  ON sub.id = a.subject_id
             JOIN students stu  ON stu.id = sc.student_id
             WHERE $where
             ORDER BY stu.class_level, stu.room, stu.student_code, a.due_date"
        );
        $st->execute($params);

        $rows   = [['รายงานงานค้างส่ง', 'พิมพ์เมื่อ', thai_date(date('Y-m-d H:i:s'))], []];
        $rows[] = ['รหัสนักเรียน', 'ชื่อ-สกุล', 'ชั้น/ห้อง', 'เบอร์โทร', 'รายวิชา', 'รายการงาน', 'กำหนดส่ง', 'สถานะ'];
        foreach ($st->fetchAll() as $r) {
            $rows[] = [
                $r['student_code'], student_name($r),
                ($r['class_level'] ?? '') . '/' . ($r['room'] ?? ''),
                $r['phone'] ?? '',
                $r['subject_code'] . ' ' . $r['subject_name'],
                $r['title'], thai_date($r['due_date'], false),
                status_label($r['status']),
            ];
        }
        send_csv('pending_' . $stamp, $rows);

    /* ---------------------------------------- รายชื่อนักเรียน */
    case 'students':
        $st = db()->query(
            "SELECT * FROM students
             ORDER BY class_level, room, number_in_room IS NULL, number_in_room, student_code"
        );
        $rows = [['student_code', 'prefix', 'first_name', 'last_name',
                  'class_level', 'room', 'number_in_room', 'email', 'phone']];
        foreach ($st->fetchAll() as $r) {
            $rows[] = [$r['student_code'], $r['prefix'], $r['first_name'], $r['last_name'],
                       $r['class_level'], $r['room'], $r['number_in_room'], $r['email'], $r['phone']];
        }
        send_csv('students_' . $stamp, $rows);

    default:
        http_response_code(400);
        exit('ไม่รู้จักประเภทการส่งออก');
}
