<table role="presentation" cellpadding="4" cellspacing="0" style="margin:12px 0;">
<tr><td><strong>Data</strong></td><td><?= $e($dateLong) ?></td></tr>
<tr><td><strong>Ora</strong></td><td><?= $e($time) ?></td></tr>
<tr><td><strong>Servizi</strong></td><td><?= $e(implode(', ', $services)) ?></td></tr>
</table>
