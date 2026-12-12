<?php
/**
 * ค่าตั้งต้นของระบบ  (แก้ไขค่าในไฟล์นี้ให้ตรงกับเครื่องของคุณ)
 * ---------------------------------------------------------------
 * ระบบเว็บตรวจคะแนนรายบุคคล  |  PHP 8 + PDO + MySQL
 */

declare(strict_types=1);

/* ----------------------- ฐานข้อมูล ----------------------- */
define('DB_HOST', '127.0.0.1');
define('DB_PORT', '3306');
define('DB_NAME', 'score_system');
define('DB_USER', 'root');
define('DB_PASS', '');            // XAMPP ปกติเป็นค่าว่าง
define('DB_CHARSET', 'utf8mb4');

/* ----------------------- ทั่วไป --------------------------- */
define('APP_NAME', 'ระบบตรวจคะแนนรายบุคคล');
define('APP_SHORT', 'ScoreCheck');
define('SCHOOL_NAME', 'โรงเรียนตัวอย่างวิทยา');

/* เครดิตผู้พัฒนา — แสดงที่ท้ายทุกหน้า (ตั้ง CREDIT_NAME เป็นค่าว่างเพื่อซ่อน) */
define('CREDIT_NAME', 'devbanban.com');
define('CREDIT_URL',  'https://devbanban.com/?p=4425');

/**
 * APP_DEBUG = true  จะแสดงรายละเอียดข้อผิดพลาดบนหน้าเว็บ (ใช้ตอนพัฒนาเท่านั้น)
 * ค่าเริ่มต้นตั้งเป็น false เพื่อความปลอดภัย — ถ้าติดตั้งแล้วขึ้นหน้าขาว
 * ให้เปลี่ยนเป็น true ชั่วคราวเพื่อดูสาเหตุ แล้วเปลี่ยนกลับเป็น false
 */
define('APP_DEBUG', false);

/* ------------------ ข้อมูลสำหรับหน้านโยบายความเป็นส่วนตัว (PDPA) ------------------
 * โรงเรียนเป็น "ผู้ควบคุมข้อมูลส่วนบุคคล" ตาม พ.ร.บ.คุ้มครองข้อมูลส่วนบุคคล พ.ศ. 2562
 * ให้แต่ละโรงเรียนแก้ค่าด้านล่างให้เป็นข้อมูลจริงของตนก่อนเปิดใช้งาน
 * ค่าที่ยังขึ้นต้นด้วย "[" ระบบจะเตือนผู้ดูแลระบบในหน้า privacy.php ว่ายังไม่ได้กรอก
 */
define('PRIVACY_CONTROLLER',   '[ชื่อโรงเรียนเต็ม]');        // เช่น โรงเรียนสาธิต ก. จังหวัด ข.
define('PRIVACY_ADDRESS',      '[ที่อยู่โรงเรียน]');
define('PRIVACY_EMAIL',        '[อีเมลติดต่อเรื่องข้อมูลส่วนบุคคล]');
define('PRIVACY_PHONE',        '[หมายเลขโทรศัพท์]');
define('PRIVACY_DPO',          '[ชื่อเจ้าหน้าที่คุ้มครองข้อมูลส่วนบุคคล / ตำแหน่ง]');
define('PRIVACY_RETENTION',    '[ระบุจำนวนปี]');             // ระยะเวลาเก็บหลังพ้นสภาพนักเรียน
define('PRIVACY_UPDATED',      '[วัน เดือน ปี ที่ประกาศมีผล]');
define('PRIVACY_PROCESSOR',    '[ชื่อผู้ให้บริการ/ผู้ดูแลระบบภายนอก — เว้นว่างหากโรงเรียนดูแลเซิร์ฟเวอร์เอง]');

/* ------------------ นโยบายความปลอดภัยของการเข้าสู่ระบบ ------------------ */
define('LOGIN_MAX_ATTEMPTS', 5);    // ผิดกี่ครั้งจึงถูกล็อก
define('LOGIN_LOCK_SECONDS', 300);  // ล็อกนานกี่วินาที
define('MIN_PASSWORD_LENGTH', 6);   // ความยาวรหัสผ่านขั้นต่ำ
define('MAX_UPLOAD_BYTES', 5 * 1024 * 1024);  // ขนาดไฟล์ CSV สูงสุด (5 MB)

/* ----------------------- เวลา ----------------------------- */
date_default_timezone_set('Asia/Bangkok');
mb_internal_encoding('UTF-8');

/* --------------- คำนวณ BASE URL อัตโนมัติ ------------------ */
if (!defined('BASE_URL')) {
    $appRoot = str_replace('\\', '/', dirname(__DIR__));
    $docRoot = str_replace('\\', '/', rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/'));
    $base = ($docRoot !== '' && str_starts_with($appRoot, $docRoot))
        ? substr($appRoot, strlen($docRoot))
        : '';
    $base = rtrim($base, '/');
    define('BASE_URL', $base . '/');
}

/* ----------------------- Session -------------------------- */
if (session_status() === PHP_SESSION_NONE) {
    // ตรวจว่าเปิดผ่าน HTTPS หรือไม่ (รองรับกรณีอยู่หลัง reverse proxy)
    $isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443
        || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => BASE_URL,
        'secure'   => $isHttps,   // ส่ง cookie เฉพาะบน HTTPS เมื่อใช้ HTTPS
        'httponly' => true,       // JavaScript อ่าน cookie ไม่ได้ (กัน XSS ขโมย session)
        'samesite' => 'Lax',      // กัน CSRF ข้ามเว็บไซต์
    ]);
    session_name('SCORECHECK_SESS');
    session_start();
}

/* ----------------------- Error handling ------------------- */
if (APP_DEBUG) {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);
}
