<?php
/**
 * Create a visible, repeatable AI demo cohort in MySQL.
 *
 * Run from the project root:
 * /Applications/XAMPP/xamppfiles/bin/php -n database/seed_ai_demo.php
 *
 * The script only creates/updates records with the AIDEMO marker.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/../includes/risk_engine.php';

const AI_DEMO_STUDENTS = 300;
const AI_DEMO_SUBJECT_CODE = 'AIDEMO';
const AI_DEMO_YEAR = '2569';
const AI_DEMO_TERM = 1;

$pdo = db();
$teacher = $pdo->query("SELECT id FROM users WHERE username='teacher1' AND role='teacher' AND is_active=1 LIMIT 1")->fetchColumn();
if (!$teacher) {
    throw new RuntimeException('Active demo teacher teacher1 was not found.');
}
$teacherId = (int)$teacher;
$pdo->beginTransaction();

try {
    $subjectQuery = $pdo->prepare(
        'SELECT id FROM subjects
         WHERE subject_code=? AND academic_year=? AND term=? AND class_level=? AND room=?
         LIMIT 1'
    );
    $subjectQuery->execute([AI_DEMO_SUBJECT_CODE, AI_DEMO_YEAR, AI_DEMO_TERM, 'ม.4', 'AI']);
    $subjectId = (int)($subjectQuery->fetchColumn() ?: 0);
    if ($subjectId === 0) {
        $stmt = $pdo->prepare(
            'INSERT INTO subjects
                (subject_code,subject_name,class_level,room,academic_year,term,teacher_id,is_active)
             VALUES (?,?,?,?,?,?,?,1)'
        );
        $stmt->execute([
            AI_DEMO_SUBJECT_CODE, '[DEMO AI] การติดตามการส่งงาน',
            'ม.4', 'AI', AI_DEMO_YEAR, AI_DEMO_TERM, $teacherId,
        ]);
        $subjectId = (int)$pdo->lastInsertId();
    } else {
        $pdo->prepare(
            'UPDATE subjects SET subject_name=?, teacher_id=?, is_active=1 WHERE id=?'
        )->execute(['[DEMO AI] การติดตามการส่งงาน', $teacherId, $subjectId]);
    }

    $passwordHash = '$2y$12$Sf0bK1fyM3ctk5yMHDOc9eT19d69X4v6Rfkf/9DMdtBYD0EcEs9T6';
    $upsertStudent = $pdo->prepare(
        'INSERT INTO students
            (student_code,password_hash,prefix,first_name,last_name,class_level,room,number_in_room,is_active,must_change_password)
         VALUES (?,?,?,?,?,?,?,?,1,1)
         ON DUPLICATE KEY UPDATE
            prefix=VALUES(prefix),first_name=VALUES(first_name),last_name=VALUES(last_name),
            class_level=VALUES(class_level),room=VALUES(room),number_in_room=VALUES(number_in_room),is_active=1'
    );
    $studentIdByNumber = [];
    for ($i = 1; $i <= AI_DEMO_STUDENTS; $i++) {
        $code = 'AIDEMO26' . str_pad((string)$i, 4, '0', STR_PAD_LEFT);
        $room = (string)(intdiv($i - 1, 50) + 1);
        $number = (($i - 1) % 50) + 1;
        $upsertStudent->execute([
            $code, $passwordHash, null, 'นักเรียน AI สาธิต',
            'คนที่ ' . str_pad((string)$i, 3, '0', STR_PAD_LEFT),
            'ม.4', $room, $number,
        ]);
    }
    $studentRows = $pdo->query(
        "SELECT id,student_code FROM students WHERE student_code LIKE 'AIDEMO26%' ORDER BY student_code LIMIT " . AI_DEMO_STUDENTS
    )->fetchAll();
    if (count($studentRows) !== AI_DEMO_STUDENTS) {
        throw new RuntimeException('Could not resolve all AI demo students.');
    }
    foreach ($studentRows as $studentRow) {
        $number = (int)substr((string)$studentRow['student_code'], -4);
        if ($number >= 1 && $number <= AI_DEMO_STUDENTS) {
            $studentIdByNumber[$number] = (int)$studentRow['id'];
        }
    }
    if (count($studentIdByNumber) !== AI_DEMO_STUDENTS) {
        throw new RuntimeException('AI demo student codes are incomplete.');
    }

    $enroll = $pdo->prepare('INSERT IGNORE INTO enrollments (subject_id,student_id) VALUES (?,?)');
    foreach ($studentIdByNumber as $studentId) {
        $enroll->execute([$subjectId, $studentId]);
    }

    $anchor = new DateTimeImmutable('today 16:00:00');
    $assignmentSpecs = [];
    for ($j = 1; $j <= 12; $j++) {
        $daysAgo = (13 - $j) * 7;
        $assignmentSpecs[] = [
            'title' => sprintf('[AI-DEMO] งานย้อนหลัง %02d', $j),
            'type' => $j % 4 === 0 ? 'quiz' : 'homework',
            'due' => $anchor->modify("-{$daysAgo} days")->format('Y-m-d H:i:s'),
            'future' => false,
        ];
    }
    foreach ([2, 4, 6] as $index => $daysAhead) {
        $assignmentSpecs[] = [
            'title' => sprintf('[AI-DEMO] งานใกล้กำหนด %02d', $index + 1),
            'type' => $index === 2 ? 'project' : 'homework',
            'due' => $anchor->modify("+{$daysAhead} days")->format('Y-m-d H:i:s'),
            'future' => true,
        ];
    }

    $findAssignment = $pdo->prepare('SELECT id FROM assignments WHERE subject_id=? AND title=? LIMIT 1');
    $insertAssignment = $pdo->prepare(
        'INSERT INTO assignments
            (subject_id,title,type,max_score,weight,due_date,description,is_published)
         VALUES (?,?,?,100,1,?,?,1)'
    );
    $updateAssignment = $pdo->prepare(
        'UPDATE assignments
         SET type=?,max_score=100,weight=1,due_date=?,description=?,is_published=1
         WHERE id=?'
    );
    $assignmentIds = [];
    foreach ($assignmentSpecs as $spec) {
        $findAssignment->execute([$subjectId, $spec['title']]);
        $assignmentId = (int)($findAssignment->fetchColumn() ?: 0);
        $description = 'ข้อมูลสังเคราะห์สำหรับสาธิต AI ห้ามใช้แทนหลักฐานของนักเรียนจริง';
        if ($assignmentId === 0) {
            $insertAssignment->execute([
                $subjectId, $spec['title'], $spec['type'], $spec['due'], $description,
            ]);
            $assignmentId = (int)$pdo->lastInsertId();
        } else {
            $updateAssignment->execute([$spec['type'], $spec['due'], $description, $assignmentId]);
        }
        $assignmentIds[] = ['id' => $assignmentId, 'future' => $spec['future']];
    }

    $upsertScore = $pdo->prepare(
        'INSERT INTO scores
            (assignment_id,student_id,score,status,teacher_note,graded_by,graded_at)
         VALUES (?,?,?,?,?,?,?)
         ON DUPLICATE KEY UPDATE
            score=VALUES(score),status=VALUES(status),teacher_note=VALUES(teacher_note),
            graded_by=VALUES(graded_by),graded_at=VALUES(graded_at)'
    );
    foreach ($studentIdByNumber as $i => $studentId) {
        $profile = intdiv($i - 1, 100); // 0=low, 1=medium, 2=high
        foreach ($assignmentIds as $assignmentIndex => $assignment) {
            if ($assignment['future']) {
                $upsertScore->execute([
                    $assignment['id'], $studentId, null, 'pending',
                    'ข้อมูลสังเคราะห์: งานยังเปิดอยู่', null, null,
                ]);
                continue;
            }
            $j = $assignmentIndex + 1;
            $bucket = ($i * 37 + $j * 17) % 100;
            [$missingLimit, $lateLimit, $baseScore] = match ($profile) {
                0 => [5, 17, 88],
                1 => [30, 60, 72],
                default => [65, 85, 55],
            };
            if ($bucket < $missingLimit) {
                $status = 'not_submitted';
                $score = null;
                $gradedAt = null;
            } elseif ($bucket < $lateLimit) {
                $status = 'late';
                $score = max(0, min(100, $baseScore - 5 + (($i * 11 + $j * 7) % 15) - 7));
                $gradedAt = $anchor->format('Y-m-d H:i:s');
            } else {
                $status = 'submitted';
                $score = max(0, min(100, $baseScore + (($i * 11 + $j * 7) % 15) - 7));
                $gradedAt = $anchor->format('Y-m-d H:i:s');
            }
            $upsertScore->execute([
                $assignment['id'], $studentId, $score, $status,
                'ข้อมูลสังเคราะห์สำหรับสาธิต AI', $teacherId, $gradedAt,
            ]);
        }
    }

    $pdo->commit();
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    throw $exception;
}

$rows = risk_build_rows($teacherId, $subjectId);
$levels = ['high' => 0, 'medium' => 0, 'low' => 0, 'unknown' => 0];
foreach ($rows as $row) {
    $levels[$row['risk']['level']]++;
}
echo json_encode([
    'subject_id' => $subjectId,
    'subject_code' => AI_DEMO_SUBJECT_CODE,
    'students' => count($rows),
    'assignments' => count($assignmentIds),
    'scores' => count($rows) * count($assignmentIds),
    'risk_levels' => $levels,
    'model_version' => risk_model()['model_version'] ?? RISK_MODEL_VERSION,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
