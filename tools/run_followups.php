<?php
/**
 * ปิดงานติดตามผลการช่วยเหลือที่ครบกำหนดแล้ว — สำหรับรันด้วย cron
 *
 * ทำไมต้องมี: ถ้าปล่อยให้คำนวณตอนครูเปิดหน้าอย่างเดียว การวัดผล "7 วัน" จะกลายเป็น
 * 20 วันในช่วงปิดเทอมหรือสัปดาห์ที่ครูไม่ได้เข้าระบบ ซึ่งทำให้ข้อมูลงานวิจัยเพี้ยน
 * ระบบบันทึก follow_up_lag_hours ไว้เสมอ ถ้าค่านี้โตแปลว่ายังไม่ได้ตั้ง cron
 *
 * ตัวอย่างการตั้งเวลา (รันทุกวันตอน 06:00):
 *   0 6 * * * /Applications/XAMPP/xamppfiles/bin/php \
 *     /Applications/XAMPP/xamppfiles/htdocs/2027/score-system/tools/run_followups.php >> /var/log/scorecheck.log 2>&1
 *
 * ตัวเลือก:
 *   --limit=N   จำนวนรายการสูงสุดต่อรอบ (ค่าเริ่มต้น 500)
 *   --quiet     ไม่พิมพ์อะไรถ้าไม่มีอะไรให้ทำ
 */
declare(strict_types=1);

// สคริปต์นี้ห้ามเรียกผ่านเว็บเด็ดขาด — มันแก้ข้อมูลโดยไม่มีการยืนยันตัวตน
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script can only be run from the command line.\n");
}

require_once __DIR__ . '/../includes/risk_engine.php';

$options = getopt('', ['limit::', 'quiet']);
$limit = isset($options['limit']) ? max(1, (int)$options['limit']) : 500;
$quiet = array_key_exists('quiet', $options);

if (!risk_followup_ready()) {
    fwrite(STDERR, "ยังไม่ได้นำเข้า database/upgrade_ai2.sql — ไม่มีอะไรให้ทำ\n");
    exit(1);
}

$start = microtime(true);

// ทำเป็นรอบ ๆ รอบละไม่เกิน 100 รายการ กันไม่ให้ค้างเชื่อมต่อฐานข้อมูลนานเกินไป
$total = 0;
while ($total < $limit) {
    $batch = risk_process_followups(null, min(100, $limit - $total));
    if ($batch === 0) {
        break;
    }
    $total += $batch;
}

$elapsed = round(microtime(true) - $start, 2);

if ($total > 0 || !$quiet) {
    printf(
        "[%s] ปิดงานติดตามได้ %d รายการ ใช้เวลา %.2f วินาที\n",
        date('Y-m-d H:i:s'),
        $total,
        $elapsed
    );
}

exit(0);
