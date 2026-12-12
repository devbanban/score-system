<?php
/**
 * ตัวช่วยดึงข้อมูลรายงาน (ใช้ร่วมกันระหว่าง reports.php, print.php, export.php)
 */
declare(strict_types=1);

/* ไฟล์นี้มีแต่นิยามฟังก์ชัน ถูก require จาก reports.php / print.php / export.php
   เท่านั้น ห้ามเปิดตรงผ่าน URL (ไม่ให้คนนอกเปิด session ทิ้งไว้โดยไม่จำเป็น) */
if (realpath(__FILE__) === realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''))) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/../includes/functions.php';

/**
 * ตารางคะแนนรวมของรายวิชา
 * @return array{subject:array,assignments:array,rows:array}|null
 */
function gradebook(int $subjectId, array $allowedSubjectIds): ?array
{
    if ($subjectId <= 0 || !in_array($subjectId, $allowedSubjectIds, true)) {
        return null;
    }
    $subject = get_subject($subjectId);
    if (!$subject) {
        return null;
    }

    $st = db()->prepare(
        "SELECT id, title, type, max_score, due_date
         FROM assignments WHERE subject_id = ?
         ORDER BY due_date IS NULL, due_date, id"
    );
    $st->execute([$subjectId]);
    $assignments = $st->fetchAll();

    $st = db()->prepare(
        "SELECT st.* FROM enrollments e JOIN students st ON st.id = e.student_id
         WHERE e.subject_id = ?
         ORDER BY st.number_in_room IS NULL, st.number_in_room, st.student_code"
    );
    $st->execute([$subjectId]);
    $students = $st->fetchAll();

    $st = db()->prepare(
        "SELECT sc.assignment_id, sc.student_id, sc.score, sc.status, sc.teacher_note
         FROM scores sc JOIN assignments a ON a.id = sc.assignment_id
         WHERE a.subject_id = ?"
    );
    $st->execute([$subjectId]);
    $map = [];
    foreach ($st->fetchAll() as $sc) {
        $map[(int)$sc['student_id']][(int)$sc['assignment_id']] = $sc;
    }

    $rows = [];
    foreach ($students as $s) {
        $sid   = (int)$s['id'];
        $cells = $map[$sid] ?? [];
        $got = 0.0; $full = 0.0; $out = 0;
        foreach ($assignments as $a) {
            $c = $cells[(int)$a['id']] ?? null;
            if ($c && $c['score'] !== null) {
                $got  += (float)$c['score'];
                $full += (float)$a['max_score'];
            }
            if (!$c || in_array($c['status'], ['pending', 'not_submitted'], true)) {
                $out++;
            }
        }
        $rows[] = [
            'student'     => $s,
            'cells'       => $cells,
            'got'         => $got,
            'full'        => $full,
            'outstanding' => $out,
        ];
    }

    return ['subject' => $subject, 'assignments' => $assignments, 'rows' => $rows];
}

/**
 * รายงานคะแนนของนักเรียน 1 คน (เฉพาะรายวิชาที่ครูมีสิทธิ์)
 * @return array{student:array,subjects:array,totals:array}|null
 */
function student_report(int $studentId, array $allowedSubjectIds): ?array
{
    if ($studentId <= 0) return null;

    $st = db()->prepare('SELECT * FROM students WHERE id = ?');
    $st->execute([$studentId]);
    $student = $st->fetch();
    if (!$student) return null;

    if (!$allowedSubjectIds) {
        return ['student' => $student, 'subjects' => [],
                'totals' => ['items' => 0, 'outstanding' => 0, 'got' => 0.0, 'full' => 0.0]];
    }

    $in = implode(',', array_fill(0, count($allowedSubjectIds), '?'));
    $st = db()->prepare(
        "SELECT sub.id AS subject_id, sub.subject_code, sub.subject_name,
                a.id AS assignment_id, a.title, a.type, a.max_score, a.due_date,
                sc.score, sc.status, sc.teacher_note
         FROM enrollments e
         JOIN subjects sub       ON sub.id = e.subject_id
         LEFT JOIN assignments a ON a.subject_id = sub.id
         LEFT JOIN scores sc     ON sc.assignment_id = a.id AND sc.student_id = e.student_id
         WHERE e.student_id = ? AND sub.id IN ($in)
         ORDER BY sub.subject_code, a.due_date IS NULL, a.due_date, a.id"
    );
    $st->execute([$studentId, ...$allowedSubjectIds]);

    $subjects = [];
    $totals   = ['items' => 0, 'outstanding' => 0, 'got' => 0.0, 'full' => 0.0];

    foreach ($st->fetchAll() as $r) {
        $key = (int)$r['subject_id'];
        if (!isset($subjects[$key])) {
            $subjects[$key] = [
                'subject_code' => $r['subject_code'],
                'subject_name' => $r['subject_name'],
                'items'        => [],
                'got'          => 0.0,
                'full'         => 0.0,
                'outstanding'  => 0,
            ];
        }
        if ($r['assignment_id'] === null) {
            continue;
        }
        $subjects[$key]['items'][] = $r;
        $totals['items']++;
        if ($r['score'] !== null) {
            $subjects[$key]['got']  += (float)$r['score'];
            $subjects[$key]['full'] += (float)$r['max_score'];
            $totals['got']  += (float)$r['score'];
            $totals['full'] += (float)$r['max_score'];
        }
        if (in_array($r['status'], ['pending', 'not_submitted'], true)) {
            $subjects[$key]['outstanding']++;
            $totals['outstanding']++;
        }
    }

    return ['student' => $student, 'subjects' => array_values($subjects), 'totals' => $totals];
}
