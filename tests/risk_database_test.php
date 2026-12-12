<?php
/** Integration fixtures are created and removed in one rolled-back transaction. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__ . '/../includes/risk_engine.php';
function db_check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
db_check(risk_schema_ready(), 'Risk tables must be installed.');
$pdo = db();
$before = (int)$pdo->query('SELECT COUNT(*) FROM risk_predictions')->fetchColumn();
$tag = 'MLTEST-' . bin2hex(random_bytes(6));
$pdo->beginTransaction();
try {
    $insert = static function (string $sql, array $params) use ($pdo): int {
        $pdo->prepare($sql)->execute($params);
        return (int)$pdo->lastInsertId();
    };
    $t1 = $insert('INSERT INTO users (username,password_hash,full_name) VALUES (?,?,?)', [$tag, 'unusable-test-hash', 'Synthetic test teacher']);
    $t2 = $insert('INSERT INTO users (username,password_hash,full_name) VALUES (?,?,?)', [$tag . '-2', 'unusable-test-hash', 'Synthetic second teacher']);
    $student = $insert('INSERT INTO students (student_code,password_hash,first_name,last_name) VALUES (?,?,?,?)', [$tag, 'unusable-test-hash', 'Synthetic', 'Fixture']);
    $s1 = $insert('INSERT INTO subjects (subject_code,subject_name,teacher_id) VALUES (?,?,?)', [$tag, 'ML test subject', $t1]);
    $s2 = $insert('INSERT INTO subjects (subject_code,subject_name,teacher_id) VALUES (?,?,?)', [$tag . '-2', 'Other teacher subject', $t2]);
    $pdo->prepare('INSERT INTO enrollments (subject_id,student_id) VALUES (?,?),(?,?)')->execute([$s1,$student,$s2,$student]);
    $addTask = static function (int $subject, ?string $status, ?float $score, bool $future, bool $published = true) use ($insert, $pdo, $student): void {
        $due = date('Y-m-d H:i:s', time() + ($future ? 2 : -2) * 86400);
        $id = $insert('INSERT INTO assignments (subject_id,title,max_score,due_date,is_published) VALUES (?,?,?,?,?)',
            [$subject, 'Synthetic task', 10, $due, (int)$published]);
        if ($status !== null) $pdo->prepare('INSERT INTO scores (assignment_id,student_id,status,score) VALUES (?,?,?,?)')->execute([$id,$student,$status,$score]);
    };
    $addTask($s1, 'submitted', 8, false);
    $addTask($s1, 'submitted', 7, false);
    $addTask($s1, 'late', 6, false);
    $addTask($s1, 'not_submitted', null, false);
    $addTask($s1, 'pending', null, false);
    $addTask($s1, 'excused', null, false);
    $addTask($s1, 'pending', null, true);
    $addTask($s1, null, null, true); // Missing score row is still an open future task.
    $addTask($s1, 'not_submitted', null, false, false); // Unpublished must be excluded.
    $addTask($s2, 'not_submitted', null, false); // Other teacher's data must be excluded.
    $rows = risk_build_rows($t1, $s1);
    db_check(count($rows) === 1, 'One enrolled student expected.');
    $r = $rows[0];
    foreach (['total_assignments'=>8, 'missing_count'=>1, 'late_count'=>1, 'submitted_count'=>2,
              'overdue_missing_count'=>1, 'overdue_unrecorded_count'=>1, 'due_soon_count'=>2,
              'graded_count'=>3, 'score_sum'=>21, 'max_sum'=>30] as $key => $expected) {
        db_check((float)$r[$key] === (float)$expected, 'Incorrect scoped aggregate: ' . $key);
    }
    db_check(risk_build_rows($t1, $s2) === [], 'Foreign subject must return no data.');
    $scoped = risk_feature_rows($t1, $s1, $student);
    db_check(count($scoped) === 1 && (int)$scoped[0]['id'] === $student,
        'AI Coach must retrieve exactly the requested student inside the teacher scope.');
    db_check(risk_feature_rows($t1, $s1, $student + 999999) === [],
        'AI Coach must not substitute another student when the requested student is absent.');
    db_check($r['risk']['model_kind'] === 'logistic_regression', 'Serving path must use trained model.');
    db_check($r['risk']['score'] !== null, 'Eligible records must get a probability.');
    $predictionId = risk_save_snapshot($t1, $s1, $r);
    $stmt = $pdo->prepare('SELECT * FROM risk_predictions WHERE id=?');
    $stmt->execute([$predictionId]);
    $saved = $stmt->fetch();
    $features = json_decode($saved['features'], true, 32, JSON_THROW_ON_ERROR);
    db_check($saved['model_kind'] === 'logistic_regression', 'Model kind must survive storage.');
    db_check($saved['model_version'] === risk_model()['model_version'], 'Correct model version must be saved.');
    db_check($features['_model']['data_source'] === 'synthetic', 'Training provenance must be preserved.');
    db_check($features['_model']['artifact_sha256'] === risk_model()['artifact_sha256'], 'Artifact identity must survive storage.');
    db_check(abs((float)$saved['risk_score'] - $r['risk']['score']) < 0.001, 'Decimal probability score must not be truncated.');
    $r['risk'] = risk_ml_assess(array_replace($r, ['due_soon_count'=>0]), risk_model());
    $rejected = false;
    try { risk_save_snapshot($t1, $s1, $r); } catch (InvalidArgumentException $ex) { $rejected = true; }
    db_check($rejected, 'Unknown results must not be saved as risk predictions.');
} finally {
    $pdo->rollBack();
}
db_check((int)$pdo->query('SELECT COUNT(*) FROM risk_predictions')->fetchColumn() === $before, 'No test predictions may remain.');
echo "PASS: scoped SQL aggregates, student-level coach scope, missing/unpublished rows, ML inference, snapshot provenance, unknown guard; all fixtures rolled back.\n";
