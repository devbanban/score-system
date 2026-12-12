<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

/**
 * ออกจากระบบ — รับเฉพาะ POST พร้อม CSRF token
 * เพื่อไม่ให้เว็บอื่นบังคับให้ผู้ใช้ออกจากระบบด้วยการฝังลิงก์/รูปภาพ
 */
if (!is_post()) {
    http_response_code(405);
    exit('กรุณาออกจากระบบผ่านปุ่มในหน้าเว็บ');
}
csrf_verify();

$wasTeacher = is_teacher();

$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $p = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires'  => time() - 42000,
        'path'     => $p['path'],
        'domain'   => $p['domain'],
        'secure'   => $p['secure'],
        'httponly' => $p['httponly'],
        'samesite' => $p['samesite'] ?? 'Lax',
    ]);
}
session_destroy();

session_start();
session_regenerate_id(true);
flash('success', 'ออกจากระบบเรียบร้อยแล้ว');
redirect('auth/login.php' . ($wasTeacher ? '?role=teacher' : ''));
