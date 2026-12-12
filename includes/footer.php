    </div><!-- /.content -->

    <footer class="foot">
        <span>
            <?= e(APP_NAME) ?> · <?= e(SCHOOL_NAME) ?>
            <?php if (CREDIT_NAME !== ''): ?>
                <span class="credit">พัฒนาโดย
                    <a href="<?= e(CREDIT_URL) ?>" target="_blank" rel="noopener noreferrer">
                        <?= e(CREDIT_NAME) ?></a>
                </span>
            <?php endif; ?>
        </span>
        <span>
            <a href="<?= e(url('privacy.php')) ?>">นโยบายความเป็นส่วนตัว</a>
            &nbsp;·&nbsp;ปีการศึกษา <?= e((string)(date('Y') + 543)) ?>
        </span>
    </footer>
</main><!-- /.main -->

<div class="scrim" id="scrim"></div>
</div><!-- /.app -->

<?php
// เวอร์ชันตามเวลาที่ไฟล์ถูกแก้ เพื่อให้เบราว์เซอร์โหลดสคริปต์ใหม่หลังอัปเดต
$jsPath = __DIR__ . '/../assets/js/app.js';
$jsVer  = is_file($jsPath) ? (string)filemtime($jsPath) : '1';
?>
<script src="<?= e(url('assets/js/app.js')) ?>?v=<?= e($jsVer) ?>"></script>
<?php if (!empty($extraScripts)) echo $extraScripts; ?>
</body>
</html>
