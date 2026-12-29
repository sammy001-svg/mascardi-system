    <footer class="cp-foot">
        <?= e(getSetting('company_name', 'Mascardi')) ?>
        <?php $__ph = trim((string)(companyContact()['phone'] ?? '')); if ($__ph !== ''): ?> · <a href="tel:<?= e(preg_replace('/[^\d+]/', '', $__ph)) ?>"><?= e($__ph) ?></a><?php endif; ?>
        <?php $__em = trim((string)(companyContact()['email'] ?? '')); if ($__em !== ''): ?> · <a href="mailto:<?= e($__em) ?>"><?= e($__em) ?></a><?php endif; ?>
        · Client portal
    </footer>
</main>
</div><!-- /.cp-shell -->

<?php /* The phone's tab bar: the four places people go most, and the menu. */ ?>
<nav class="cp-tabbar" aria-label="Quick navigation">
    <a href="<?= BASE_URL ?>/client/index.php" class="<?= ($cpNav ?? '') === 'dashboard' ? 'on' : '' ?>"><i class="fa fa-house"></i>Home</a>
    <a href="<?= BASE_URL ?>/client/garage.php" class="<?= in_array($cpNav ?? '', ['garage', 'purchase', 'finance'], true) ? 'on' : '' ?>"><i class="fa fa-car-side"></i>Garage</a>
    <a href="<?= BASE_URL ?>/client/bookings.php" class="<?= in_array($cpNav ?? '', ['bookings', 'history', 'assessments'], true) ? 'on' : '' ?>"><i class="fa fa-calendar-check"></i>Service</a>
    <a href="<?= BASE_URL ?>/client/invoices.php" class="<?= in_array($cpNav ?? '', ['billing', 'quotes'], true) ? 'on' : '' ?>"><i class="fa fa-receipt"></i>Payments</a>
    <button type="button" id="cpTabMenu" class="<?= in_array($cpNav ?? '', ['documents', 'notices', 'profile'], true) ? 'on' : '' ?>"><i class="fa fa-bars"></i>Menu</button>
</nav>

<script src="<?= BASE_URL ?>/assets/vendor/bootstrap/bootstrap.bundle.min.js?v=5.3.3"></script>
<script>
(function () {
    var shell = document.getElementById('cpShell');
    function toggle(open) { document.body.classList.toggle('cp-open', open); }
    ['cpBurger', 'cpTabMenu'].forEach(function (id) {
        var b = document.getElementById(id);
        if (b) b.addEventListener('click', function () { toggle(!document.body.classList.contains('cp-open')); });
    });
    var scrim = document.getElementById('cpScrim');
    if (scrim) scrim.addEventListener('click', function () { toggle(false); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') toggle(false); });

    // Dark or light, remembered in this browser (read before paint in the header).
    // The phone's browser bar takes the page's colour too.
    function barColour(t) {
        var meta = document.querySelector('meta[name="theme-color"]');
        if (meta) meta.setAttribute('content', t === 'light' ? '#f3f6fb' : '#0b1324');
    }
    barColour(document.documentElement.getAttribute('data-theme'));
    var themeBtn = document.getElementById('cpTheme');
    if (themeBtn) themeBtn.addEventListener('click', function () {
        var root = document.documentElement;
        var next = root.getAttribute('data-theme') === 'light' ? 'dark' : 'light';
        root.setAttribute('data-theme', next);
        root.setAttribute('data-bs-theme', next);
        try { localStorage.setItem('mascardiClientTheme', next); } catch (e) {}
        barColour(next);
    });
}());
</script>
<?php if (isset($extraJs)) echo $extraJs; ?>
</body>
</html>
