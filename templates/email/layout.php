<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="utf-8">
<title><?= $e($title) ?></title>
</head>
<body style="margin:0;padding:0;background:#f4f4f5;font-family:Arial,Helvetica,sans-serif;color:#1f2937;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f5;">
<tr><td align="center" style="padding:24px 12px;">
<table role="presentation" width="560" cellpadding="0" cellspacing="0" style="max-width:560px;width:100%;background:#ffffff;border-radius:6px;">
<tr><td style="background:<?= $e($color) ?>;color:#ffffff;padding:18px 24px;font-size:20px;font-weight:bold;">
<?php if (!empty($logoCid)): ?><img src="cid:<?= $e($logoCid) ?>" alt="<?= $e($salonName) ?>" height="48" style="display:block;height:48px;width:auto;max-width:100%;border:0;margin-bottom:8px;background:#ffffff;border-radius:4px;"><?php endif; ?>
<?= $e($salonName) ?></td></tr>
<tr><td style="padding:24px;font-size:16px;line-height:1.5;">
<?= $body ?>
</td></tr>
</table>
</td></tr>
</table>
</body>
</html>
