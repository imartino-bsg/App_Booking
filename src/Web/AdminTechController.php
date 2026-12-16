<?php

declare(strict_types=1);

namespace App\Web;

use App\Config\InstallConfig;
use App\Db\Database;
use App\Db\Migrator;
use App\Http\Request;
use App\Http\Response;
use App\Install\ConfigForm;
use App\Notify\Mailer;
use App\Notify\MailerConfigError;
use App\Security\AdminAuth;
use App\Security\Csrf;
use App\Security\Session;
use App\Support\Branding;
use App\Support\Uploads;
use App\View;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Sezione tecnica, solo per l'installatore: gli stessi campi dei passi 4–6 della procedura guidata, l'email di
 * prova, le versioni installate e l'aggiornamento del database. Il salvataggio riscrive data/config.php partendo dalla config caricata,
 * così le chiavi non mostrate (database, segreto dell'app, ambiente) restano come sono.
 */
final class AdminTechController
{
    private const FLASH = 'tech';
    private const FLASH_ERROR = 'tech_error';
    private const TEST_SUBJECT = 'Email di prova';

    /**
     * @param Closure(Request):?Response $guard accesso dell'installatore (App::requireAdmin con Role::Installer)
     * @param Closure(array<string,mixed>):Mailer $mailerFactory mailer costruito dai valori SMTP del form
     * @param Closure():list<string> $pendingMigrations migrazioni in sospeso, calcolate una volta per richiesta
     *        (App::pendingMigrations, la stessa lista dell'avviso nel layout)
     */
    public function __construct(
        private readonly Closure $guard,
        private readonly AdminAuth $auth,
        private readonly Csrf $csrf,
        private readonly Session $session,
        private readonly View $view,
        private readonly Branding $branding,
        private readonly InstallConfig $config,
        private readonly Database $db,
        private readonly Closure $mailerFactory,
        private readonly string $configPath,
        private readonly Uploads $uploads,
        private readonly string $root,
        private readonly string $basePath,
        private readonly Closure $pendingMigrations,
    ) {
    }

    public function show(Request $r): Response
    {
        if ($denied = ($this->guard)($r)) {
            return $denied;
        }

        return $this->render(['flash' => $this->session->flash(self::FLASH), 'flashError' => $this->session->flash(self::FLASH_ERROR)]);
    }

    /**
     * "Aggiorna database" (U4): applica le migrazioni caricate con l'aggiornamento. Un lock MySQL legato al
     * database impedisce due esecuzioni insieme (doppio clic); le migrazioni sono rieseguibili, quindi dopo un
     * errore o un timeout si può premere di nuovo.
     */
    public function migrate(Request $r): Response
    {
        if ($denied = ($this->guard)($r)) {
            return $denied;
        }
        if (!$this->csrf->check(is_string($r->body['_csrf'] ?? null) ? $r->body['_csrf'] : null)) {
            return Response::html('Sessione scaduta. Riprova.', 403);
        }
        $lock = null;
        try {
            $lock = self::migrateLockName((string) $this->db->value('SELECT DATABASE()'));
            if ((int) $this->db->value('SELECT GET_LOCK(?, 0)', [$lock]) !== 1) {
                $lock = null; // non è nostro: non va rilasciato
                $this->session->flash(self::FLASH_ERROR, 'Aggiornamento già in corso: attendi qualche minuto e ricarica la pagina.');

                return Response::redirect($this->basePath . '/admin/tecnico');
            }
            if (function_exists('set_time_limit')) {
                @set_time_limit(300);
            }
            $applied = (new Migrator($this->db, $this->root . '/migrations'))->migrate();
            $this->session->flash(self::FLASH, $applied === []
                ? 'Il database era già aggiornato.'
                : 'Database aggiornato: ' . implode(', ', $applied) . '.');
        } catch (Throwable $e) {
            error_log('Aggiorna database: ' . $e->getMessage());
            $this->session->flash(self::FLASH_ERROR, 'Aggiornamento non riuscito: i dettagli sono nel registro degli errori di PHP. '
                . 'Le migrazioni rimaste in sospeso sono elencate qui sotto; puoi riprovare.');
        } finally {
            if ($lock !== null) {
                try {
                    $this->db->value('SELECT RELEASE_LOCK(?)', [$lock]);
                } catch (Throwable $e) {
                    error_log('Aggiorna database: rilascio del lock non riuscito: ' . $e->getMessage());
                }
            }
        }

        return Response::redirect($this->basePath . '/admin/tecnico');
    }

    /** Nome del lock di "Aggiorna database": il nome del database entra come hash, MySQL 5.7 accetta al massimo 64 caratteri. */
    public static function migrateLockName(string $database): string
    {
        return 'migrate:' . sha1($database); // 8 + 40 caratteri
    }

    public function save(Request $r): Response
    {
        if ($denied = ($this->guard)($r)) {
            return $denied;
        }
        if (!$this->csrf->check(is_string($r->body['_csrf'] ?? null) ? $r->body['_csrf'] : null)) {
            return Response::html('Sessione scaduta. Riprova.', 403);
        }

        $salon = ConfigForm::salon($r->body);
        $smtp = ConfigForm::smtp($r->body, (string) $this->config->get('smtp.pass', ''));
        $google = ConfigForm::google($r->body, (string) $this->config->get('google.client_secret', ''));
        $old = $salon['old'] + $smtp['old'] + $google['old'];

        if ($r->string('action') === 'test') {
            if ($smtp['errors'] !== []) {
                return $this->render(['errors' => $smtp['errors'], 'old' => $old], 422);
            }

            [$sent, $message] = $this->sendTest($smtp['config']['smtp']);

            return $this->render(['old' => $old] + ($sent ? ['flash' => $message] : ['flashError' => $message]));
        }

        $errors = $salon['errors'] + $smtp['errors'] + $google['errors'];
        $logo = null;
        $upload = $r->files['logo'] ?? null;
        if ($errors === [] && is_array($upload) && (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            try {
                $logo = $this->uploads->store($upload);
            } catch (InvalidArgumentException $e) {
                $errors['logo'] = $e->getMessage();
            }
        }
        if ($errors !== []) {
            return $this->render(['errors' => $errors, 'old' => $old], 422);
        }

        $changes = array_replace_recursive($salon['config'], $smtp['config'], $google['config']);
        if ($logo !== null) {
            $changes['branding']['logo'] = $logo;
        }
        try {
            InstallConfig::write($this->configPath, array_replace_recursive($this->config->all(), $changes));
        } catch (Throwable $e) {
            error_log('Sezione tecnica: ' . $e->getMessage());

            return $this->render([
                'old' => $old,
                'errors' => ['save' => 'Impossibile salvare la configurazione: controlla che la cartella data/ sia scrivibile.'],
            ], 500);
        }
        $this->session->flash(self::FLASH, 'Modifiche salvate.');

        return Response::redirect($this->basePath . '/admin/tecnico');
    }

    /**
     * @param array<string,mixed> $smtp
     * @return array{0: bool, 1: string} inviata e messaggio da mostrare
     */
    private function sendTest(array $smtp): array
    {
        $to = (string) $this->auth->current()?->email;
        try {
            ($this->mailerFactory)($smtp)->send(
                $to,
                '',
                self::TEST_SUBJECT,
                $this->view->render('install/test-email', ['html' => true]),
                $this->view->render('install/test-email', ['html' => false]),
                [],
            );

            return [true, 'Email di prova inviata a ' . $to . '.'];
        } catch (MailerConfigError $e) {
            error_log('Email di prova: ' . $e->getMessage());

            return [false, 'Invio non riuscito: ' . $e->getMessage()];
        } catch (Throwable $e) {
            error_log('Email di prova: ' . $e->getMessage());

            return [false, 'Invio non riuscito: controlla server, porta, sicurezza, utente e password. I dettagli sono nel registro degli errori di PHP.'];
        }
    }

    /** @param array<string,mixed> $extra errori, valori del form e messaggio */
    private function render(array $extra, int $status = 200): Response
    {
        $csrf = $this->csrf->token();
        $values = ($extra['old'] ?? []) + ConfigForm::formValues($this->config->all());
        $version = @file_get_contents($this->root . '/VERSION');
        $content = $this->view->render('admin/tech', [
            'csrf' => $csrf,
            'flash' => $extra['flash'] ?? null,
            'flashError' => $extra['flashError'] ?? null,
            'pending' => ($this->pendingMigrations)(),
            'errors' => $extra['errors'] ?? [],
            'values' => $values,
            'logoUrl' => $this->branding->logoUrl($this->basePath) ?? '',
            'hasSmtpPass' => (string) $this->config->get('smtp.pass', '') !== '',
            'hasGoogleSecret' => (string) $this->config->get('google.client_secret', '') !== '',
            'canRemoveGoogle' => (string) $this->config->get('google.client_id', '') !== '',
            'appVersion' => is_string($version) ? trim($version) : '',
            'dbVersion' => (string) $this->db->value('SELECT version FROM schema_migrations ORDER BY version DESC LIMIT 1'),
            'cron' => 'php ' . (realpath($this->root) ?: $this->root) . '/bin/cron.php',
        ]);

        return Response::html($this->view->render('layout/admin', [
            'title' => 'Sezione tecnica',
            'content' => $content,
            'adminUser' => $this->auth->current(),
            'branding' => $this->branding,
            'csrf' => $csrf,
            'active' => 'tecnico',
        ]), $status);
    }
}
