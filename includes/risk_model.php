<?php
/** Pure PHP inference for the exported, synthetic-trained logistic regression. */
declare(strict_types=1);

const RISK_ML_FEATURES = [
    'missing_rate', 'late_rate', 'overdue_missing_rate', 'due_soon_count',
    'average_percent', 'score_missing', 'graded_fraction',
];

/** Read JSON only; never execute an artifact or accept a path from HTTP input. */
function risk_read_model(string $path): ?array
{
    try {
        if (!is_file($path) || !is_readable($path) || filesize($path) > 262144) return null;
        $raw = file_get_contents($path);
        if ($raw === false) return null;
        $m = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($m)
            || ($m['schema_version'] ?? null) !== 1
            || ($m['feature_schema'] ?? null) !== 'scorecheck-risk-features-v2'
            || ($m['feature_names'] ?? null) !== RISK_ML_FEATURES
            || ($m['model_kind'] ?? null) !== 'logistic_regression'
            || ($m['data_source'] ?? null) !== 'synthetic'
            || ($m['usage'] ?? null) !== 'demonstration_only'
            || ($m['target'] ?? null) !== 'missed_new_deadline_next_7d'
            || ($m['horizon_days'] ?? null) !== 7
            || !is_string($m['model_version'] ?? null)
            || !preg_match('/^logreg-synthetic-v1-[a-f0-9]{12}$/D', $m['model_version'])) return null;
        foreach (['imputer', 'mean', 'scale', 'coefficients'] as $key) {
            if (!is_array($m[$key] ?? null) || count($m[$key]) !== count(RISK_ML_FEATURES)
                || array_keys($m[$key]) !== range(0, count(RISK_ML_FEATURES) - 1)) return null;
            foreach ($m[$key] as $value) {
                if ((!is_int($value) && !is_float($value)) || !is_finite((float)$value)
                    || ($key === 'scale' && $value <= 0)) return null;
            }
        }
        foreach ([$m['intercept'] ?? null, $m['thresholds']['medium'] ?? null, $m['thresholds']['high'] ?? null] as $v) {
            if ((!is_int($v) && !is_float($v)) || !is_finite((float)$v)) return null;
        }
        if ($m['thresholds']['medium'] <= 0 || $m['thresholds']['medium'] >= $m['thresholds']['high']
            || $m['thresholds']['high'] >= 1 || ($m['dataset']['rows'] ?? 0) < 1000) return null;
        foreach (['train', 'validation', 'test'] as $split) {
            if (!is_int($m['dataset']['splits'][$split] ?? null) || $m['dataset']['splits'][$split] < 1) return null;
        }
        if (array_sum($m['dataset']['splits']) !== $m['dataset']['rows']) return null;
        foreach (RISK_ML_FEATURES as $name) {
            $bounds = $m['training_ranges'][$name] ?? null;
            if (!is_array($bounds) || count($bounds) !== 2) return null;
            foreach ($bounds as $v) if (!is_numeric($v) || !is_finite((float)$v)) return null;
            if ($bounds[0] > $bounds[1]) return null;
        }
        foreach (['accuracy', 'precision', 'recall', 'f1', 'roc_auc'] as $metric) {
            $v = $m['test'][$metric] ?? null;
            if (!is_numeric($v) || $v < 0 || $v > 1) return null;
        }
        $m['artifact_sha256'] = hash('sha256', $raw);
        return $m;
    } catch (Throwable $ex) {
        return null;
    }
}

function risk_model(): ?array
{
    static $loaded = false, $model = null;
    if (!$loaded) {
        $model = risk_read_model(__DIR__ . '/models/risk_synthetic_v1.json');
        $loaded = true;
    }
    return $model;
}

/** Raw SQL aggregates -> shared feature schema. Unknown grades remain null. */
function risk_ml_features(array $row): array
{
    $counts = ['total_assignments', 'missing_count', 'late_count', 'submitted_count',
               'overdue_missing_count', 'overdue_unrecorded_count', 'due_soon_count', 'graded_count'];
    foreach (array_merge($counts, ['score_sum', 'max_sum']) as $key) {
        if (!isset($row[$key]) || !is_numeric($row[$key]) || !is_finite((float)$row[$key]) || $row[$key] < 0) {
            throw new InvalidArgumentException('Incomplete or invalid aggregate: ' . $key);
        }
    }
    $total = (int)$row['total_assignments'];
    foreach ($counts as $key) {
        if ((float)$row[$key] !== (float)(int)$row[$key] || (int)$row[$key] > $total) {
            throw new InvalidArgumentException('Invalid assignment count: ' . $key);
        }
    }
    if ($row['overdue_missing_count'] > $row['missing_count'] || $row['score_sum'] > $row['max_sum']) {
        throw new InvalidArgumentException('Inconsistent score aggregates');
    }
    $den = max(1, $total);
    $average = (float)$row['max_sum'] > 0 ? round((float)$row['score_sum'] * 100 / (float)$row['max_sum'], 1) : null;
    return [
        'missing_rate' => (int)$row['missing_count'] / $den,
        'late_rate' => (int)$row['late_count'] / $den,
        'overdue_missing_rate' => (int)$row['overdue_missing_count'] / $den,
        'due_soon_count' => (int)$row['due_soon_count'],
        'average_percent' => $average,
        'score_missing' => $average === null ? 1 : 0,
        'graded_fraction' => (int)$row['graded_count'] / $den,
    ];
}

/** Applies fitted imputation, scaling and learned weights in exactly that order. */
function risk_ml_predict(array $row, array $model): array
{
    $raw = risk_ml_features($row);
    $z = (float)$model['intercept'];
    $contributions = [];
    $outOfRange = [];
    foreach (RISK_ML_FEATURES as $i => $name) {
        $value = $raw[$name] ?? $model['imputer'][$i];
        $effect = (($value - $model['mean'][$i]) / $model['scale'][$i]) * $model['coefficients'][$i];
        $z += $effect;
        $contributions[$name] = $effect;
        [$min, $max] = $model['training_ranges'][$name];
        if ($raw[$name] !== null && ($value < $min || $value > $max)) $outOfRange[] = $name;
    }
    // Numerically stable sigmoid, including extreme out-of-distribution inputs.
    $probability = $z >= 0 ? 1 / (1 + exp(-$z)) : exp($z) / (1 + exp($z));
    arsort($contributions);
    return ['probability' => $probability, 'input' => $raw, 'contributions' => $contributions,
            'logit' => $z, 'out_of_range' => $outOfRange];
}

/** A low probability must never stand in for unknown or inapplicable evidence. */
function risk_ml_assess(array $row, array $model): array
{
    $features = array_intersect_key($row, array_flip([
        'total_assignments', 'missing_count', 'late_count', 'submitted_count',
        'overdue_missing_count', 'overdue_unrecorded_count', 'due_soon_count',
        'graded_count', 'score_sum', 'max_sum',
    ]));
    $features['average_percent'] = (float)($row['max_sum'] ?? 0) > 0
        ? round((float)($row['score_sum'] ?? 0) * 100 / (float)$row['max_sum'], 1) : null;
    $features['_model'] = array_intersect_key($model, array_flip([
        'model_version', 'model_kind', 'data_source', 'target', 'horizon_days', 'feature_schema', 'artifact_sha256', 'thresholds',
    ]));
    $base = ['score' => null, 'level' => 'unknown', 'probability' => null,
             'model_kind' => 'logistic_regression', 'model_version' => $model['model_version'],
             'data_source' => 'synthetic', 'features' => $features, 'recommendations' => [], 'out_of_range' => []];
    try {
        $prediction = risk_ml_predict($row, $model);
    } catch (InvalidArgumentException $ex) {
        return $base + ['reasons' => ['ข้อมูลไม่ครบหรือไม่สอดคล้อง กรุณาตรวจสถานะและคะแนนก่อนประเมิน']];
    }
    if ((int)$row['due_soon_count'] < 1) {
        return $base + ['reasons' => ['ไม่มีงานที่ยังเปิดอยู่และครบกำหนดใน 7 วันถัดไป จึงไม่อยู่ในขอบเขตการทำนายนี้']];
    }
    $observed = (int)$row['submitted_count'] + (int)$row['late_count'] + (int)$row['overdue_missing_count'];
    if ($observed < 3) {
        return $base + ['reasons' => ['มีประวัติสถานะงานที่ยืนยันแล้วน้อยกว่า 3 ชิ้น ยังไม่ประเมินความเสี่ยง']];
    }
    $labels = [
        'missing_rate' => 'สัดส่วนงานที่ยังไม่ส่ง', 'late_rate' => 'สัดส่วนงานส่งช้า',
        'overdue_missing_rate' => 'สัดส่วนงานไม่ส่งที่เลยกำหนด',
        'due_soon_count' => 'จำนวนงานครบกำหนดใน 7 วัน', 'average_percent' => 'คะแนนเฉลี่ย',
        'score_missing' => 'การไม่มีคะแนนที่บันทึก', 'graded_fraction' => 'สัดส่วนงานที่มีคะแนน',
    ];
    $reasons = [];
    foreach ($prediction['contributions'] as $name => $effect) {
        if ($effect > 0.02) $reasons[] = $labels[$name] . ' มีส่วนเพิ่มค่าทำนายเมื่อเทียบกับค่าเฉลี่ยชุดฝึก';
        if (count($reasons) === 3) break;
    }
    if (!$reasons) $reasons[] = 'ตัวแปรที่มีอยู่ให้ค่าทำนายต่ำเมื่อเทียบกับข้อมูลสังเคราะห์ที่ใช้ฝึก';
    if ((int)$row['overdue_unrecorded_count'] > 0) $reasons[] = 'มีสถานะเลยกำหนดที่รอบันทึก ไม่ได้นับเป็นการไม่ส่งที่ยืนยันแล้ว';
    if ($prediction['out_of_range']) $reasons[] = 'บางตัวแปรอยู่นอกช่วงข้อมูลฝึก ค่าทำนายนี้ควรตรวจสอบเพิ่มเติม';
    $p = $prediction['probability'];
    $base['score'] = round($p * 100, 2);
    $base['probability'] = $p;
    $base['level'] = $p >= $model['thresholds']['high'] ? 'high' : ($p >= $model['thresholds']['medium'] ? 'medium' : 'low');
    $base['features']['model_input'] = $prediction['input'];
    $base['features']['contributions_log_odds'] = $prediction['contributions'];
    $base['out_of_range'] = $prediction['out_of_range'];
    $base['recommendations'] = (int)$row['overdue_missing_count'] > 0
        ? ['ตรวจสอบงานที่ยังไม่ส่งร่วมกับนักเรียน และช่วยแบ่งงานใกล้กำหนดเป็นช่วงสั้น ๆ']
        : ['ทบทวนกำหนดส่งใน 7 วันกับนักเรียน และตกลงแผนทำงานที่นักเรียนทำได้'];
    return $base + ['reasons' => $reasons];
}

/**
 * Counterfactual: overdue missing work is handed in now and therefore becomes late.
 * It changes only the stated fields; it does not claim the intervention caused an outcome.
 */
function risk_ml_simulate_resolved(array $row, int $resolved, array $model): array
{
    $available = min((int)($row['missing_count'] ?? 0), (int)($row['overdue_missing_count'] ?? 0));
    if ($resolved < 0 || $resolved > $available) {
        throw new InvalidArgumentException('Resolved count is outside the available overdue work.');
    }
    $scenario = $row;
    $scenario['missing_count'] = (int)$row['missing_count'] - $resolved;
    $scenario['overdue_missing_count'] = (int)$row['overdue_missing_count'] - $resolved;
    $scenario['late_count'] = (int)$row['late_count'] + $resolved;
    $risk = risk_ml_assess($scenario, $model);
    $risk['scenario'] = [
        'resolved_overdue' => $resolved,
        'assumption' => 'งานค้างที่เลยกำหนดถูกส่งและบันทึกเป็นส่งช้า คะแนนเฉลี่ยและตัวแปรอื่นคงเดิม',
    ];
    return $risk;
}

/** Translate model contributions and current evidence into a reviewable teacher plan. */
function risk_ml_coach(array $row, array $risk): array
{
    $level = (string)($risk['level'] ?? 'unknown');
    $headline = match ($level) {
        'high' => 'ควรตรวจข้อมูลและเริ่มติดตามภายในวันนี้',
        'medium' => 'ควรวางแผนร่วมกับนักเรียนภายใน 2–3 วัน',
        'low' => 'ค่าทำนายยังต่ำ ควรทบทวนกำหนดส่งและติดตามตามปกติ',
        default => 'ข้อมูลยังไม่พอสำหรับสร้างแผนจากค่าทำนาย',
    };

    $steps = [];
    if ((int)($row['overdue_unrecorded_count'] ?? 0) > 0) {
        $steps[] = [
            'title' => 'ตรวจสถานะก่อนตัดสินใจ',
            'detail' => 'มีงานเลยกำหนดที่ยังรอบันทึก ' . (int)$row['overdue_unrecorded_count']
                . ' ชิ้น ยืนยันกับนักเรียนก่อนว่าได้รับงานแล้วหรือยัง',
        ];
    }
    if ((int)($row['overdue_missing_count'] ?? 0) > 0) {
        $steps[] = [
            'title' => 'เลือกงานค้างที่ปิดได้เร็วที่สุด',
            'detail' => 'ทบทวนงานไม่ส่งที่เลยกำหนด ' . (int)$row['overdue_missing_count']
                . ' ชิ้น แล้วตกลงงานแรกและวันที่ส่งที่ทำได้จริง',
        ];
    }
    if ((int)($row['due_soon_count'] ?? 0) > 0) {
        $steps[] = [
            'title' => 'จัดแผน 7 วัน',
            'detail' => 'มีงานเปิดที่ครบกำหนด ' . (int)$row['due_soon_count']
                . ' ชิ้น แบ่งเป็นเป้าหมายย่อยและกำหนดจุดติดตามหนึ่งครั้งก่อนวันส่ง',
        ];
    }
    $average = $risk['features']['average_percent'] ?? null;
    if ($average === null) {
        $steps[] = [
            'title' => 'ตรวจความครบถ้วนของคะแนน',
            'detail' => 'ยังไม่มีคะแนนเฉลี่ยที่ใช้ได้ ตรวจว่าครูบันทึกคะแนนที่ตรวจแล้วครบหรือไม่',
        ];
    } elseif ((float)$average < 65) {
        $steps[] = [
            'title' => 'เสริมความเข้าใจก่อนมอบหมายงานถัดไป',
            'detail' => 'คะแนนเฉลี่ยปัจจุบัน ' . num((float)$average)
                . '% ควรให้ข้อเสนอแนะเฉพาะจุดหรือเวลาปรึกษาสั้น ๆ',
        ];
    }
    if (!$steps) {
        $steps[] = [
            'title' => 'ติดตามตามรอบปกติ',
            'detail' => 'ยังไม่พบรายการเร่งด่วนจากข้อมูลที่บันทึก ตรวจสอบอีกครั้งเมื่อมีงานหรือคะแนนใหม่',
        ];
    }

    $factorLabels = [
        'missing_rate' => 'สัดส่วนงานยังไม่ส่ง',
        'late_rate' => 'สัดส่วนงานส่งช้า',
        'overdue_missing_rate' => 'สัดส่วนงานไม่ส่งที่เลยกำหนด',
        'due_soon_count' => 'จำนวนงานครบกำหนดใน 7 วัน',
        'average_percent' => 'คะแนนเฉลี่ย',
        'score_missing' => 'การไม่มีคะแนนที่บันทึก',
        'graded_fraction' => 'สัดส่วนงานที่มีคะแนน',
    ];
    $effects = (array)($risk['features']['contributions_log_odds'] ?? []);
    uksort($effects, static fn(string $a, string $b): int => abs((float)$effects[$b]) <=> abs((float)$effects[$a]));
    $factors = [];
    foreach ($effects as $name => $effect) {
        $factors[] = [
            'key' => $name,
            'label' => $factorLabels[$name] ?? $name,
            'effect' => (float)$effect,
            'direction' => $effect > 0 ? 'increase' : ($effect < 0 ? 'decrease' : 'neutral'),
        ];
    }

    return ['headline' => $headline, 'steps' => array_slice($steps, 0, 4), 'factors' => $factors];
}
