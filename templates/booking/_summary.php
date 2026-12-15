<dl class="summary">
    <dt>Servizi</dt>
    <dd><?= $e(implode(', ', $summary['services'])) ?></dd>
    <dt>Durata</dt>
    <dd><?= $e($summary['duration']) ?></dd>
<?php if ($summary['price'] !== null): ?>
    <dt>Prezzo indicativo</dt>
    <dd><?= $e($summary['price']) ?></dd>
<?php endif; ?>
    <dt>Con</dt>
    <dd><?= $e($summary['operator']) ?></dd>
    <dt>Quando</dt>
    <dd><?= $e($summary['date']) ?>, ore <?= $e($summary['time']) ?></dd>
</dl>
