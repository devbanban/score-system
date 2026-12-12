/* ระบบตรวจคะแนนรายบุคคล — สคริปต์ส่วนหน้า */
(function () {
  'use strict';

  /* ---------- เมนูบนมือถือ ---------- */
  var toggle  = document.getElementById('menuToggle');
  var sidebar = document.getElementById('sidebar');
  var scrim   = document.getElementById('scrim');

  function closeMenu() {
    if (sidebar) sidebar.classList.remove('is-open');
    if (scrim) scrim.classList.remove('is-open');
  }
  if (toggle && sidebar) {
    toggle.addEventListener('click', function () {
      sidebar.classList.toggle('is-open');
      if (scrim) scrim.classList.toggle('is-open');
    });
  }
  if (scrim) scrim.addEventListener('click', closeMenu);

  /* ---------- ยืนยันก่อนลบ ---------- */
  document.addEventListener('submit', function (ev) {
    var form = ev.target;
    var msg = form.getAttribute('data-confirm');
    if (msg && !window.confirm(msg)) ev.preventDefault();
  });

  /* ---------- ส่งฟอร์มตัวกรองอัตโนมัติ ---------- */
  document.querySelectorAll('[data-auto-submit]').forEach(function (el) {
    el.addEventListener('change', function () { el.form && el.form.submit(); });
  });

  /* ---------- ค้นหาในตารางแบบทันที ---------- */
  document.querySelectorAll('[data-filter-table]').forEach(function (box) {
    var table = document.querySelector(box.getAttribute('data-filter-table'));
    if (!table) return;
    box.addEventListener('input', function () {
      var q = box.value.trim().toLowerCase();
      table.querySelectorAll('tbody tr').forEach(function (tr) {
        tr.style.display = (!q || tr.textContent.toLowerCase().indexOf(q) > -1) ? '' : 'none';
      });
    });
  });

  /* ---------- ตารางบันทึกคะแนน ---------- */
  var gradeForm = document.getElementById('gradeForm');
  if (gradeForm) {
    // จำกัดคะแนนไม่ให้เกินคะแนนเต็ม + ตั้งสถานะเป็น "ส่งแล้ว" อัตโนมัติเมื่อกรอกคะแนน
    gradeForm.addEventListener('input', function (ev) {
      var el = ev.target;
      if (!el.classList.contains('score-input')) return;
      var max = parseFloat(el.getAttribute('max'));
      var val = parseFloat(el.value);
      if (!isNaN(max) && !isNaN(val) && val > max) el.value = max;
      if (!isNaN(val)) {
        var row = el.closest('tr');
        var sel = row && row.querySelector('.status-select');
        if (sel && sel.value === 'pending') sel.value = 'submitted';
      }
    });

    // เลื่อนลงแถวถัดไปด้วย Enter
    gradeForm.addEventListener('keydown', function (ev) {
      if (ev.key !== 'Enter' || !ev.target.classList.contains('score-input')) return;
      ev.preventDefault();
      var inputs = Array.prototype.slice.call(gradeForm.querySelectorAll('.score-input'));
      var i = inputs.indexOf(ev.target);
      if (i > -1 && inputs[i + 1]) { inputs[i + 1].focus(); inputs[i + 1].select(); }
    });

    // ตั้งสถานะทั้งคอลัมน์
    var bulk = document.getElementById('bulkStatus');
    if (bulk) {
      bulk.addEventListener('change', function () {
        if (!bulk.value) return;
        gradeForm.querySelectorAll('.status-select').forEach(function (s) { s.value = bulk.value; });
        bulk.value = '';
      });
    }

    // เตือนเมื่อออกจากหน้าโดยยังไม่บันทึก
    var dirty = false;
    gradeForm.addEventListener('input', function () { dirty = true; });
    gradeForm.addEventListener('submit', function () { dirty = false; });
    window.addEventListener('beforeunload', function (ev) {
      if (dirty) { ev.preventDefault(); ev.returnValue = ''; }
    });
  }

  /* ---------- ปุ่มพิมพ์ ---------- */
  document.querySelectorAll('[data-print]').forEach(function (btn) {
    btn.addEventListener('click', function () { window.print(); });
  });

  /* ---------- เงาบอกว่าตารางยังเลื่อนไปทางขวาได้อีก ----------
     ใส่คลาสให้เฉพาะตอนที่เลื่อนได้จริง คอลัมน์ปุ่มที่ตรึงไว้จะได้ไม่มีเงาลอย ๆ
     เวลาตารางพอดีจอ */
  document.querySelectorAll('.table-wrap').forEach(function (wrap) {
    function update() {
      var more = wrap.scrollWidth - wrap.clientWidth - wrap.scrollLeft > 2;
      wrap.classList.toggle('is-scrolled', more);
    }
    update();
    wrap.addEventListener('scroll', update, { passive: true });
    window.addEventListener('resize', update);
  });
})();
