<?php
/**
 * คู่มือการใช้งานในระบบ — แสดงเนื้อหาต่างกันตามบทบาทที่ล็อกอินอยู่
 * นักเรียน   : วงจรการใช้งาน + ความหมายของสถานะ + คำถามพบบ่อย
 * ครูผู้สอน  : ที่มาของช่องคะแนน + วงจรประจำ + เคล็ดลับบันทึกคะแนน
 * ผู้ดูแลระบบ: ลำดับการตั้งค่าครั้งแรก + ที่มาของช่องคะแนน + เส้นแบ่งสิทธิ์
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/functions.php';

if (is_teacher()) {
    $me   = require_teacher();
    $role = is_admin() ? 'admin' : 'teacher';
} elseif (is_student()) {
    $me   = require_student();
    $role = 'student';
} else {
    flash('warning', 'กรุณาเข้าสู่ระบบก่อนเปิดคู่มือการใช้งาน');
    redirect('auth/login.php');
}

$pageTitle    = 'คู่มือการใช้งาน';
$pageSubtitle = match ($role) {
    'admin'   => 'ลำดับการตั้งค่าระบบ และขอบเขตหน้าที่ของแต่ละบทบาท',
    'teacher' => 'ที่มาของช่องคะแนน วงจรการทำงานประจำ และเคล็ดลับบันทึกคะแนนให้เร็ว',
    default   => 'วิธีอ่านหน้าคะแนนของตัวเอง และความหมายของสถานะแต่ละแบบ',
};
$activeNav   = 'help';
$pageActions = '<button class="btn btn-light" data-print>' . icon('print') . ' พิมพ์คู่มือ</button>';
require __DIR__ . '/includes/header.php';
?>

<div class="card">
  <div class="card-body">
    <p class="help-lede">
      ระบบนี้ <strong>ไม่รับไฟล์งานจากนักเรียน</strong> — งานยังส่งกับครูบนกระดาษเหมือนเดิม (แบบ On-hand)
      สิ่งที่ระบบเก็บคือ “ใครส่งแล้ว ใครยังไม่ส่ง ได้กี่คะแนน” แล้วเปิดให้นักเรียนเช็กเองได้ตลอดเวลา
      โดยไม่ต้องเดินมาถามครู
    </p>
  </div>
</div>

<?php /* ============================================ ผู้ดูแล: ลำดับการตั้งค่า */ ?>
<?php if ($role === 'admin'): ?>
<div class="card">
  <div class="card-head">
    <h2>ลำดับการตั้งค่าครั้งแรก
      <span class="sub">ทำครั้งเดียวตอนเปิดเทอม · ข้ามขั้นไหนไป ขั้นถัดไปจะทำไม่ได้</span></h2>
  </div>
  <div class="card-body">
    <figure class="help-fig">
      <svg viewBox="0 0 820 336" role="img"
           aria-label="ลำดับการตั้งค่า 7 ขั้น ผู้ดูแลระบบทำ 4 ขั้นแรก ครูผู้สอนทำขั้น 5 ถึง 6 แล้วนักเรียนจึงเช็กคะแนนได้">
        <defs>
          <marker id="hA" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="7" markerHeight="7"
                  orient="auto-start-reverse"><polygon points="0,1 9,5 0,9" fill="currentColor"/></marker>
        </defs>
        <rect class="dgm-band" x="0" y="28"  width="820" height="86" rx="6"/>
        <rect class="dgm-band" x="0" y="150" width="820" height="76" rx="6"/>
        <rect class="dgm-band" x="0" y="262" width="820" height="66" rx="6"/>
        <text class="dgm-n" x="14" y="58">ผู้ดูแล</text>
        <text class="dgm-n" x="14" y="72">ระบบ</text>
        <text class="dgm-n" x="14" y="186">ครูผู้สอน</text>
        <text class="dgm-n" x="14" y="296">นักเรียน</text>

        <rect class="dgm-box" x="86"  y="42" width="152" height="58" rx="5"/>
        <rect class="dgm-box" x="262" y="42" width="152" height="58" rx="5"/>
        <rect class="dgm-box" x="438" y="42" width="152" height="58" rx="5"/>
        <rect class="dgm-box" x="614" y="42" width="152" height="58" rx="5"/>
        <text class="dgm-n" x="96"  y="59">1</text>
        <text class="dgm-n" x="272" y="59">2</text>
        <text class="dgm-n" x="448" y="59">3</text>
        <text class="dgm-n" x="624" y="59">4</text>
        <text class="dgm-t"    x="162" y="77" text-anchor="middle">นำเข้ารายชื่อนักเรียน</text>
        <text class="dgm-t-sm" x="162" y="93" text-anchor="middle">CSV ทีเดียวทั้งโรงเรียน</text>
        <text class="dgm-t"    x="338" y="77" text-anchor="middle">สร้างบัญชีครู</text>
        <text class="dgm-t-sm" x="338" y="93" text-anchor="middle">เมนูผู้ใช้ระบบ</text>
        <text class="dgm-t"    x="514" y="77" text-anchor="middle">สร้างรายวิชา</text>
        <text class="dgm-t-sm" x="514" y="93" text-anchor="middle">พร้อมมอบหมายครู</text>
        <text class="dgm-t"    x="690" y="77" text-anchor="middle">ลงทะเบียนนักเรียน</text>
        <text class="dgm-t-sm" x="690" y="93" text-anchor="middle">เลือกเด็กเข้าวิชา</text>

        <line class="dgm-line" x1="238" y1="71" x2="256" y2="71" marker-end="url(#hA)"/>
        <line class="dgm-line" x1="414" y1="71" x2="432" y2="71" marker-end="url(#hA)"/>
        <line class="dgm-line" x1="590" y1="71" x2="608" y2="71" marker-end="url(#hA)"/>

        <path class="dgm-line" d="M690 100 L690 126 Q690 134 682 134 L170 134 Q162 134 162 142 L162 158"
              marker-end="url(#hA)"/>
        <text class="dgm-t-sm" x="426" y="129" text-anchor="middle">ส่งต่อให้ครูผู้สอน</text>

        <rect class="dgm-box"     x="86"  y="164" width="152" height="52" rx="5"/>
        <rect class="dgm-box-key" x="262" y="164" width="152" height="52" rx="5"/>
        <text class="dgm-n" x="96"  y="181">5</text>
        <text class="dgm-n" x="272" y="181">6</text>
        <text class="dgm-t"     x="162" y="198" text-anchor="middle">เพิ่มรายการงาน</text>
        <text class="dgm-t-sm"  x="162" y="212" text-anchor="middle">คะแนนเต็ม + กำหนดส่ง</text>
        <text class="dgm-t-key" x="338" y="198" text-anchor="middle">บันทึกคะแนน</text>
        <text class="dgm-t-sm"  x="338" y="212" text-anchor="middle">กรอกทั้งห้องในตารางเดียว</text>
        <line class="dgm-line" x1="238" y1="190" x2="256" y2="190" marker-end="url(#hA)"/>

        <path class="dgm-line" d="M338 216 L338 238 Q338 246 330 246 L170 246 Q162 246 162 254 L162 270"
              marker-end="url(#hA)"/>
        <rect class="dgm-box" x="86" y="276" width="152" height="46" rx="5"/>
        <text class="dgm-n" x="96" y="293">7</text>
        <text class="dgm-t" x="162" y="306" text-anchor="middle">เช็กคะแนน / งานค้าง</text>
      </svg>
      <figcaption class="help-cap">
        ขั้น 1–4 เป็นงานทะเบียนของคุณ · ขั้น 5–6 เป็นงานวิชาการที่ครูผู้สอนทำเอง ·
        นักเรียนไม่ต้องทำอะไรเลยนอกจากเข้าไปดู
      </figcaption>
    </figure>
  </div>
</div>
<?php endif; ?>

<?php /* ============================================ ครู+ผู้ดูแล: ที่มาของช่องคะแนน */ ?>
<?php if ($role !== 'student'): ?>
<div class="card">
  <div class="card-head">
    <h2>ช่องคะแนนเกิดขึ้นได้อย่างไร
      <span class="sub">จุดที่สงสัยกันบ่อยที่สุด — เพิ่มนักเรียนแล้วทำไมยังไม่มีช่องให้กรอกคะแนน</span></h2>
  </div>
  <div class="card-body">
    <figure class="help-fig">
      <svg viewBox="0 0 740 400" role="img"
           aria-label="ช่องคะแนนเกิดจากนักเรียนที่ลงทะเบียนในรายวิชา คูณกับจำนวนรายการงานในวิชานั้น">
        <defs>
          <marker id="hB" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="7" markerHeight="7"
                  orient="auto-start-reverse"><polygon points="0,1 9,5 0,9" fill="currentColor"/></marker>
        </defs>
        <text class="dgm-n" x="40" y="34">ก. นักเรียนที่ลงทะเบียน</text>
        <rect class="dgm-box" x="40" y="48"  width="118" height="36" rx="5"/>
        <rect class="dgm-box" x="40" y="96"  width="118" height="36" rx="5"/>
        <rect class="dgm-box" x="40" y="144" width="118" height="36" rx="5"/>
        <text class="dgm-t" x="99" y="71"  text-anchor="middle">นักเรียน ก</text>
        <text class="dgm-t" x="99" y="119" text-anchor="middle">นักเรียน ข</text>
        <text class="dgm-t" x="99" y="167" text-anchor="middle">นักเรียน ค</text>

        <line class="dgm-line" x1="158" y1="66"  x2="262" y2="110" marker-end="url(#hB)"/>
        <line class="dgm-line" x1="158" y1="114" x2="262" y2="118" marker-end="url(#hB)"/>
        <line class="dgm-line" x1="158" y1="162" x2="262" y2="126" marker-end="url(#hB)"/>
        <text class="dgm-t-sm" x="212" y="38" text-anchor="middle">ลงทะเบียนเรียน</text>
        <text class="dgm-n"    x="212" y="54" text-anchor="middle">ผู้ดูแลระบบทำ</text>

        <rect class="dgm-box" x="268" y="90" width="164" height="58" rx="5"/>
        <text class="dgm-t"    x="350" y="114" text-anchor="middle">รายวิชา</text>
        <text class="dgm-t-sm" x="350" y="133" text-anchor="middle">ว31101 · ม.4/1</text>

        <line class="dgm-line" x1="432" y1="119" x2="538" y2="119" marker-end="url(#hB)"/>
        <text class="dgm-t-sm" x="485" y="102" text-anchor="middle">ครูเพิ่มงาน</text>

        <text class="dgm-n" x="544" y="34">ข. รายการงาน</text>
        <rect class="dgm-box" x="544" y="72"  width="152" height="36" rx="5"/>
        <rect class="dgm-box" x="544" y="120" width="152" height="36" rx="5"/>
        <text class="dgm-t" x="620" y="95"  text-anchor="middle">ใบงานที่ 1</text>
        <text class="dgm-t" x="620" y="143" text-anchor="middle">สอบย่อยครั้งที่ 1</text>

        <path class="dgm-line" d="M99 186 L99 232 Q99 244 111 244 L286 244" marker-end="url(#hB)"/>
        <path class="dgm-line" d="M620 162 L620 232 Q620 244 608 244 L474 244" marker-end="url(#hB)"/>
        <text class="dgm-t-key" x="380" y="278" text-anchor="middle">ระบบสร้างช่องคะแนนให้เอง · 3 คน × 2 งาน = 6 ช่อง</text>

        <rect class="dgm-box-key" x="292" y="294" width="88" height="30" rx="4"/>
        <rect class="dgm-box-key" x="388" y="294" width="88" height="30" rx="4"/>
        <rect class="dgm-box-key" x="292" y="330" width="88" height="30" rx="4"/>
        <rect class="dgm-box-key" x="388" y="330" width="88" height="30" rx="4"/>
        <rect class="dgm-box-key" x="292" y="366" width="88" height="30" rx="4"/>
        <rect class="dgm-box-key" x="388" y="366" width="88" height="30" rx="4"/>
        <text class="dgm-t" x="336" y="314" text-anchor="middle">9</text>
        <text class="dgm-t" x="432" y="314" text-anchor="middle">8</text>
        <text class="dgm-t" x="336" y="350" text-anchor="middle">10</text>
        <text class="dgm-t" x="432" y="350" text-anchor="middle">7</text>
        <text class="dgm-t" x="336" y="386" text-anchor="middle">ยังไม่ส่ง</text>
        <text class="dgm-t" x="432" y="386" text-anchor="middle">9</text>
      </svg>
      <figcaption class="help-cap">
        ช่องคะแนน 1 ช่อง = นักเรียนที่ <strong>ลงทะเบียนแล้ว</strong> 1 คน × รายการงาน 1 ชิ้น —
        ถ้ายังไม่ลงทะเบียนนักเรียนเข้าวิชา จะไม่มีช่องให้กรอก แม้นักเรียนจะอยู่ในทะเบียนของโรงเรียนแล้วก็ตาม
      </figcaption>
    </figure>
  </div>
</div>

<div class="card">
  <div class="card-head"><h2>เปิดหน้าบันทึกคะแนนแล้วไม่เห็นนักเรียน ให้ไล่ 3 ข้อนี้</h2></div>
  <div class="card-body">
    <ol class="help-steps">
      <li>นักเรียนอยู่ในทะเบียนแล้วหรือยัง — เมนู <code>ทะเบียนนักเรียน</code> (ผู้ดูแลระบบเป็นผู้เพิ่ม)</li>
      <li>ลงทะเบียนเข้ารายวิชานั้นแล้วหรือยัง — ปุ่ม <code>ลงทะเบียน</code> ในแถวของรายวิชา
          (ผู้ดูแลระบบเป็นผู้ทำ)</li>
      <li>รายวิชานั้นมอบหมายให้ครูคนที่ล็อกอินอยู่หรือเปล่า — ครูเห็นเฉพาะรายวิชาของตนเอง</li>
    </ol>
  </div>
</div>
<?php endif; ?>

<?php /* ============================================ ทุกบทบาท: วงจรการใช้งาน */ ?>
<div class="card">
  <div class="card-head">
    <h2>วงจรการใช้งานประจำ
      <span class="sub">สองขั้นตรงกลางเกิดขึ้นนอกระบบ — นั่นคือหัวใจของการส่งงานแบบ On-hand</span></h2>
  </div>
  <div class="card-body">
    <figure class="help-fig">
      <svg viewBox="0 0 820 268" role="img"
           aria-label="วงจรการใช้งาน 5 ขั้น ขั้นทำงานและส่งงานเกิดนอกระบบบนกระดาษ ส่วนขั้นสั่งงานและบันทึกคะแนนเกิดในระบบ">
        <defs>
          <marker id="hC" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="7" markerHeight="7"
                  orient="auto-start-reverse"><polygon points="0,1 9,5 0,9" fill="currentColor"/></marker>
        </defs>
        <rect class="dgm-dash" x="316" y="42" width="312" height="104" rx="8"/>
        <text class="dgm-t-sm" x="472" y="34" text-anchor="middle">นอกระบบ — งานอยู่บนกระดาษ ในห้องเรียน</text>

        <rect class="dgm-box"     x="18"  y="60" width="140" height="68" rx="5"/>
        <rect class="dgm-box"     x="172" y="60" width="140" height="68" rx="5"/>
        <rect class="dgm-box"     x="330" y="60" width="140" height="68" rx="5"/>
        <rect class="dgm-box"     x="484" y="60" width="140" height="68" rx="5"/>
        <rect class="dgm-box-key" x="642" y="60" width="152" height="68" rx="5"/>

        <text class="dgm-t"    x="88"  y="88"  text-anchor="middle">ครูสั่งงาน</text>
        <text class="dgm-t-sm" x="88"  y="106" text-anchor="middle">เพิ่มรายการงาน</text>
        <text class="dgm-t-sm" x="88"  y="120" text-anchor="middle">ในระบบ</text>
        <text class="dgm-t"    x="242" y="88"  text-anchor="middle">นักเรียนเห็นงาน</text>
        <text class="dgm-t-sm" x="242" y="106" text-anchor="middle">พร้อมวันกำหนดส่ง</text>
        <text class="dgm-t"    x="400" y="88"  text-anchor="middle">ทำงานลงกระดาษ</text>
        <text class="dgm-t-sm" x="400" y="106" text-anchor="middle">ไม่มีการอัปโหลด</text>
        <text class="dgm-t"    x="554" y="88"  text-anchor="middle">ส่งกับครูโดยตรง</text>
        <text class="dgm-t-sm" x="554" y="106" text-anchor="middle">ในคาบ / ห้องพักครู</text>
        <text class="dgm-t-key" x="718" y="88"  text-anchor="middle">ครูบันทึกคะแนน</text>
        <text class="dgm-t-sm"  x="718" y="106" text-anchor="middle">+ สถานะการส่ง</text>
        <text class="dgm-t-sm"  x="718" y="120" text-anchor="middle">ในระบบ</text>

        <line class="dgm-line" x1="158" y1="94" x2="166" y2="94" marker-end="url(#hC)"/>
        <line class="dgm-line" x1="312" y1="94" x2="324" y2="94" marker-end="url(#hC)"/>
        <line class="dgm-line" x1="470" y1="94" x2="478" y2="94" marker-end="url(#hC)"/>
        <line class="dgm-line" x1="624" y1="94" x2="636" y2="94" marker-end="url(#hC)"/>

        <path class="dgm-line-key" d="M718 128 L718 194 Q718 204 708 204 L252 204 Q242 204 242 194 L242 134"
              marker-end="url(#hC)"/>
        <text class="dgm-t-key" x="480" y="228" text-anchor="middle">นักเรียนเห็นคะแนนและสถานะเปลี่ยนทันทีที่ครูกดบันทึก</text>
      </svg>
      <figcaption class="help-cap">
        ระบบไม่รับไฟล์งานและไม่มีที่เก็บงานนักเรียน — เก็บเฉพาะผลลัพธ์
        ครูจึงไม่ต้องเปลี่ยนวิธีสอน แค่เปลี่ยนจากจดคะแนนในสมุดมาคีย์ลงตารางแทน
      </figcaption>
    </figure>
  </div>
</div>

<?php /* ============================================ ทุกบทบาท: ความหมายของสถานะ */ ?>
<div class="card">
  <div class="card-head">
    <h2>ความหมายของสถานะการส่งงาน
      <span class="sub">สถานะนี้ครูเป็นผู้บันทึก ไม่ได้เปลี่ยนเองอัตโนมัติจากการอัปโหลด</span></h2>
  </div>
  <div class="card-body">
    <div class="legend-grid">
      <div class="legend-item"><span class="badge badge-muted">รอบันทึก</span>
        <span>ครูยังไม่ได้บันทึกอะไรลงช่องนี้ · นับรวมเป็น “งานค้าง”</span></div>
      <div class="legend-item"><span class="badge badge-success">ส่งแล้ว</span>
        <span>ครูรับงานแล้ว และบันทึกคะแนนเรียบร้อย</span></div>
      <div class="legend-item"><span class="badge badge-warning">ส่งช้า</span>
        <span>ส่งหลังวันกำหนด ครูรับไว้แล้วแต่ทำเครื่องหมายไว้</span></div>
      <div class="legend-item"><span class="badge badge-danger">ยังไม่ส่ง</span>
        <span>ครูยืนยันว่ายังไม่ได้รับงาน · นับรวมเป็น “งานค้าง”</span></div>
      <div class="legend-item"><span class="badge badge-info">ยกเว้น</span>
        <span>ได้รับการยกเว้น เช่น ลาป่วย หรือเข้าร่วมกิจกรรมของโรงเรียน</span></div>
    </div>
  </div>
</div>

<?php /* ============================================ ครู: เคล็ดลับ */ ?>
<?php if ($role === 'teacher'): ?>
<div class="card">
  <div class="card-head">
    <h2>บันทึกคะแนนทั้งห้องให้เร็วขึ้น<span class="sub">ทุกอย่างอยู่ในตารางเดียว ไม่ต้องเปิดทีละคน</span></h2>
  </div>
  <div class="card-body">
    <div class="help-tip"><?= icon('check') ?>
      <div>กรอกคะแนนแล้วกด <strong>Enter</strong> เพื่อกระโดดไปช่องของนักเรียนคนถัดไปทันที
        ไม่ต้องใช้เมาส์เลยทั้งห้อง</div></div>
    <div class="help-tip"><?= icon('check') ?>
      <div>พอกรอกคะแนน ระบบตั้งสถานะเป็น <strong>ส่งแล้ว</strong> ให้อัตโนมัติ —
        แก้เฉพาะคนที่ส่งช้าหรือยังไม่ส่ง</div></div>
    <div class="help-tip"><?= icon('check') ?>
      <div>ช่อง <strong>ตั้งสถานะทั้งห้อง</strong> ด้านบนตาราง ใช้เวลาที่ทั้งห้องส่งครบ
        หรือยังไม่ได้ตรวจสักคน แล้วค่อยแก้รายคน</div></div>
    <div class="help-tip"><?= icon('upload') ?>
      <div>ถ้าตรวจงานใน Excel อยู่แล้ว ใช้ <strong>นำเข้าคะแนน CSV</strong> จากหน้าบันทึกคะแนน
        อัปโหลดทีเดียวทั้งห้องได้ (ไฟล์ตัวอย่างอยู่ในหน้านั้น)</div></div>
    <div class="help-tip"><?= icon('alert') ?>
      <div>ถ้าเผลอพิมพ์ตัวอักษรลงช่องคะแนน ระบบจะ <strong>ข้ามแถวนั้น</strong> และแจ้งจำนวนที่ข้าม
        ไม่บันทึกเป็น 0 ให้โดยไม่ตั้งใจ</div></div>
  </div>
</div>
<?php endif; ?>

<?php /* ============================================ นักเรียน: คำถามพบบ่อย */ ?>
<?php if ($role === 'student'): ?>
<div class="card">
  <div class="card-head"><h2>คำถามที่ถามกันบ่อย</h2></div>
  <div class="card-body">
    <div class="help-tip"><?= icon('alert') ?>
      <div><strong>ส่งงานไปแล้ว ทำไมยังขึ้นว่ารอบันทึก?</strong><br>
        สถานะจะเปลี่ยนเมื่อครูบันทึกลงระบบเท่านั้น ซึ่งอาจไม่ใช่วันเดียวกับที่ส่ง
        ถ้าผ่านไปหลายวันแล้วยังไม่เปลี่ยน ให้แจ้งครูผู้สอนของวิชานั้น</div></div>
    <div class="help-tip"><?= icon('file') ?>
      <div><strong>อัปโหลดไฟล์งานในระบบได้ไหม?</strong><br>
        ไม่ได้ และไม่ต้องทำ — ระบบนี้ใช้ดูคะแนนกับงานค้างอย่างเดียว การส่งงานยังส่งกับครูโดยตรงเหมือนเดิม</div></div>
    <div class="help-tip"><?= icon('chart') ?>
      <div><strong>ทำไมคะแนนรวมไม่เท่ากับคะแนนเต็มของวิชา?</strong><br>
        ร้อยละที่แสดงคิดจาก <em>เฉพาะงานที่ครูบันทึกคะแนนแล้ว</em> งานที่ยังไม่ตรวจจะยังไม่ถูกนำมาคิด
        ตัวเลขจึงขยับขึ้นลงได้ระหว่างเทอม</div></div>
    <div class="help-tip"><?= icon('shield') ?>
      <div><strong>ลืมรหัสผ่านทำอย่างไร?</strong><br>
        แจ้งครูหรือผู้ดูแลระบบเพื่อรีเซ็ตให้ ระบบจะตั้งรหัสผ่านกลับเป็นรหัสนักเรียนของคุณ
        แล้วให้ตั้งรหัสใหม่ทันทีที่เข้าครั้งถัดไป</div></div>
    <div class="help-tip"><?= icon('users') ?>
      <div><strong>คนอื่นเห็นคะแนนของเราไหม?</strong><br>
        ไม่เห็น — นักเรียนเห็นเฉพาะของตัวเอง ครูเห็นเฉพาะวิชาที่ตัวเองสอน
        ส่วนผู้ดูแลระบบดูแลแค่ทะเบียนและบัญชี ไม่เห็นคะแนนเลย</div></div>
  </div>
</div>
<?php endif; ?>

<?php /* ============================================ ครู+ผู้ดูแล: เส้นแบ่งสิทธิ์ */ ?>
<?php if ($role !== 'student'): ?>
<div class="card">
  <div class="card-head">
    <h2>ใครเห็นอะไรได้บ้าง
      <span class="sub">ระบบแยกงานธุรการกับงานวิชาการออกจากกัน เพื่อไม่ให้ข้อมูลรายบุคคลกระจายเกินจำเป็น</span></h2>
  </div>
  <div class="card-body">
    <figure class="help-fig">
      <svg viewBox="0 0 800 316" role="img"
           aria-label="ผู้ดูแลระบบเข้าถึงทะเบียนนักเรียนได้เต็มที่แต่ถูกปิดกั้นจากข้อมูลคะแนน ครูผู้สอนเข้าถึงคะแนนเฉพาะวิชาที่สอน นักเรียนเห็นเฉพาะของตนเอง">
        <defs>
          <marker id="hD" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="7" markerHeight="7"
                  orient="auto-start-reverse"><polygon points="0,1 9,5 0,9" fill="currentColor"/></marker>
        </defs>
        <rect class="dgm-box" x="20" y="118" width="168" height="60" rx="5"/>
        <text class="dgm-t"    x="104" y="144" text-anchor="middle">ผู้ดูแลระบบ</text>
        <text class="dgm-t-sm" x="104" y="162" text-anchor="middle">งานธุรการ</text>

        <rect class="dgm-box" x="612" y="30" width="168" height="60" rx="5"/>
        <text class="dgm-t"    x="696" y="56" text-anchor="middle">ครูผู้สอน</text>
        <text class="dgm-t-sm" x="696" y="74" text-anchor="middle">งานวิชาการ</text>

        <rect class="dgm-box" x="612" y="216" width="168" height="60" rx="5"/>
        <text class="dgm-t"    x="696" y="242" text-anchor="middle">นักเรียน</text>
        <text class="dgm-t-sm" x="696" y="260" text-anchor="middle">เจ้าของข้อมูล</text>

        <rect class="dgm-box" x="300" y="30" width="196" height="60" rx="5"/>
        <text class="dgm-t"    x="398" y="56" text-anchor="middle">ทะเบียนนักเรียน</text>
        <text class="dgm-t-sm" x="398" y="74" text-anchor="middle">ชื่อ ชั้น ห้อง รหัสผ่าน</text>

        <rect class="dgm-box-key" x="300" y="216" width="196" height="60" rx="5"/>
        <text class="dgm-t-key" x="398" y="242" text-anchor="middle">คะแนน &amp; งานค้าง</text>
        <text class="dgm-t-sm"  x="398" y="260" text-anchor="middle">รายบุคคล</text>

        <path class="dgm-line" d="M104 118 L104 60 Q104 52 114 52 L292 52" marker-end="url(#hD)"/>
        <text class="dgm-t-sm" x="212" y="42" text-anchor="middle">เพิ่ม แก้ ลบ รีเซ็ตรหัส</text>

        <path class="dgm-line-no" d="M104 178 L104 246 Q104 254 114 254 L292 254"/>
        <line x1="184" y1="240" x2="208" y2="268" class="dgm-line-no" stroke-dasharray="0"/>
        <line x1="208" y1="240" x2="184" y2="268" class="dgm-line-no" stroke-dasharray="0"/>
        <text class="dgm-t-no" x="196" y="296" text-anchor="middle">ไม่มีสิทธิ์เห็น · หน้าคะแนนตอบ 403</text>

        <line class="dgm-line" x1="612" y1="60" x2="504" y2="60" marker-end="url(#hD)"/>
        <text class="dgm-t-sm" x="558" y="84" text-anchor="middle">เฉพาะเด็กในวิชาที่สอน</text>

        <path class="dgm-line" d="M696 90 L696 246 L504 246" marker-end="url(#hD)"/>
        <text class="dgm-t-sm" x="600" y="180" text-anchor="middle">บันทึก / แก้ไข</text>
        <text class="dgm-t-sm" x="600" y="196" text-anchor="middle">เฉพาะวิชาที่สอน</text>

        <line class="dgm-line" x1="612" y1="252" x2="504" y2="252" marker-end="url(#hD)"/>
        <text class="dgm-t-sm" x="558" y="290" text-anchor="middle">ดูของตัวเอง</text>
      </svg>
      <figcaption class="help-cap">
        เส้นประกากบาทคือขอบเขตที่บังคับไว้ในโค้ดฝั่งเซิร์ฟเวอร์ ไม่ใช่แค่ซ่อนปุ่ม —
        ถ้าผู้ดูแลระบบพิมพ์ URL ของหน้าคะแนนเข้าไปตรง ๆ ระบบจะปฏิเสธด้วยรหัส 403
      </figcaption>
    </figure>

    <div class="table-wrap" style="margin-top:22px">
      <table class="tbl">
        <thead>
          <tr><th>เมนูในระบบ</th>
              <th class="t-center">ผู้ดูแล</th><th class="t-center">ครู</th><th class="t-center">นักเรียน</th></tr>
        </thead>
        <tbody>
          <tr><td>ภาพรวมระบบ / แดชบอร์ด</td>
              <td class="t-center"><span class="badge badge-success">✓</span></td>
              <td class="t-center"><span class="badge badge-success">✓</span></td>
              <td class="t-center"><span class="badge badge-success">✓</span></td></tr>
          <tr><td>ทะเบียนนักเรียน</td>
              <td class="t-center"><span class="badge badge-success">✓</span></td>
              <td class="t-center"><span class="badge badge-warning">เฉพาะวิชาตน</span></td>
              <td class="t-center"><span class="badge badge-muted">✗</span></td></tr>
          <tr><td>รายวิชา</td>
              <td class="t-center"><span class="badge badge-success">✓</span></td>
              <td class="t-center"><span class="badge badge-warning">ของตนเอง</span></td>
              <td class="t-center"><span class="badge badge-muted">✗</span></td></tr>
          <tr><td>ลงทะเบียนนักเรียนเข้าวิชา</td>
              <td class="t-center"><span class="badge badge-success">✓</span></td>
              <td class="t-center"><span class="badge badge-muted">✗</span></td>
              <td class="t-center"><span class="badge badge-muted">✗</span></td></tr>
          <tr><td>รายการงาน</td>
              <td class="t-center"><span class="badge badge-muted">✗</span></td>
              <td class="t-center"><span class="badge badge-success">✓</span></td>
              <td class="t-center"><span class="badge badge-warning">ดูอย่างเดียว</span></td></tr>
          <tr><td>บันทึกคะแนน</td>
              <td class="t-center"><span class="badge badge-muted">✗</span></td>
              <td class="t-center"><span class="badge badge-success">✓</span></td>
              <td class="t-center"><span class="badge badge-muted">✗</span></td></tr>
          <tr><td>ติดตามงานค้าง</td>
              <td class="t-center"><span class="badge badge-muted">✗</span></td>
              <td class="t-center"><span class="badge badge-success">✓</span></td>
              <td class="t-center"><span class="badge badge-warning">ของตนเอง</span></td></tr>
          <tr><td>รายงานสรุป / พิมพ์ / ส่งออกคะแนน</td>
              <td class="t-center"><span class="badge badge-muted">✗</span></td>
              <td class="t-center"><span class="badge badge-success">✓</span></td>
              <td class="t-center"><span class="badge badge-muted">✗</span></td></tr>
          <tr><td>นำเข้ารายชื่อ · ส่งออกรายชื่อ · รีเซ็ตรหัสผ่าน</td>
              <td class="t-center"><span class="badge badge-success">✓</span></td>
              <td class="t-center"><span class="badge badge-muted">✗</span></td>
              <td class="t-center"><span class="badge badge-muted">✗</span></td></tr>
          <tr><td>ผู้ใช้ระบบ</td>
              <td class="t-center"><span class="badge badge-success">✓</span></td>
              <td class="t-center"><span class="badge badge-muted">✗</span></td>
              <td class="t-center"><span class="badge badge-muted">✗</span></td></tr>
        </tbody>
      </table>
    </div>
  </div>
</div>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
