<?php
/** @var array<string,string> $summary @var array<string,string> $errors */
$rows = [
    'db' => 'Database', 'installer' => 'Installatore', 'owner' => 'Titolare', 'salon' => 'Salone',
    'base_url' => 'Indirizzo del sito', 'timezone' => 'Fuso orario', 'smtp' => 'Email',
];
?>
<h1><?= $e($title) ?></h1>
<?php if (!empty($errors['complete'])): ?><p class="error" role="alert"><?= $e($errors['complete']) ?></p><?php endif; ?>
<dl class="summary">
<?php foreach ($rows as $key => $label): ?>
    <dt><?= $e($label) ?></dt><dd><?= $e($summary[$key]) ?></dd>
<?php endforeach; ?>
    <dt>Accesso con Google</dt><dd><?= $summary['google'] !== '' ? $e($summary['google']) : 'non ancora configurato' ?></dd>
</dl>
<h2>Operazione pianificata (cron)</h2>
<p>Nel pannello dell'hosting pianifica questo comando ogni 15 minuti (espressione <code>*/15 * * * *</code>):</p>
<pre class="cmd"><?= $e($summary['cron']) ?></pre>
<p>Serve a inviare i promemoria in orario. Se l'hosting non permette di pianificare comandi, i promemoria partono comunque quando qualcuno visita il sito, solo con meno puntualità nelle ore senza visite.</p>
<form method="post" action="<?= $e(($basePath ?? '') . '/install') ?>" class="settings-form">
<?php include __DIR__ . '/_form_open.php'; ?>
    <button type="submit" class="primary">Completa installazione</button>
</form>
