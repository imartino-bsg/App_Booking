<?php
/** @var int $step @var int $last @var int $reached @var array<int,string> $titles @var string $stepContent */
?>
<section class="card install" data-step="<?= (int) $step ?>">
    <p class="muted">Installazione – passo <?= (int) $step ?> di <?= (int) $last ?></p>
    <ol class="wizard-steps">
<?php foreach ($titles as $n => $label): ?>
        <li<?= $n === $step ? ' aria-current="step"' : '' ?>>
<?php if ($n <= $reached && $n !== $step): ?>
            <a href="<?= $e(($basePath ?? '') . '/install?passo=' . $n) ?>"><?= $e($label) ?></a>
<?php else: ?>
            <span><?= $e($label) ?></span>
<?php endif; ?>
        </li>
<?php endforeach; ?>
    </ol>
<?= $stepContent ?>
</section>
