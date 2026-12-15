<p>Un cliente ha disdetto online il seguente appuntamento.</p>
<table role="presentation" cellpadding="4" cellspacing="0" style="margin:12px 0;">
<tr><td><strong>Cliente</strong></td><td><?= $e($customerName) ?></td></tr>
<?php if ((string) $customerPhone !== '') : ?><tr><td><strong>Telefono</strong></td><td><?= $e($customerPhone) ?></td></tr><?php endif; ?>
<tr><td><strong>Data</strong></td><td><?= $e($dateLong) ?></td></tr>
<tr><td><strong>Ora</strong></td><td><?= $e($time) ?></td></tr>
<tr><td><strong>Servizi</strong></td><td><?= $e(implode(', ', $services)) ?></td></tr>
</table>
