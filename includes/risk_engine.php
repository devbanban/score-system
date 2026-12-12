<?php
/**
 * เครื่องมือวิเคราะห์ความเสี่ยงการส่งงานสำหรับครู
 *
 * Python trains a synthetic demonstration model; PHP runs inference locally.
 * Keep the original baseline as an explicitly labelled fallback only.
 */
declare(strict_types=1);

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/risk_model.php';

const RISK_MODEL_VERSION = 'php-baseline-v1';

/** ตรวจว่าฐานข้อมูลได้รับการอัปเกรดสำหรับระบบวิเคราะห์ความเสี่ยงแล้ว */
function risk_schema_ready(): bool
{
    static $ready = null;
    if (is_bool($ready)) {
        return $ready;
    }

    try {
        $required = ['student_events', 'risk_predictions', 'interventions'];
        $found = db()->query(
            "SELECT table_name FROM information_schema.tables
             WHERE table_schema = DATABASE()
               AND table_name IN ('student_events','risk_predictions','interventions')"
        )->fetchAll(PDO::FETCH_COLUMN);
        $ready = count(array_intersect($required, $found)) === count($required);
    } catch (Throwable $ex) {
        $ready = false;
    }
    return $ready;
}

/**
 * บันทึกเหตุการณ์โดยไม่เก็บชื่อ อีเมล หรือข้อมูลติดต่อ
 * ถ้ายังไม่ได้รัน upgrade_ai.sql จะข้ามเพื่อไม่ให้หน้าบันทึกคะแนนเดิมเสีย
 */
function log_student_event(
    int $studentId,
    string $eventType,
    ?int $assignmentId,
    ?int $actorId,
    array $data = []
): void {
    if (!risk_schema_ready()) {
        return;
    }

    $allowed = ['score_changed', 'status_changed', 'score_imported'];
    if (!in_array($eventType, $allowed, true)) {
        return;
    }

    $json = $data ? json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
    $st = db()->prepare(
        'INSERT INTO student_events (student_id, assignment_id, actor_id, event_type, event_data)
         VALUES (?,?,?,?,?)'
    );
    $st->execute([$studentId, $assignmentId, $actorId, $eventType, $json]);
}

/** รวมตัวแปรที่ใช้ประเมินความเสี่ยง เฉพาะรายวิชาที่ครูคนนี้รับผิดชอบ */
function risk_feature_rows(int $teacherId, int $subjectId = 0, int $studentId = 0): array
{
    $where = 'sub.teacher_id = ? AND st.is_active = 1 AND sub.is_active = 1';
    $params = [$teacherId];
    if ($subjectId > 0) {
        $where .= ' AND sub.id = ?';
        $params[] = $subjectId;
    }
    if ($studentId > 0) {
        $where .= ' AND st.id = ?';
        $params[] = $studentId;
    }

    $sql = "SELECT st.id, st.student_code, st.prefix, st.first_name, st.last_name,
                   st.class_level, st.room, st.number_in_room,
                   COUNT(DISTINCT a.id) AS total_assignments,
                   SUM(CASE WHEN sc.status = 'not_submitted' THEN 1 ELSE 0 END) AS missing_count,
                   SUM(CASE WHEN sc.status = 'late' THEN 1 ELSE 0 END) AS late_count,
                   SUM(CASE WHEN sc.status = 'submitted' THEN 1 ELSE 0 END) AS submitted_count,
                   SUM(CASE WHEN sc.status = 'not_submitted' AND a.due_date < NOW()
                            THEN 1 ELSE 0 END) AS overdue_missing_count,
                   SUM(CASE WHEN a.id IS NOT NULL AND (sc.status = 'pending' OR sc.id IS NULL) AND a.due_date < NOW()
                            THEN 1 ELSE 0 END) AS overdue_unrecorded_count,
                   SUM(CASE WHEN a.id IS NOT NULL AND (sc.status IN ('pending','not_submitted') OR sc.id IS NULL)
                                  AND a.due_date > NOW() AND a.due_date <= DATE_ADD(NOW(), INTERVAL 7 DAY)
                            THEN 1 ELSE 0 END) AS due_soon_count,
                   SUM(CASE WHEN sc.score IS NOT NULL AND a.max_score > 0 THEN sc.score ELSE 0 END) AS score_sum,
                   SUM(CASE WHEN sc.score IS NOT NULL AND a.max_score > 0 THEN a.max_score ELSE 0 END) AS max_sum,
                   SUM(CASE WHEN sc.score IS NOT NULL AND a.max_score > 0 THEN 1 ELSE 0 END) AS graded_count
            FROM enrollments e
            JOIN subjects sub ON sub.id = e.subject_id
            JOIN students st ON st.id = e.student_id
            LEFT JOIN assignments a ON a.subject_id = sub.id AND a.is_published = 1
            LEFT JOIN scores sc ON sc.assignment_id = a.id AND sc.student_id = st.id
            WHERE $where
            GROUP BY st.id, st.student_code, st.prefix, st.first_name, st.last_name,
                     st.class_level, st.room, st.number_in_room";

    $st = db()->prepare($sql);
    $st->execute($params);
    return $st->fetchAll();
}

/** ประเมินความเสี่ยงจากตัวแปรหนึ่งแถว พร้อมเหตุผลที่อ่านได้ */
function risk_assess_baseline(array $row): array
{
    $missing = (int)$row['missing_count'];
    $late = (int)$row['late_count'];
    $overdueMissing = (int)$row['overdue_missing_count'];
    $overdueUnrecorded = (int)$row['overdue_unrecorded_count'];
    $dueSoon = (int)$row['due_soon_count'];
    $graded = (int)$row['graded_count'];
    $maxSum = (float)$row['max_sum'];
    $average = $maxSum > 0 ? round((float)$row['score_sum'] * 100 / $maxSum, 1) : null;

    // น้ำหนักรุ่น baseline ใช้เป็นเกณฑ์เริ่มต้นและต้องรายงานตรงไปตรงมาในงานวิจัย
    $score = ($missing * 16)
           + ($overdueMissing * 10)
           + ($late * 6)
           + ($overdueUnrecorded * 4)
           + ($dueSoon * 2);

    $reasons = [];
    if ($overdueMissing > 0) {
        $reasons[] = "มีงานที่ยืนยันว่าไม่ส่งและเลยกำหนด {$overdueMissing} ชิ้น";
    } elseif ($missing > 0) {
        $reasons[] = "มีงานที่ยืนยันว่าไม่ส่ง {$missing} ชิ้น";
    }
    if ($late > 0) {
        $reasons[] = "มีประวัติส่งช้า {$late} ชิ้น";
    }
    if ($overdueUnrecorded > 0) {
        $reasons[] = "มีงานเลยกำหนดที่ครูยังไม่บันทึกสถานะ {$overdueUnrecorded} ชิ้น";
    }
    if ($dueSoon > 0) {
        $reasons[] = "มีงานใกล้ครบกำหนดภายใน 7 วัน {$dueSoon} ชิ้น";
    }

    if ($average !== null) {
        if ($average < 50) {
            $score += 18;
            $reasons[] = "คะแนนเฉลี่ยปัจจุบัน {$average}% ต่ำกว่า 50%";
        } elseif ($average < 65) {
            $score += 10;
            $reasons[] = "คะแนนเฉลี่ยปัจจุบัน {$average}% ต่ำกว่า 65%";
        } elseif ($average < 75) {
            $score += 5;
            $reasons[] = "คะแนนเฉลี่ยปัจจุบัน {$average}% ต่ำกว่า 75%";
        }
    }

    $score = max(0, min(100, $score));
    $level = $score >= 60 ? 'high' : ($score >= 30 ? 'medium' : 'low');
    if (!$reasons) {
        $reasons[] = $graded > 0
            ? 'ยังไม่พบปัจจัยเสี่ยงจากข้อมูลที่บันทึก'
            : 'ข้อมูลคะแนนยังไม่เพียงพอ ควรติดตามต่อเนื่อง';
    }

    $features = [
        'total_assignments' => (int)$row['total_assignments'],
        'missing_count' => $missing,
        'late_count' => $late,
        'overdue_missing_count' => $overdueMissing,
        'overdue_unrecorded_count' => $overdueUnrecorded,
        'due_soon_count' => $dueSoon,
        'graded_count' => $graded,
        'average_percent' => $average,
    ];

    return ['score' => $score, 'level' => $level, 'reasons' => $reasons, 'features' => $features,
            'probability' => null, 'model_kind' => 'baseline', 'model_version' => RISK_MODEL_VERSION,
            'data_source' => 'manual_rules', 'recommendations' => [], 'out_of_range' => []];
}

/** Result carries its own model identity so snapshots cannot silently mislabel it. */
function risk_assess(array $row): array
{
    $model = risk_model();
    return $model ? risk_ml_assess($row, $model) : risk_assess_baseline($row);
}

/** สร้างรายการประเมินทั้งหมดและเรียงผู้ที่เสี่ยงสูงก่อน */
function risk_build_rows(int $teacherId, int $subjectId = 0): array
{
    $out = [];
    foreach (risk_feature_rows($teacherId, $subjectId) as $row) {
        $row['risk'] = risk_assess($row);
        $out[] = $row;
    }
    usort($out, static function (array $a, array $b): int {
        return [$b['risk']['score'], $b['missing_count'], $b['late_count'], $a['student_code']]
            <=> [$a['risk']['score'], $a['missing_count'], $a['late_count'], $b['student_code']];
    });
    return $out;
}

/** บันทึก snapshot เพื่อใช้ติดตามผลและสร้างชุดข้อมูลสำหรับฝึกโมเดลในอนาคต */
function risk_save_snapshot(int $teacherId, int $subjectId, array $row): int
{
    $risk = $row['risk'];
    if ($risk['score'] === null || $risk['level'] === 'unknown') {
        throw new InvalidArgumentException('Cannot save an unevaluated row as a prediction.');
    }
    $st = db()->prepare(
        'INSERT INTO risk_predictions
            (student_id, generated_by, scope_subject_id, risk_score, risk_level,
             features, reasons, model_kind, model_version)
         VALUES (?,?,?,?,?,?,?,?,?)'
    );
    $st->execute([
        (int)$row['id'], $teacherId, $subjectId > 0 ? $subjectId : null,
        (float)$risk['score'], $risk['level'],
        json_encode($risk['features'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        json_encode($risk['reasons'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        $risk['model_kind'], $risk['model_version'],
    ]);
    return (int)db()->lastInsertId();
}

function risk_level_label(string $level): string
{
    return match ($level) {
        'high' => 'เสี่ยงสูง',
        'medium' => 'ควรติดตาม',
        'unknown' => 'ยังไม่ประเมิน',
        default => 'ค่าทำนายต่ำ',
    };
}

function risk_level_badge(string $level): string
{
    $class = match ($level) {
        'high' => 'badge-danger',
        'medium' => 'badge-warning',
        'unknown' => 'badge-muted',
        default => 'badge-success',
    };
    return '<span class="badge ' . $class . '">' . e(risk_level_label($level)) . '</span>';
}

/* =====================================================================
   วงจรติดตามผลการช่วยเหลือ (ต้องรัน database/upgrade_ai2.sql ก่อน)

   ระบบเดิมตอบได้แค่ "ใครเสี่ยง" ส่วนนี้ตอบว่า "เตือนแล้วเกิดอะไรขึ้น"
   ซึ่งเป็นข้อมูลที่งานวิจัยระบบเตือนล่วงหน้าส่วนใหญ่ยังไม่มี
   ===================================================================== */

/** หน้าต่างติดตามเริ่มต้น — ตั้งให้ตรงกับช่วงที่โมเดลทำนาย (7 วัน) */
const RISK_FOLLOW_UP_DAYS = 7;

/** เพดานจำนวนแถวที่เขียน log ต่อการเปิดหน้าหนึ่งครั้ง กันห้องใหญ่เขียนทีเดียวเป็นพัน */
const RISK_ALERT_LOG_CAP = 400;

/** ค่าทำนายต้องเปลี่ยนอย่างน้อยกี่จุดร้อยละจึงนับว่าดีขึ้น/แย่ลง (กันการแกว่งเล็กน้อย) */
const RISK_FOLLOW_UP_MARGIN = 5.0;

/** ตรวจว่ารัน upgrade_ai2.sql แล้วหรือยัง หน้าเว็บจะได้ลดรูปแทนที่จะพัง */
function risk_followup_ready(): bool
{
    static $ready = null;
    if (is_bool($ready)) {
        return $ready;
    }
    if (!risk_schema_ready()) {
        return $ready = false;
    }
    try {
        $hasTable = (int)db()->query(
            "SELECT COUNT(*) FROM information_schema.tables
              WHERE table_schema = DATABASE() AND table_name = 'risk_alert_daily'"
        )->fetchColumn();
        $hasColumn = (int)db()->query(
            "SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema = DATABASE() AND table_name = 'interventions'
                AND column_name = 'outcome_status'"
        )->fetchColumn();
        $ready = $hasTable > 0 && $hasColumn > 0;
    } catch (Throwable $ex) {
        $ready = false;
    }
    return $ready;
}

/**
 * บันทึกว่าวันนี้ระบบเตือนครูเรื่องนักเรียนคนไหนบ้าง และครูเห็นคนไหนจริง
 *
 * เก็บแบบสรุปรายวัน — เปิดหน้าซ้ำกี่รอบก็เป็นแถวเดิม ตารางจึงไม่โตตามการใช้งาน
 * การมีแถวอยู่ = ถูกระบบ flag ส่วน seen = อยู่ในหน้าที่ครูเปิดดูจริง
 * แยกสองอย่างนี้ไว้เพื่อให้คำนวณกรวยได้ว่า "เตือนกี่คน ครูเห็นกี่คน"
 *
 * @param array $flagged นักเรียนระดับ high/medium ทั้งหมด (ก่อนแบ่งหน้า)
 * @param array $seenIds รหัสนักเรียนในหน้าที่ครูเปิดดูจริง
 */
function risk_log_alerts(int $teacherId, int $subjectId, array $flagged, array $seenIds): void
{
    if (!risk_followup_ready() || !$flagged) {
        return;
    }

    $seen = array_flip(array_map('intval', $seenIds));
    $scope = $subjectId > 0 ? $subjectId : 0;
    $placeholders = [];
    $params = [];

    foreach (array_slice($flagged, 0, RISK_ALERT_LOG_CAP) as $row) {
        $studentId = (int)$row['id'];
        $risk = $row['risk'];
        $placeholders[] = '(?,?,?,CURDATE(),?,?,?,1,NOW(),NOW())';
        array_push(
            $params,
            $teacherId,
            $studentId,
            $scope,
            $risk['level'],
            $risk['score'],
            isset($seen[$studentId]) ? 1 : 0
        );
    }
    if (!$placeholders) {
        return;
    }

    try {
        $st = db()->prepare(
            'INSERT INTO risk_alert_daily
                (teacher_id, student_id, subject_id, shown_on, risk_level, risk_score,
                 seen, view_count, first_at, last_at)
             VALUES ' . implode(',', $placeholders) . '
             ON DUPLICATE KEY UPDATE
                risk_level = VALUES(risk_level),
                risk_score = VALUES(risk_score),
                seen       = GREATEST(seen, VALUES(seen)),
                view_count = view_count + 1,
                last_at    = NOW()'
        );
        $st->execute($params);
    } catch (Throwable $ex) {
        // log เสียไม่ควรทำให้ครูใช้งานหน้าคัดกรองไม่ได้
        error_log('risk_log_alerts failed: ' . $ex->getMessage());
    }
}

/**
 * ทำเครื่องหมายขั้นถัดไปของกรวยให้นักเรียนหนึ่งคนในวันนี้
 * $step รับได้เฉพาะ coach_opened / intervened (คัดค่าก่อนนำไปต่อสตริง)
 */
function risk_mark_alert_step(
    int $teacherId,
    int $studentId,
    int $subjectId,
    string $step,
    ?string $level = null,
    ?float $score = null
): void {
    if (!risk_followup_ready() || !in_array($step, ['coach_opened', 'intervened'], true)) {
        return;
    }
    $scope = $subjectId > 0 ? $subjectId : 0;
    $level = in_array($level, ['low', 'medium', 'high', 'unknown'], true) ? $level : 'unknown';

    try {
        $st = db()->prepare(
            "INSERT INTO risk_alert_daily
                (teacher_id, student_id, subject_id, shown_on, risk_level, risk_score,
                 seen, {$step}, view_count, first_at, last_at)
             VALUES (?,?,?,CURDATE(),?,?,1,1,0,NOW(),NOW())
             ON DUPLICATE KEY UPDATE {$step} = 1, seen = 1, last_at = NOW()"
        );
        $st->execute([$teacherId, $studentId, $scope, $level, $score]);
    } catch (Throwable $ex) {
        error_log('risk_mark_alert_step failed: ' . $ex->getMessage());
    }
}

/**
 * ตัดสินผลการช่วยเหลือ
 *
 * ยึด "งานค้างที่เลยกำหนดปิดได้กี่ชิ้น" เป็นเกณฑ์หลัก เพราะเป็นสิ่งที่ครูกับนักเรียน
 * ทำได้จริงและตรวจสอบได้ ส่วนค่าทำนายใช้เป็นเกณฑ์รองเมื่อจำนวนงานเท่าเดิม
 *
 * เกณฑ์ 5 จุดร้อยละตั้งไว้เพื่อกันการแกว่งเล็กน้อย ไม่ได้ผ่านการตรวจสอบเชิงการศึกษา
 * และผลนี้เป็นการสังเกตก่อน/หลัง ไม่ใช่การพิสูจน์ว่าการช่วยเหลือเป็นสาเหตุ
 */
function risk_followup_verdict(?int $resolved, ?float $baseScore, ?float $nowScore): string
{
    if ($resolved !== null && $resolved > 0) {
        return 'improved';
    }
    if ($resolved !== null && $resolved < 0) {
        return 'worsened';
    }
    if ($baseScore === null || $nowScore === null) {
        return $resolved === null ? 'no_data' : 'unchanged';
    }
    $diff = $nowScore - $baseScore;
    if ($diff <= -RISK_FOLLOW_UP_MARGIN) {
        return 'improved';
    }
    if ($diff >= RISK_FOLLOW_UP_MARGIN) {
        return 'worsened';
    }
    return 'unchanged';
}

/**
 * ปิดงานติดตามที่ครบกำหนดแล้ว โดยวัดสภาพปัจจุบันเทียบกับ baseline ที่เก็บไว้
 *
 * เรียกได้ทั้งตอนครูเปิดหน้า (ทีละน้อย ไม่ให้หน้าช้า) และจาก tools/run_followups.php
 * บันทึก follow_up_lag_hours ไว้ด้วยเสมอ เพื่อให้รู้ว่าวัดช้ากว่ากำหนดกี่ชั่วโมง
 * ถ้าไม่มีใครตั้ง cron ค่านี้จะโตขึ้นเรื่อย ๆ และต้องรายงานตามจริงในงานวิจัย
 *
 * @return int จำนวนรายการที่ปิดได้ในรอบนี้
 */
function risk_process_followups(?int $teacherId = null, int $limit = 25): int
{
    if (!risk_followup_ready()) {
        return 0;
    }
    $limit = max(1, min(500, $limit));

    $sql = 'SELECT id, student_id, subject_id, recorded_by, follow_up_due_at,
                   baseline_risk_score, baseline_missing, baseline_overdue_missing, baseline_late
              FROM interventions
             WHERE outcome_status = ?
               AND follow_up_due_at IS NOT NULL
               AND follow_up_due_at <= NOW()
               AND recorded_by IS NOT NULL';
    $params = ['pending'];
    if ($teacherId !== null) {
        $sql .= ' AND recorded_by = ?';
        $params[] = $teacherId;
    }
    $sql .= ' ORDER BY follow_up_due_at ASC LIMIT ' . $limit;

    $st = db()->prepare($sql);
    $st->execute($params);
    $queue = $st->fetchAll();
    if (!$queue) {
        return 0;
    }

    $update = db()->prepare(
        'UPDATE interventions
            SET followed_up_at = NOW(),
                follow_up_lag_hours = ?,
                follow_up_risk_score = ?,
                follow_up_risk_level = ?,
                follow_up_missing = ?,
                follow_up_overdue_missing = ?,
                follow_up_late = ?,
                resolved_count = ?,
                outcome_status = ?
          WHERE id = ? AND outcome_status = ?'
    );

    $done = 0;
    foreach ($queue as $item) {
        try {
            $lag = (int)round(
                (time() - strtotime((string)$item['follow_up_due_at'])) / 3600
            );
            $rows = risk_feature_rows(
                (int)$item['recorded_by'],
                (int)($item['subject_id'] ?? 0),
                (int)$item['student_id']
            );

            if (!$rows) {
                // ครูไม่ได้สอนนักเรียนคนนี้แล้ว หรือถูกถอนออกจากรายวิชา
                $update->execute([
                    $lag, null, null, null, null, null, null, 'no_data',
                    (int)$item['id'], 'pending',
                ]);
                $done++;
                continue;
            }

            $row = $rows[0];
            $risk = risk_assess($row);
            $missing = (int)$row['missing_count'];
            $overdue = (int)$row['overdue_missing_count'];
            $late = (int)$row['late_count'];

            $baseOverdue = $item['baseline_overdue_missing'] === null
                ? null : (int)$item['baseline_overdue_missing'];
            $resolved = $baseOverdue === null ? null : $baseOverdue - $overdue;
            $baseScore = $item['baseline_risk_score'] === null
                ? null : (float)$item['baseline_risk_score'];
            $nowScore = $risk['score'] === null ? null : (float)$risk['score'];

            $update->execute([
                $lag,
                $nowScore,
                $risk['level'],
                $missing,
                $overdue,
                $late,
                $resolved,
                risk_followup_verdict($resolved, $baseScore, $nowScore),
                (int)$item['id'],
                'pending',
            ]);
            $done++;
        } catch (Throwable $ex) {
            error_log('risk_process_followups failed on #' . $item['id'] . ': ' . $ex->getMessage());
        }
    }
    return $done;
}

/** ชื่อวิธีช่วยเหลือแบบอ่านได้ ใช้ค่าเดียวกับตัวเลือกในฟอร์มบันทึกการช่วยเหลือ */
function risk_intervention_label(string $type): string
{
    return match ($type) {
        'reminder' => 'แจ้งเตือนนักเรียน',
        'planning' => 'ช่วยวางแผนส่งงาน',
        'consultation' => 'นัดให้คำปรึกษา',
        'parent_contact' => 'ติดต่อผู้ปกครอง',
        'other' => 'วิธีอื่น',
        default => $type,
    };
}

function risk_outcome_label(string $status): string
{
    return match ($status) {
        'improved' => 'งานค้างลดลง',
        'unchanged' => 'ยังเท่าเดิม',
        'worsened' => 'งานค้างเพิ่มขึ้น',
        'no_data' => 'ข้อมูลไม่พอเทียบ',
        default => 'รอครบกำหนดติดตาม',
    };
}

function risk_outcome_badge(string $status): string
{
    $class = match ($status) {
        'improved' => 'badge-success',
        'unchanged' => 'badge-info',
        'worsened' => 'badge-danger',
        'no_data' => 'badge-muted',
        default => 'badge-warning',
    };
    return '<span class="badge ' . $class . '">' . e(risk_outcome_label($status)) . '</span>';
}

/** นักเรียนที่ครูคนนี้บันทึกช่วยเหลือไปแล้วในสัปดาห์นี้ (นับสัปดาห์เริ่มวันจันทร์) */
function risk_helped_this_week(int $teacherId): array
{
    if (!risk_schema_ready()) {
        return [];
    }
    $st = db()->prepare(
        'SELECT student_id, MAX(created_at) AS last_at
           FROM interventions
          WHERE recorded_by = ?
            AND created_at >= DATE_SUB(CURDATE(), INTERVAL WEEKDAY(CURDATE()) DAY)
          GROUP BY student_id'
    );
    $st->execute([$teacherId]);
    $out = [];
    foreach ($st->fetchAll() as $row) {
        $out[(int)$row['student_id']] = (string)$row['last_at'];
    }
    return $out;
}

/**
 * คัดรายชื่อที่ครูควรตามในสัปดาห์นี้ตามเวลาที่มีจริง
 *
 * โชว์ทุกคนที่เกินเกณฑ์ไม่ช่วยอะไร ถ้าครูตามได้จริงสัปดาห์ละไม่กี่คน
 * รายการเข้ามาเรียงตามค่าทำนายอยู่แล้วจาก risk_build_rows จึงตัดจากหัวรายการได้เลย
 *
 * @param array $helped ผลจาก risk_helped_this_week() — คีย์คือรหัสนักเรียนที่ตามไปแล้ว
 */
function risk_focus_list(array $rows, int $capacity, array $helped): array
{
    if ($capacity < 1) {
        return [];
    }
    $skip = $helped;
    $out = [];
    foreach ($rows as $row) {
        if (count($out) >= $capacity) {
            break;
        }
        if (!in_array($row['risk']['level'], ['high', 'medium'], true)) {
            continue;
        }
        if (isset($skip[(int)$row['id']])) {
            continue;
        }
        $out[] = $row;
    }
    return $out;
}

/**
 * จำนวนนักเรียนที่ครูคนนี้ตามไหวต่อสัปดาห์
 * อ่านจากฐานข้อมูลโดยตรง เพราะ session ของระบบเก็บเฉพาะข้อมูลที่ใช้ยืนยันตัวตน
 */
function teacher_weekly_capacity(int $teacherId): int
{
    static $cache = [];
    if (array_key_exists($teacherId, $cache)) {
        return $cache[$teacherId];
    }
    if (!risk_followup_ready()) {
        return $cache[$teacherId] = 5;
    }
    try {
        $st = db()->prepare('SELECT weekly_capacity FROM users WHERE id = ?');
        $st->execute([$teacherId]);
        $value = $st->fetchColumn();
        $cache[$teacherId] = $value === false ? 5 : max(0, min(50, (int)$value));
    } catch (Throwable $ex) {
        $cache[$teacherId] = 5;
    }
    return $cache[$teacherId];
}

function set_teacher_weekly_capacity(int $teacherId, int $capacity): void
{
    if (!risk_followup_ready()) {
        return;
    }
    $st = db()->prepare('UPDATE users SET weekly_capacity = ? WHERE id = ?');
    $st->execute([max(0, min(50, $capacity)), $teacherId]);
}

/**
 * ตัวเลขกรวย: ระบบเตือน → ครูเห็น → เปิด AI Coach → บันทึกช่วยเหลือ
 * นับเป็น "จำนวนนักเรียนที่ไม่ซ้ำกัน" ในช่วงวันที่เลือก ไม่ใช่จำนวนครั้ง
 */
function risk_funnel(int $teacherId, string $from, string $to): array
{
    $empty = ['flagged' => 0, 'seen' => 0, 'coached' => 0, 'intervened' => 0];
    if (!risk_followup_ready()) {
        return $empty;
    }
    $st = db()->prepare(
        'SELECT COUNT(DISTINCT student_id) AS flagged,
                COUNT(DISTINCT CASE WHEN seen = 1 THEN student_id END) AS seen,
                COUNT(DISTINCT CASE WHEN coach_opened = 1 THEN student_id END) AS coached,
                COUNT(DISTINCT CASE WHEN intervened = 1 THEN student_id END) AS intervened
           FROM risk_alert_daily
          WHERE teacher_id = ? AND shown_on BETWEEN ? AND ?'
    );
    $st->execute([$teacherId, $from, $to]);
    $row = $st->fetch();
    return $row ? array_map('intval', $row) : $empty;
}

/** จำนวนการช่วยเหลือแยกตามผลการติดตาม ในช่วงวันที่เลือก */
function risk_outcome_counts(int $teacherId, string $from, string $to): array
{
    $out = ['pending' => 0, 'improved' => 0, 'unchanged' => 0, 'worsened' => 0, 'no_data' => 0];
    if (!risk_followup_ready()) {
        return $out;
    }
    $st = db()->prepare(
        'SELECT outcome_status, COUNT(*) AS n
           FROM interventions
          WHERE recorded_by = ? AND DATE(created_at) BETWEEN ? AND ?
          GROUP BY outcome_status'
    );
    $st->execute([$teacherId, $from, $to]);
    foreach ($st->fetchAll() as $row) {
        $key = (string)$row['outcome_status'];
        if (isset($out[$key])) {
            $out[$key] = (int)$row['n'];
        }
    }
    return $out;
}
