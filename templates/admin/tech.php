<?php
/**
 * Sezione tecnica (solo installatore).
 * @var array<string,string> $values @var array<string,string> $errors @var string|null $flash
 * @var string $appVersion @var string $dbVersion @var string $cron @var string $logoUrl
 * @var bool $hasSmtpPass @var bool $hasGoogleSecret @var string|null $flashError
 * @var list<string> $pending migrazioni non ancora applicate
 */
?>
<h1>Sezione tecnica</h1>
<?php if (!empty($flash)): ?><p class="notice" role="status"><?= $e($flash) ?></p><?php endif; ?>
<?php if (!empty($flashError)): ?><p class="error" role="alert"><?= $e($flashError) ?></p><?php endif; ?>
<?php if (!empty($errors['save'])): ?><p class="error" role="alert"><?= $e($errors['save']) ?></p><?php endif; ?>
<section class="card setting-item">
    <h2>Versioni</h2>
    <dl class="summary">
        <dt>Versione installata</dt><dd><?= $e($appVersion !== '' ? $appVersion : 'sconosciuta') ?></dd>
        <dt>Versione del database</dt><dd><?= $e($dbVersion !== '' ? $dbVersion : 'nessuna migrazione') ?></dd>
        <dt>Comando per il cron (ogni 15 minuti)</dt><dd><code><?= $e($cron) ?></code></dd>
    </dl>
</section>
<section class="card setting-item">
<?php if ($pending === []): ?>
    <h2>Database</h2>
    <p>Il database è aggiornato.</p>
<?php else: ?>
    <h2>Aggiornamento del database disponibile</h2>
    <p>I file caricati con l'aggiornamento contengono modifiche al database non ancora applicate:</p>
    <ul>
<?php foreach ($pending as $name): ?>
        <li><code><?= $e($name) ?></code></li>
<?php endforeach; ?>
    </ul>
    <p class="muted">Prima di procedere conviene fare una copia del database dal pannello dell'hosting.</p>
    <form method="post" action="<?= $e(($basePath ?? '') . '/admin/tecnico/aggiorna-database') ?>">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <button type="submit" class="primary">Aggiorna database</button>
    </form>
<?php endif; ?>
</section>
<form method="post" action="<?= $e(($basePath ?? '') . '/admin/tecnico') ?>" enctype="multipart/form-data">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <section class="card setting-item">
        <h2>Salone</h2>
        <div class="settings-form">
<?php include __DIR__ . '/../install/_salon_fields.php'; ?>
        </div>
    </section>
    <section class="card setting-item">
        <h2>Email (SMTP)</h2>
        <div class="settings-form">
<?php include __DIR__ . '/../install/_smtp_fields.php'; ?>
        </div>
        <p class="muted">«Invia email di prova» usa i valori qui sopra senza salvarli e scrive al tuo indirizzo.</p>
        <button type="submit" name="action" value="test" class="secondary">Invia email di prova</button>
    </section>
    <section class="card setting-item">
        <h2>Accesso con Google</h2>
        <div class="settings-form">
<?php include __DIR__ . '/../install/_google_fields.php'; ?>
        </div>
    </section>
    <button type="submit" name="action" value="save" class="primary">Salva</button>
</form>
