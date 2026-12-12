<?php
/**
 * การเชื่อมต่อฐานข้อมูลด้วย PDO (Singleton)
 */

declare(strict_types=1);

require_once __DIR__ . '/config.php';

function db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=%s',
        DB_HOST, DB_PORT, DB_NAME, DB_CHARSET
    );

    try {
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_STRINGIFY_FETCHES  => false,
        ]);
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo->exec("SET time_zone = '+07:00'");
        // กัน GROUP_CONCAT ตัดข้อความทิ้งเมื่อรายการงานค้างมีจำนวนมาก
        $pdo->exec("SET SESSION group_concat_max_len = 32768");
    } catch (PDOException $e) {
        http_response_code(500);
        $msg = APP_DEBUG ? $e->getMessage() : 'ไม่สามารถเชื่อมต่อฐานข้อมูลได้';
        echo '<!doctype html><meta charset="utf-8">';
        echo '<div style="font-family:system-ui,sans-serif;max-width:640px;margin:80px auto;'
           . 'padding:28px;border:1px solid #fecaca;background:#fef2f2;border-radius:14px;color:#7f1d1d">'
           . '<h2 style="margin:0 0 10px">เชื่อมต่อฐานข้อมูลไม่สำเร็จ</h2>'
           . '<p style="margin:0 0 8px">' . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . '</p>'
           . '<p style="margin:0;font-size:14px">ตรวจสอบว่าเปิด MySQL ใน XAMPP แล้ว และตั้งค่าใน '
           . '<code>config/config.php</code> ถูกต้อง รวมทั้ง import ไฟล์ '
           . '<code>database/schema.sql</code> เรียบร้อยแล้ว</p></div>';
        exit;
    }

    return $pdo;
}
