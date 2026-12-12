<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__ . '/../includes/risk_model.php';

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$model = risk_model();
check($model !== null, 'The exported model must load.');
$cases = json_decode(file_get_contents(__DIR__ . '/../ml/artifacts/parity_cases.json'), true, 32, JSON_THROW_ON_ERROR);
check(count($cases) === 1000, 'Exactly 1000 sampled parity fixtures required.');
$maximumError = 0.0;
foreach ($cases as $case) {
    $prediction = risk_ml_predict($case['row'], $model);
    $maximumError = max($maximumError, abs($prediction['probability'] - $case['probability']));
    check($prediction['probability'] >= 0 && $prediction['probability'] <= 1, 'Probability must be finite and bounded.');
    check(abs($prediction['logit'] - ($model['intercept'] + array_sum($prediction['contributions']))) < 1e-12,
        'Explanation contributions must reconstruct the actual logit.');
    $result = risk_ml_assess($case['row'], $model);
    if ($result['score'] !== null) {
        $expectedLevel = $case['probability'] >= $model['thresholds']['high'] ? 'high'
            : ($case['probability'] >= $model['thresholds']['medium'] ? 'medium' : 'low');
        check($result['level'] === $expectedLevel, 'Tier must use the unrounded probability.');
        check($result['features']['_model']['artifact_sha256'] === $model['artifact_sha256'], 'Persist provenance.');
    }
}
check($maximumError < 1e-12, 'PHP predictions must match scikit-learn across all 1000 sampled rows.');
$row = $cases[0]['row'];
$noFuture = array_replace($row, ['due_soon_count' => 0]);
check(risk_ml_assess($noFuture, $model)['score'] === null, 'No future tasks must not be interpreted as low risk.');
$unknown = array_replace($row, ['submitted_count' => 0, 'late_count' => 0, 'missing_count' => 0,
    'overdue_missing_count' => 0, 'overdue_unrecorded_count' => $row['total_assignments'] - $row['due_soon_count'],
    'graded_count' => 0, 'score_sum' => 0, 'max_sum' => 0]);
check(risk_ml_assess($unknown, $model)['score'] === null, 'All unrecorded records must remain unknown.');
$noGrades = array_replace($row, ['score_sum' => 0, 'max_sum' => 0, 'graded_count' => 0]);
$features = risk_ml_features($noGrades);
check($features['average_percent'] === null && $features['score_missing'] === 1, 'Missing grade is not zero.');
check(is_finite(risk_ml_predict($noGrades, $model)['probability']), 'Imputation must produce a valid prediction.');
$invalid = array_replace($row, ['missing_count' => -1]);
check(risk_ml_assess($invalid, $model)['score'] === null, 'Invalid inputs must not become a prediction.');
$incomplete = $row;
unset($incomplete['submitted_count']);
check(risk_ml_assess($incomplete, $model)['score'] === null, 'Incomplete inputs must not become a prediction.');
$extremeModel = $model;
$extremeModel['intercept'] = 100000.0;
check(risk_ml_predict($row, $extremeModel)['probability'] === 1.0, 'Positive extreme must not overflow.');
$extremeModel['intercept'] = -100000.0;
check(risk_ml_predict($row, $extremeModel)['probability'] === 0.0, 'Negative extreme must not overflow.');
$futureChanged = array_replace($row, ['future_missed_count' => 999, 'missed_new_deadline_next_7d' => 1 - $row['missed_new_deadline_next_7d']]);
check(risk_ml_predict($futureChanged, $model)['probability'] === risk_ml_predict($row, $model)['probability'],
    'Future labels must never influence inference.');
$scenarioCase = null;
foreach ($cases as $case) {
    $candidate = $case['row'];
    $observed = (int)$candidate['submitted_count'] + (int)$candidate['late_count'] + (int)$candidate['overdue_missing_count'];
    if ((int)$candidate['overdue_missing_count'] >= 2 && (int)$candidate['due_soon_count'] >= 1 && $observed >= 3) {
        $scenarioCase = $candidate;
        break;
    }
}
check($scenarioCase !== null, 'A reproducible eligible scenario fixture is required.');
$originalScenario = $scenarioCase;
$simulated = risk_ml_simulate_resolved($scenarioCase, 1, $model);
$manualScenario = array_replace($scenarioCase, [
    'missing_count' => (int)$scenarioCase['missing_count'] - 1,
    'overdue_missing_count' => (int)$scenarioCase['overdue_missing_count'] - 1,
    'late_count' => (int)$scenarioCase['late_count'] + 1,
]);
$manual = risk_ml_assess($manualScenario, $model);
check(abs((float)$simulated['probability'] - (float)$manual['probability']) < 1e-15,
    'What-if result must be a fresh prediction from the stated counterfactual fields.');
check($scenarioCase === $originalScenario, 'What-if simulation must not mutate the source row.');
check($simulated['scenario']['resolved_overdue'] === 1
    && str_contains($simulated['scenario']['assumption'], 'คะแนนเฉลี่ยและตัวแปรอื่นคงเดิม'),
    'What-if output must preserve its exact assumption.');
$rejectedScenario = false;
try {
    risk_ml_simulate_resolved($scenarioCase, (int)$scenarioCase['overdue_missing_count'] + 1, $model);
} catch (InvalidArgumentException $ex) {
    $rejectedScenario = true;
}
check($rejectedScenario, 'What-if must reject resolving more overdue work than exists.');
$coach = risk_ml_coach($scenarioCase, risk_ml_assess($scenarioCase, $model));
check($coach['headline'] !== '' && count($coach['steps']) >= 1, 'AI Coach must produce an actionable plan.');
check(count($coach['factors']) === count(RISK_ML_FEATURES), 'AI Coach must expose every learned model factor.');
for ($i = 1; $i < count($coach['factors']); $i++) {
    check(abs($coach['factors'][$i - 1]['effect']) >= abs($coach['factors'][$i]['effect']),
        'Coach factors must be ordered by absolute model contribution.');
}
// Mutate the artifact in a temporary fixture only, never the serving model.
$temp = tempnam(sys_get_temp_dir(), 'score-model-test-');
try {
    file_put_contents($temp, '{invalid');
    check(risk_read_model($temp) === null, 'Invalid JSON must fail closed.');
    $bad = $model; $bad['scale'][0] = 0;
    file_put_contents($temp, json_encode($bad));
    check(risk_read_model($temp) === null, 'Zero scales must be rejected.');
    $bad = $model; $bad['feature_names'] = array_reverse($bad['feature_names']);
    file_put_contents($temp, json_encode($bad));
    check(risk_read_model($temp) === null, 'Feature-order mismatch must be rejected.');
    $bad = $model; $bad['thresholds']['medium'] = 0.99;
    file_put_contents($temp, json_encode($bad));
    check(risk_read_model($temp) === null, 'Invalid thresholds must be rejected.');
} finally { unlink($temp); }
check(risk_read_model(__DIR__ . '/nonexistent-model.json') === null, 'Missing model must return null.');
echo 'PASS: 1000 sampled Python/PHP predictions, max absolute error=' . $maximumError . PHP_EOL;
echo 'PASS: missing data, future-label isolation, provenance, explanations, AI Coach, What-if, extreme inputs and corrupt artifacts.' . PHP_EOL;
