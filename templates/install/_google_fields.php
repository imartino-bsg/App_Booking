<?php
/**
 * Credenziali Google OAuth, comuni a procedura guidata e sezione tecnica. Il secret non viene mai rimostrato.
 * @var array<string,string> $values @var array<string,string> $errors @var bool $hasGoogleSecret
 */
$err = static fn (string $k): string => $errors[$k] ?? '';
$redirectUri = \App\Install\ConfigForm::redirectUri($values['base_url']);
?>
    <p class="muted full">
        Nella console di Google Cloud, nel client OAuth di tipo «Applicazione web», incolla questo URI di reindirizzamento autorizzato:
        <code class="copy"><?= $e($redirectUri) ?></code>
        Tutti i passaggi sono nella guida di installazione (file <code>docs/guida-installazione.md</code> del pacchetto), capitolo «Accesso con Google».
    </p>
    <label>Client ID
        <input type="text" name="google_client_id" value="<?= $e($values['google_client_id']) ?>" autocomplete="off">
        <?php if ($m = $err('google_client_id')): ?><span class="error" role="alert"><?= $e($m) ?></span><?php endif; ?>
    </label>
    <label>Client secret
        <input type="password" name="google_client_secret" value="" autocomplete="off"<?= $hasGoogleSecret ? ' placeholder="Già inserito: lascia vuoto per non cambiarlo"' : '' ?>>
        <?php if ($m = $err('google_client_secret')): ?><span class="error" role="alert"><?= $e($m) ?></span><?php endif; ?>
    </label>
<?php if (!empty($canRemoveGoogle)): ?>
    <label class="check full">
        <input type="checkbox" name="google_remove" value="1"> Rimuovi credenziali Google (i clienti non potranno accedere finché non ne inserisci di nuove)
    </label>
<?php endif; ?>
