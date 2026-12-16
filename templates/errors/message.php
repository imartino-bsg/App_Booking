<section class="card auth-card">
    <h1><?= $e($heading) ?></h1>
<?php if (!empty($linkHref)): ?>
    <p><a href="<?= $e($linkHref) ?>"><?= $e($linkText) ?></a></p>
<?php endif; ?>
</section>
