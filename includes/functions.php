<?php
/**
 * ฟังก์ชันช่วยเหลือส่วนกลาง
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

/* =====================================================================
 * พื้นฐาน
 * ===================================================================*/

/** escape สำหรับแสดงผลใน HTML */
function e(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** สร้าง URL จาก BASE_URL */
function url(string $path = ''): string
{
    return BASE_URL . ltrim($path, '/');
}

/** redirect ภายในระบบเท่านั้น แล้วจบการทำงาน */
function redirect(string $path): never
{
    // ตัดอักขระขึ้นบรรทัดใหม่ กัน HTTP response splitting
    $path = str_replace(["\r", "\n", "\0"], '', $path);
    // อนุญาตเฉพาะเส้นทางภายในระบบ ไม่ให้ redirect ออกไปเว็บอื่น
    if (preg_match('#^(https?:)?//#i', $path)) {
        $path = '';
    }
    header('Location: ' . url($path));
    exit;
}

/**
 * อ่านค่าจาก $_POST / $_GET อย่างปลอดภัย
 * คืนค่าเป็น string ที่ตัดช่องว่างแล้วเสมอ ถ้าเป็น array (เช่น ?id[]=1) จะคืน $default
 * เพื่อไม่ให้เกิด "Array to string conversion" เมื่อนำไป cast เป็น string
 */
function input(string $key, string $method = 'POST', $default = null)
{
    $src = strtoupper($method) === 'GET' ? $_GET : $_POST;
    if (!array_key_exists($key, $src)) {
        return $default;
    }
    $val = $src[$key];
    if (is_array($val) || is_object($val)) {
        return $default;
    }
    return is_string($val) ? trim($val) : $val;
}

/** แปลงชื่อไฟล์ให้ปลอดภัยสำหรับใส่ในหัว Content-Disposition */
function safe_filename(string $name, string $fallback = 'export'): string
{
    // ตัดอักขระควบคุม เครื่องหมายคำพูด และตัวคั่นพาธออกทั้งหมด
    $name = preg_replace('/[\x00-\x1F\x7F"\'\\\\\/:;,*?<>|]+/u', '', $name) ?? '';
    $name = preg_replace('/\s+/u', '_', trim($name)) ?? '';
    $name = mb_substr($name, 0, 60);
    return $name !== '' ? $name : $fallback;
}

/** ตรวจว่าเป็น POST หรือไม่ */
function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
}

/* =====================================================================
 * CSRF
 * ===================================================================*/

function csrf_token(): string
{
    if (empty($_SESSION['_csrf'])) {
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function csrf_verify(): void
{
    $token = $_POST['_csrf'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['_csrf'] ?? '', $token)) {
        // Use a standard status code; this Apache/PHP build turns unknown 419 into 500.
        http_response_code(403);
        exit('คำขอไม่ถูกต้อง (CSRF token ไม่ตรงกัน) กรุณาโหลดหน้าใหม่แล้วลองอีกครั้ง');
    }
}

/* =====================================================================
 * Flash message
 * ===================================================================*/

function flash(string $type, string $message): void
{
    $_SESSION['_flash'][] = ['type' => $type, 'message' => $message];
}

function take_flashes(): array
{
    $items = $_SESSION['_flash'] ?? [];
    unset($_SESSION['_flash']);
    return $items;
}

/* =====================================================================
 * การยืนยันตัวตน
 * ===================================================================*/

function auth_user(): ?array
{
    return $_SESSION['user'] ?? null;
}

function auth_student(): ?array
{
    return $_SESSION['student'] ?? null;
}

function is_teacher(): bool
{
    return isset($_SESSION['user']);
}

function is_admin(): bool
{
    return (($_SESSION['user']['role'] ?? '') === 'admin');
}

function is_student(): bool
{
    return isset($_SESSION['student']);
}

/** ยกเลิก session ปัจจุบันทั้งหมด (ใช้เมื่อบัญชีถูกระงับ/ถูกลบ) */
function kill_session(string $message, string $loginPath): never
{
    $_SESSION = [];
    session_regenerate_id(true);
    flash('warning', $message);
    redirect($loginPath);
}

function require_teacher(): array
{
    if (!is_teacher()) {
        flash('warning', 'กรุณาเข้าสู่ระบบสำหรับครู/ผู้ดูแลก่อน');
        redirect('auth/login.php?role=teacher');
    }

    // ตรวจสถานะบัญชีซ้ำทุกครั้ง: ถ้าถูกลบ ถูกระงับ หรือถูกเปลี่ยนบทบาท
    // session เดิมต้องใช้ไม่ได้ทันที (ไม่ต้องรอให้ผู้ใช้ออกจากระบบเอง)
    $st = db()->prepare('SELECT id, username, full_name, role, is_active FROM users WHERE id = ?');
    $st->execute([(int)$_SESSION['user']['id']]);
    $row = $st->fetch();

    if (!$row || (int)$row['is_active'] !== 1) {
        kill_session('บัญชีนี้ถูกระงับหรือถูกลบแล้ว กรุณาติดต่อผู้ดูแลระบบ', 'auth/login.php?role=teacher');
    }

    // อัปเดตข้อมูลใน session ให้ตรงกับฐานข้อมูลเสมอ (เช่น ถูกลดสิทธิ์จาก admin)
    $_SESSION['user'] = [
        'id'        => (int)$row['id'],
        'username'  => $row['username'],
        'full_name' => $row['full_name'],
        'role'      => $row['role'],
    ];
    return $_SESSION['user'];
}

function require_student(): array
{
    if (!is_student()) {
        flash('warning', 'กรุณาเข้าสู่ระบบด้วยรหัสนักเรียนก่อน');
        redirect('auth/login.php');
    }

    $st = db()->prepare(
        'SELECT id, student_code, prefix, first_name, last_name, class_level, room,
                is_active, must_change_password
         FROM students WHERE id = ?'
    );
    $st->execute([(int)$_SESSION['student']['id']]);
    $row = $st->fetch();

    if (!$row || (int)$row['is_active'] !== 1) {
        kill_session('บัญชีนี้ถูกระงับหรือถูกลบแล้ว กรุณาติดต่อครูผู้สอน', 'auth/login.php');
    }

    $_SESSION['student'] = [
        'id'           => (int)$row['id'],
        'student_code' => $row['student_code'],
        'prefix'       => $row['prefix'],
        'first_name'   => $row['first_name'],
        'last_name'    => $row['last_name'],
        'class_level'  => $row['class_level'],
        'room'         => $row['room'],
    ];

    // บังคับเปลี่ยนรหัสผ่านก่อนใช้งานหน้าอื่น
    if ((int)$row['must_change_password'] === 1
        && basename($_SERVER['SCRIPT_NAME'] ?? '') !== 'profile.php') {
        flash('warning', 'กรุณาตั้งรหัสผ่านใหม่ก่อนเริ่มใช้งานระบบ');
        redirect('student/profile.php');
    }

    return $_SESSION['student'];
}

/**
 * เฉพาะผู้ดูแลระบบ — ใช้กับงานทะเบียนและงานระบบ
 * (จัดการบัญชีผู้ใช้, เพิ่ม/นำเข้า/ลบนักเรียน, รีเซ็ตรหัสผ่าน, ส่งออกรายชื่อ)
 */
function require_admin(): array
{
    $u = require_teacher();
    if (!is_admin()) {
        http_response_code(403);
        require __DIR__ . '/forbidden.php';
        exit;
    }
    return $u;
}

/**
 * เฉพาะครูผู้สอน — ใช้กับหน้าที่เกี่ยวกับคะแนนของนักเรียน
 * ผู้ดูแลระบบดูแลบัญชีและทะเบียนเท่านั้น ไม่มีสิทธิ์เห็นคะแนนรายบุคคล
 * (แยกหน้าที่เพื่อความเป็นส่วนตัวของข้อมูลนักเรียน)
 */
function require_grader(): array
{
    $u = require_teacher();
    if (is_admin()) {
        http_response_code(403);
        require __DIR__ . '/forbidden.php';
        exit;
    }
    return $u;
}

/** ครูคนนี้เข้าถึงรายวิชานี้ได้หรือไม่ (admin เข้าได้ทุกวิชา เพื่อจัดการทะเบียน) */
function can_manage_subject(array $subject): bool
{
    if (is_admin()) {
        return true;
    }
    return (int)($subject['teacher_id'] ?? 0) === (int)(auth_user()['id'] ?? -1);
}

/**
 * เงื่อนไข SQL จำกัดให้ครูเห็นเฉพาะนักเรียนที่ลงทะเบียนในรายวิชาของตน
 * ผู้ดูแลระบบเห็นทะเบียนนักเรียนได้ทั้งหมด (แต่ไม่เห็นคะแนน)
 * @return array{0:string,1:array} [เงื่อนไข, พารามิเตอร์]
 */
function student_scope_sql(string $alias = 'st'): array
{
    if (is_admin()) {
        return ['', []];
    }
    return [
        "EXISTS (SELECT 1 FROM enrollments en
                 JOIN subjects sub ON sub.id = en.subject_id
                 WHERE en.student_id = {$alias}.id AND sub.teacher_id = ?)",
        [(int)(auth_user()['id'] ?? 0)],
    ];
}

/** ครูคนนี้มีสิทธิ์ดูข้อมูลนักเรียนคนนี้หรือไม่ */
function can_view_student(int $studentId): bool
{
    if (is_admin()) {
        return true;
    }
    $st = db()->prepare(
        "SELECT 1 FROM enrollments en
         JOIN subjects sub ON sub.id = en.subject_id
         WHERE en.student_id = ? AND sub.teacher_id = ? LIMIT 1"
    );
    $st->execute([$studentId, (int)(auth_user()['id'] ?? 0)]);
    return (bool)$st->fetchColumn();
}

function guard_subject(array $subject): void
{
    if (!can_manage_subject($subject)) {
        http_response_code(403);
        exit('คุณไม่มีสิทธิ์เข้าถึงรายวิชานี้');
    }
}

/* =====================================================================
 * ป้ายกำกับ / การจัดรูปแบบ
 * ===================================================================*/

const STATUS_LABELS = [
    'pending'       => 'รอบันทึก',
    'submitted'     => 'ส่งแล้ว',
    'late'          => 'ส่งช้า',
    'not_submitted' => 'ยังไม่ส่ง',
    'excused'       => 'ยกเว้น',
];

const STATUS_CLASSES = [
    'pending'       => 'badge badge-muted',
    'submitted'     => 'badge badge-success',
    'late'          => 'badge badge-warning',
    'not_submitted' => 'badge badge-danger',
    'excused'       => 'badge badge-info',
];

const TYPE_LABELS = [
    'homework' => 'การบ้าน',
    'report'   => 'รายงาน',
    'quiz'     => 'แบบทดสอบย่อย',
    'exam'     => 'สอบ',
    'project'  => 'โครงงาน',
    'other'    => 'อื่น ๆ',
];

function status_label(?string $status): string
{
    return STATUS_LABELS[$status] ?? '-';
}

function status_badge(?string $status): string
{
    $cls = STATUS_CLASSES[$status] ?? 'badge badge-muted';
    return '<span class="' . $cls . '">' . e(status_label($status)) . '</span>';
}

function type_label(?string $type): string
{
    return TYPE_LABELS[$type] ?? 'อื่น ๆ';
}

/** แปลงวันที่เป็นรูปแบบไทย เช่น 10 ก.ย. 2569 16:30 */
function thai_date(?string $datetime, bool $withTime = true): string
{
    if (empty($datetime) || str_starts_with($datetime, '0000')) {
        return '-';
    }
    $ts = strtotime($datetime);
    if ($ts === false) {
        return '-';
    }
    $months = ['', 'ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.',
               'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'];
    $out = (int)date('j', $ts) . ' ' . $months[(int)date('n', $ts)] . ' ' . (date('Y', $ts) + 543);
    if ($withTime) {
        $out .= ' ' . date('H:i', $ts) . ' น.';
    }
    return $out;
}

/** แสดงตัวเลขคะแนนแบบสวย (10.00 -> 10, 8.50 -> 8.5) */
function num(?float $value, string $dash = '-'): string
{
    if ($value === null) {
        return $dash;
    }
    return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.') ?: '0';
}

/** ชื่อเต็มนักเรียน */
function student_name(array $s): string
{
    return trim(($s['prefix'] ?? '') . ($s['first_name'] ?? '') . ' ' . ($s['last_name'] ?? ''));
}

/** เปอร์เซ็นต์ปลอดภัย */
function percent(float $part, float $total): float
{
    return $total > 0 ? round($part * 100 / $total, 1) : 0.0;
}

/** สีของแถบเปอร์เซ็นต์ */
function percent_class(float $p): string
{
    if ($p >= 80) return 'good';
    if ($p >= 50) return 'mid';
    return 'low';
}

/** เลยกำหนดส่งแล้วหรือยัง */
function is_overdue(?string $dueDate): bool
{
    return !empty($dueDate) && strtotime($dueDate) !== false && strtotime($dueDate) < time();
}

/** ตัวช่วยเลือก option */
function selected($a, $b): string
{
    return (string)$a === (string)$b ? ' selected' : '';
}

function checked($cond): string
{
    return $cond ? ' checked' : '';
}

/* =====================================================================
 * การแบ่งหน้า (pagination)
 * จำเป็นเมื่อข้อมูลมีจำนวนมาก — ถ้าดึงทุกแถวมาแสดงพร้อมกัน
 * หน้าเว็บจะมีขนาดหลายสิบ MB และเบราว์เซอร์จะค้าง
 * ===================================================================*/

/* =====================================================================
 * แคชผลลัพธ์ที่คำนวณหนักไว้ชั่วคราว (เก็บในตาราง app_cache)
 *
 * ใช้กับ "ตัวเลขสรุปเพื่อตรวจความเรียบร้อยของข้อมูล" ที่ไม่จำเป็นต้องสดทุกวินาที
 * เช่น จำนวนนักเรียนที่ยังไม่ลงทะเบียนวิชาใดเลย ซึ่งต้องกวาดทะเบียนทั้งโรงเรียน
 *
 * ทำไมเก็บในฐานข้อมูล ไม่เก็บเป็นไฟล์:
 *   โฟลเดอร์ temp ของเครื่อง (sys_get_temp_dir) มักเขียนไม่ได้จากผู้ใช้ที่รัน Apache
 *   ส่วนการเขียนไฟล์ลงใน web root ก็เพิ่มความเสี่ยงโดยไม่จำเป็น
 *   ฐานข้อมูลเป็นที่เดียวที่ระบบเขียนได้แน่นอนอยู่แล้วในทุกเครื่องที่ติดตั้ง
 *
 * ถ้ายังไม่ได้สร้างตาราง app_cache (ยังไม่ได้รัน upgrade.sql) ระบบจะทำงานต่อได้
 * ตามปกติ เพียงแต่คำนวณใหม่ทุกครั้งเท่านั้น
 * ===================================================================*/

function cache_key_hash(string $key): string
{
    return hash('sha256', APP_NAME . '|' . $key);
}

/** ล้างแคชของ key นี้ (เรียกหลังนำเข้าข้อมูล หรือเมื่อผู้ใช้กดคำนวณใหม่) */
function cache_forget(string $key): void
{
    try {
        $st = db()->prepare('DELETE FROM app_cache WHERE cache_key = ?');
        $st->execute([cache_key_hash($key)]);
    } catch (Throwable $e) {
        // ยังไม่มีตาราง app_cache — ไม่เป็นไร
    }
}

/**
 * คืนค่าจากแคชถ้ายังไม่หมดอายุ ถ้าหมดอายุจึงเรียก $fn คำนวณใหม่
 * @param int $ttl อายุแคช (วินาที)
 */
function cached(string $key, int $ttl, callable $fn)
{
    $hash = cache_key_hash($key);
    $ttl  = max(1, $ttl);
    try {
        $st = db()->prepare(
            "SELECT payload FROM app_cache
             WHERE cache_key = ? AND updated_at > (NOW() - INTERVAL $ttl SECOND)"
        );
        $st->execute([$hash]);
        $payload = $st->fetchColumn();
        if (is_string($payload)) {
            $box = @unserialize($payload, ['allowed_classes' => false]);
            if (is_array($box) && array_key_exists('v', $box)) {
                return $box['v'];
            }
        }
    } catch (Throwable $e) {
        // ยังไม่มีตาราง app_cache — คำนวณใหม่ไปเลย
    }

    $val = $fn();
    try {
        $st = db()->prepare(
            "INSERT INTO app_cache (cache_key, payload, updated_at) VALUES (?, ?, NOW())
             ON DUPLICATE KEY UPDATE payload = VALUES(payload), updated_at = VALUES(updated_at)"
        );
        $st->execute([$hash, serialize(['v' => $val])]);
    } catch (Throwable $e) {
        // เขียนแคชไม่ได้ก็ยังใช้งานได้ตามปกติ
    }
    return $val;
}

/** เวลาที่แคชนี้ถูกคำนวณครั้งล่าสุด (null = ยังไม่มีแคช) */
function cache_time(string $key): ?int
{
    try {
        $st = db()->prepare('SELECT UNIX_TIMESTAMP(updated_at) FROM app_cache WHERE cache_key = ?');
        $st->execute([cache_key_hash($key)]);
        $ts = $st->fetchColumn();
        return $ts === false ? null : (int)$ts;
    } catch (Throwable $e) {
        return null;
    }
}

function paginate(int $total, int $perPage = 50, string $param = 'p'): array
{
    $perPage = max(10, min(500, $perPage));
    $pages   = max(1, (int)ceil($total / $perPage));
    $page    = (int)(input($param, 'GET') ?? 1);
    $page    = max(1, min($pages, $page ?: 1));
    return [
        'page'   => $page,
        'pages'  => $pages,
        'per'    => $perPage,
        'offset' => ($page - 1) * $perPage,
        'total'  => $total,
        'param'  => $param,
        'from'   => $total ? ($page - 1) * $perPage + 1 : 0,
        'to'     => min($page * $perPage, $total),
    ];
}

/** แถบเลือกหน้า (คงค่าตัวกรองเดิมใน URL ไว้) */
function pager_html(array $pg): string
{
    if ($pg['pages'] <= 1) {
        return '<div class="pager"><span class="t-small t-muted">ทั้งหมด '
             . number_format($pg['total']) . ' รายการ</span></div>';
    }

    $link = function (int $p) use ($pg): string {
        $q = $_GET;
        $q[$pg['param']] = $p;
        return '?' . http_build_query($q);
    };

    $out = '<div class="pager"><span class="t-small t-muted">แสดง '
         . number_format($pg['from']) . '–' . number_format($pg['to'])
         . ' จาก ' . number_format($pg['total']) . ' รายการ</span><span class="pager-links">';

    $out .= $pg['page'] > 1
        ? '<a class="btn btn-sm btn-light" href="' . e($link($pg['page'] - 1)) . '">‹ ก่อนหน้า</a>'
        : '<span class="btn btn-sm btn-light" aria-disabled="true">‹ ก่อนหน้า</span>';

    // แสดงเลขหน้ารอบ ๆ หน้าปัจจุบัน
    $start = max(1, $pg['page'] - 2);
    $end   = min($pg['pages'], $start + 4);
    $start = max(1, $end - 4);
    if ($start > 1) {
        $out .= '<a class="btn btn-sm btn-light" href="' . e($link(1)) . '">1</a>';
        if ($start > 2) $out .= '<span class="pager-gap">…</span>';
    }
    for ($i = $start; $i <= $end; $i++) {
        $out .= $i === $pg['page']
            ? '<span class="btn btn-sm btn-primary">' . $i . '</span>'
            : '<a class="btn btn-sm btn-light" href="' . e($link($i)) . '">' . $i . '</a>';
    }
    if ($end < $pg['pages']) {
        if ($end < $pg['pages'] - 1) $out .= '<span class="pager-gap">…</span>';
        $out .= '<a class="btn btn-sm btn-light" href="' . e($link($pg['pages'])) . '">' . $pg['pages'] . '</a>';
    }

    $out .= $pg['page'] < $pg['pages']
        ? '<a class="btn btn-sm btn-light" href="' . e($link($pg['page'] + 1)) . '">ถัดไป ›</a>'
        : '<span class="btn btn-sm btn-light" aria-disabled="true">ถัดไป ›</span>';

    return $out . '</span></div>';
}

/* =====================================================================
 * ฐานข้อมูล – ตัวช่วยที่ใช้บ่อย
 * ===================================================================*/

/** รายวิชาที่ครูคนนี้ดูแล (admin เห็นทั้งหมด) */
function subjects_for_teacher(?int $teacherId, bool $admin = false): array
{
    if ($admin) {
        $sql = "SELECT s.*, u.full_name AS teacher_name
                FROM subjects s LEFT JOIN users u ON u.id = s.teacher_id
                ORDER BY s.academic_year DESC, s.term, s.subject_code, s.room";
        return db()->query($sql)->fetchAll();
    }
    $st = db()->prepare(
        "SELECT s.*, u.full_name AS teacher_name
         FROM subjects s LEFT JOIN users u ON u.id = s.teacher_id
         WHERE s.teacher_id = ?
         ORDER BY s.academic_year DESC, s.term, s.subject_code, s.room"
    );
    $st->execute([$teacherId]);
    return $st->fetchAll();
}

/** ดึงรายวิชาพร้อมตรวจสิทธิ์ */
function get_subject(int $id): ?array
{
    $st = db()->prepare(
        "SELECT s.*, u.full_name AS teacher_name
         FROM subjects s LEFT JOIN users u ON u.id = s.teacher_id
         WHERE s.id = ?"
    );
    $st->execute([$id]);
    $row = $st->fetch();
    return $row ?: null;
}

/** สร้างช่องคะแนนว่างสำหรับนักเรียนทุกคนในรายวิชา (idempotent) */
function sync_scores_for_assignment(int $assignmentId, int $subjectId): void
{
    $st = db()->prepare(
        "INSERT IGNORE INTO scores (assignment_id, student_id, status)
         SELECT ?, e.student_id, 'pending'
         FROM enrollments e WHERE e.subject_id = ?"
    );
    $st->execute([$assignmentId, $subjectId]);
}

/**
 * ลบช่องคะแนนของนักเรียนที่ถูกถอนออกจากรายวิชา
 * (FK ของ scores ผูกกับ assignment/student ไม่ได้ผูกกับ enrollment
 *  ถ้าไม่ลบตรงนี้ คะแนนจะค้างอยู่และยังโผล่ในรายงาน/งานค้าง)
 */
function remove_scores_of_unenrolled(int $subjectId): int
{
    $st = db()->prepare(
        "DELETE sc FROM scores sc
         JOIN assignments a ON a.id = sc.assignment_id
         WHERE a.subject_id = ?
           AND NOT EXISTS (
               SELECT 1 FROM enrollments e
               WHERE e.subject_id = a.subject_id AND e.student_id = sc.student_id
           )"
    );
    $st->execute([$subjectId]);
    return $st->rowCount();
}

/* =====================================================================
 * การจำกัดจำนวนครั้งการเข้าสู่ระบบ (เก็บในฐานข้อมูล ไม่ใช่ใน session
 * เพราะผู้โจมตีสามารถทิ้ง cookie เพื่อเลี่ยงการนับใน session ได้)
 * ===================================================================*/

function client_ip(): string
{
    return mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
}

/** ถ้ายังถูกล็อกอยู่ คืนจำนวนวินาทีที่ต้องรอ ไม่เช่นนั้นคืน 0 */
function login_lock_seconds_left(string $role, string $identifier): int
{
    $st = db()->prepare(
        "SELECT attempts, UNIX_TIMESTAMP(last_attempt_at) AS ts
         FROM login_attempts WHERE role = ? AND identifier = ? AND ip_address = ?"
    );
    $st->execute([$role, $identifier, client_ip()]);
    $row = $st->fetch();
    if (!$row || (int)$row['attempts'] < LOGIN_MAX_ATTEMPTS) {
        return 0;
    }
    $left = LOGIN_LOCK_SECONDS - (time() - (int)$row['ts']);
    return $left > 0 ? $left : 0;
}

function login_record_failure(string $role, string $identifier): void
{
    $st = db()->prepare(
        "INSERT INTO login_attempts (role, identifier, ip_address, attempts, last_attempt_at)
         VALUES (?, ?, ?, 1, NOW())
         ON DUPLICATE KEY UPDATE
             attempts = IF(last_attempt_at < (NOW() - INTERVAL ? SECOND), 1, attempts + 1),
             last_attempt_at = NOW()"
    );
    $st->execute([$role, $identifier, client_ip(), LOGIN_LOCK_SECONDS]);

    // ลบสถิติเก่าที่หมดอายุแล้วเป็นครั้งคราว ไม่ให้ตารางโตเรื่อย ๆ
    if (random_int(1, 20) === 1) {
        db()->prepare('DELETE FROM login_attempts WHERE last_attempt_at < (NOW() - INTERVAL 1 DAY)')
            ->execute();
    }
}

function login_clear_failures(string $role, string $identifier): void
{
    $st = db()->prepare('DELETE FROM login_attempts WHERE role = ? AND identifier = ? AND ip_address = ?');
    $st->execute([$role, $identifier, client_ip()]);
}

/** สร้างช่องคะแนนให้นักเรียนที่เพิ่งลงทะเบียนในทุกงานของวิชา */
function sync_scores_for_subject(int $subjectId): void
{
    $st = db()->prepare(
        "INSERT IGNORE INTO scores (assignment_id, student_id, status)
         SELECT a.id, e.student_id, 'pending'
         FROM assignments a
         JOIN enrollments e ON e.subject_id = a.subject_id
         WHERE a.subject_id = ?"
    );
    $st->execute([$subjectId]);
}

/* =====================================================================
 * ไอคอน SVG แบบ inline
 * ===================================================================*/

function icon(string $name): string
{
    static $paths = [
        'grid'   => '<rect x="3" y="3" width="7" height="7" rx="2"/><rect x="14" y="3" width="7" height="7" rx="2"/><rect x="3" y="14" width="7" height="7" rx="2"/><rect x="14" y="14" width="7" height="7" rx="2"/>',
        'book'   => '<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/>',
        'file'   => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="8" y1="13" x2="16" y2="13"/><line x1="8" y1="17" x2="13" y2="17"/>',
        'check'  => '<path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/>',
        'alert'  => '<path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>',
        'users'  => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/>',
        'chart'  => '<line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/>',
        'pulse'  => '<polyline points="3 12 7 12 10 5 14 19 17 12 21 12"/>',
        'target' => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1.5"/>',
        'upload' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/>',
        'shield' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>',
        'logout' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/>',
        'help'   => '<circle cx="12" cy="12" r="10"/><path d="M9.1 9a3 3 0 0 1 5.8 1c0 2-3 2.5-3 4"/><line x1="12" y1="17.5" x2="12.01" y2="17.5"/>',
        'print'  => '<polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/>',
        'lock'   => '<rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
    ];
    $p = $paths[$name] ?? $paths['grid'];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"'
         . ' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $p . '</svg>';
}

/** บันทึก log อย่างง่ายลงไฟล์ (ไม่บังคับใช้) */
function app_log(string $message): void
{
    $dir = dirname(__DIR__) . '/storage';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    @file_put_contents(
        $dir . '/app.log',
        '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL,
        FILE_APPEND
    );
}
