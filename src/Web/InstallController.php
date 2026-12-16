<?php

declare(strict_types=1);

namespace App\Web;

use App\Config\ConfigExists;
use App\Config\InstallConfig;
use App\Db\Database;
use App\Db\Migrator;
use App\Http\Request;
use App\Http\Response;
use App\Install\ConfigForm;
use App\Install\RequirementsChecker;
use App\Notify\Mailer;
use App\Security\AdminAuth;
use App\Security\Csrf;
use App\Security\Role;
use App\Security\Session;
use App\Support\Uploads;
use App\View;
use Closure;
use InvalidArgumentException;
use PDOException;
use Throwable;

/**
 * Procedura guidata d'installazione in 7 passi. Funziona senza database e senza config: lo stato vive in
 * sessione (password del database comprese, fino alla fine) e data/config.php si scrive solo all'ultimo passo,
 * insieme agli account. Quando l'app è installata ogni indirizzo /install risponde 404.
 */
final class InstallController
{
    private const KEY = 'install';
    private const FLASH = 'install';
    private const LAST = 7;
    private const TITLES = [
        1 => 'Requisiti del server', 2 => 'Database', 3 => 'Account', 4 => 'Salone',
        5 => 'Email', 6 => 'Accesso con Google', 7 => 'Riepilogo e cron',
    ];
    private const TEMPLATES = [
        1 => 'requirements', 2 => 'database', 3 => 'accounts', 4 => 'salon', 5 => 'email', 6 => 'google', 7 => 'summary',
    ];
    private const TEST_SUBJECT = 'Email di prova';
    /** Attesa massima del lock dell'ultimo passo: un doppio invio aspetta che il primo finisca (pochi istanti). */
    public const LOCK_WAIT_SECONDS = 5;
    private const IN_PROGRESS = "Installazione già in corso o completata in un'altra scheda: attendi qualche secondo e ricarica la pagina.";
    private const ALREADY_INSTALLED = "L'installazione è già stata completata (esiste data/config.php): accedi all'area riservata.";

    /**
     * @param Closure(array<string,mixed>):Mailer $mailerFactory mailer costruito dai valori SMTP del form
     * @param Closure(Database):AdminAuth $adminAuthFactory per creare gli account sul database appena configurato
     */
    public function __construct(
        private readonly InstallConfig $config,
        private readonly RequirementsChecker $requirements,
        private readonly Closure $mailerFactory,
        private readonly Closure $adminAuthFactory,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly View $view,
        private readonly string $root,
        private readonly string $dataDir,
        private readonly Uploads $uploads,
        private readonly string $basePath,
        private readonly int $lockWait = self::LOCK_WAIT_SECONDS,
    ) {
    }

    /** Risposta usata da /install/rewrite-check: se arriva, la riscrittura degli indirizzi funziona. */
    public function rewriteCheck(Request $r): Response
    {
        if ($this->config->isInstalled()) {
            return self::notFound();
        }

        return new Response(200, 'ok', ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    /** Anteprima del logo caricato al passo 4: prima dell'installazione /media non è raggiungibile. */
    public function logo(Request $r): Response
    {
        if ($this->config->isInstalled()) {
            return self::notFound();
        }
        $logo = $this->state()['logo'] ?? null;
        if (!is_string($logo) || $logo === '') {
            return self::notFound();
        }

        $res = (new MediaController($this->dataDir . '/uploads'))->serve($r->withParams(['name' => $logo]));

        // file della sessione in corso, sostituibile al passo 4: niente cache, né del browser né condivise
        return new Response($res->status, $res->body, array_merge($res->headers, ['Cache-Control' => 'no-store']));
    }

    public function page(Request $r): Response
    {
        if ($this->config->isInstalled()) {
            return self::notFound();
        }
        $state = $this->state();
        $wanted = filter_var($r->query['passo'] ?? null, FILTER_VALIDATE_INT);
        if (is_int($wanted) && $wanted >= 1 && $wanted <= $state['reached']) {
            $state['current'] = $wanted;
            $this->save($state);
        }

        return $this->render($r, $state, $state['current'], ['flash' => $this->session->flash(self::FLASH)]);
    }

    public function submit(Request $r): Response
    {
        if ($this->config->isInstalled()) {
            return self::notFound();
        }
        if (!$this->csrf->check(is_string($r->body['_csrf'] ?? null) ? $r->body['_csrf'] : null)) {
            return Response::html('Sessione scaduta. Ricarica la pagina e riprova.', 403);
        }
        $state = $this->state();
        $step = filter_var($r->body['step'] ?? null, FILTER_VALIDATE_INT);
        if (!is_int($step) || $step < 1 || $step > $state['reached']) {
            return Response::html('Richiesta non valida', 400);
        }
        $state['current'] = $step;

        $result = match ($step) {
            1 => $this->requirementsStep($state),
            2 => $this->databaseStep($r, $state),
            3 => $this->accountsStep($r, $state),
            4 => $this->salonStep($r, $state),
            5 => $this->emailStep($r, $state),
            6 => $this->googleStep($r, $state),
            7 => $this->complete($state),
        };
        if ($result instanceof Response) {
            return $result;
        }
        if ($result !== null) {
            $this->save($state);

            return $this->render($r, $state, $step, $result, 422);
        }
        $state['current'] = $step + 1;
        $state['reached'] = max($state['reached'], $step + 1);
        $this->save($state);

        return Response::redirect($this->basePath . '/install');
    }

    // ---------- passi ----------

    /** @param array<string,mixed> $state @return array<string,mixed>|null */
    private function requirementsStep(array &$state): ?array
    {
        return RequirementsChecker::allOk($this->requirements->check()) ? null : ['errors' => []];
    }

    /** @param array<string,mixed> $state @return array<string,mixed>|null */
    private function databaseStep(Request $r, array &$state): ?array
    {
        $old = [
            'db_host' => self::field($r, 'db_host'),
            'db_name' => self::field($r, 'db_name'),
            'db_user' => self::field($r, 'db_user'),
        ];
        $pass = is_string($r->body['db_pass'] ?? null) ? $r->body['db_pass'] : '';
        $errors = [];
        if (preg_match('/^[A-Za-z0-9._-]{1,190}(:\d{1,5})?$/', $old['db_host']) !== 1) {
            $errors['db_host'] = 'Indirizzo del server non valido (esempio: localhost).';
        }
        if (preg_match('/^[A-Za-z0-9_$-]{1,64}$/', $old['db_name']) !== 1) {
            $errors['db_name'] = 'Nome del database non valido.';
        }
        if ($old['db_user'] === '' || mb_strlen($old['db_user']) > 190) {
            $errors['db_user'] = "Inserisci l'utente del database.";
        }
        if ($errors !== []) {
            return ['errors' => $errors, 'old' => $old];
        }

        [$host, $port] = str_contains($old['db_host'], ':') ? explode(':', $old['db_host'], 2) : [$old['db_host'], ''];
        $dsn = 'mysql:host=' . $host . ($port !== '' ? ';port=' . $port : '') . ';dbname=' . $old['db_name'] . ';charset=utf8mb4';
        try {
            $db = Database::connect($dsn, $old['db_user'], $pass);
        } catch (PDOException $e) {
            // Unica eccezione alla regola di non mostrare i messaggi tecnici: serve all'installatore, prima dell'installazione.
            return ['errors' => ['db' => 'Connessione al database non riuscita: ' . $e->getMessage()], 'old' => $old];
        }
        try {
            (new Migrator($db, $this->root . '/migrations'))->migrate();
        } catch (Throwable $e) {
            return ['errors' => ['db' => 'Creazione delle tabelle non riuscita: ' . $e->getMessage()], 'old' => $old];
        }
        $state['db'] = ['dsn' => $dsn, 'user' => $old['db_user'], 'pass' => $pass, 'host' => $old['db_host'], 'name' => $old['db_name']];
        // Da qui la sessione custodisce le credenziali del database: nuovo identificativo, contro la fissazione.
        $this->session->regenerate();

        return null;
    }

    /** @param array<string,mixed> $state @return array<string,mixed>|null */
    private function accountsStep(Request $r, array &$state): ?array
    {
        $old = [
            'installer_email' => mb_strtolower(self::field($r, 'installer_email')),
            'owner_email' => mb_strtolower(self::field($r, 'owner_email')),
        ];
        $passwords = [];
        $errors = [];
        foreach (['installer', 'owner'] as $who) {
            if (filter_var($old[$who . '_email'], FILTER_VALIDATE_EMAIL) === false || mb_strlen($old[$who . '_email']) > 190) {
                $errors[$who . '_email'] = 'Email non valida.';
            }
            $passwords[$who] = is_string($r->body[$who . '_password'] ?? null) ? $r->body[$who . '_password'] : '';
            if (mb_strlen($passwords[$who]) < AdminAuth::MIN_PASSWORD) {
                $errors[$who . '_password'] = 'La password deve avere almeno ' . AdminAuth::MIN_PASSWORD . ' caratteri.';
            }
        }
        if (!isset($errors['owner_email']) && $old['owner_email'] === $old['installer_email']) {
            $errors['owner_email'] = "L'email del titolare deve essere diversa da quella dell'installatore.";
        }
        if ($errors !== []) {
            return ['errors' => $errors, 'old' => $old];
        }
        // In sessione solo gli hash: la password in chiaro non resta salvata sul server fino al passo 7.
        $state['accounts'] = $old + [
            'installer_password_hash' => password_hash($passwords['installer'], PASSWORD_DEFAULT),
            'owner_password_hash' => password_hash($passwords['owner'], PASSWORD_DEFAULT),
        ];

        return null;
    }

    /** @param array<string,mixed> $state @return array<string,mixed>|null */
    private function salonStep(Request $r, array &$state): ?array
    {
        $form = ConfigForm::salon($r->body);
        $errors = $form['errors'];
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
            return ['errors' => $errors, 'old' => $form['old']];
        }
        $state['salon'] = $form['config'];
        if ($logo !== null) {
            $state['logo'] = $logo;
        }

        return null;
    }

    /** @param array<string,mixed> $state @return array<string,mixed>|Response|null */
    private function emailStep(Request $r, array &$state): array|Response|null
    {
        $form = ConfigForm::smtp($r->body, (string) ($state['smtp']['pass'] ?? ''));
        if ($form['errors'] !== []) {
            return ['errors' => $form['errors'], 'old' => $form['old']];
        }
        $state['smtp'] = $form['config']['smtp'];
        if (($r->body['action'] ?? '') !== 'test') {
            return null;
        }

        $to = (string) $state['accounts']['installer_email'];
        try {
            ($this->mailerFactory)($state['smtp'])->send(
                $to,
                '',
                self::TEST_SUBJECT,
                $this->view->render('install/test-email', ['html' => true]),
                $this->view->render('install/test-email', ['html' => false]),
                [],
            );
            $this->session->flash(self::FLASH, 'Email di prova inviata a ' . $to . '.');
        } catch (Throwable $e) {
            $this->session->flash(self::FLASH, 'Invio non riuscito: ' . $e->getMessage());
        }
        $this->save($state);

        return Response::redirect($this->basePath . '/install');
    }

    /** @param array<string,mixed> $state @return array<string,mixed>|null */
    private function googleStep(Request $r, array &$state): ?array
    {
        $form = ConfigForm::google($r->body, (string) ($state['google']['client_secret'] ?? ''));
        if ($form['errors'] !== []) {
            return ['errors' => $form['errors'], 'old' => $form['old']];
        }
        $state['google'] = $form['config']['google'];

        return null;
    }

    /**
     * Ultimo passo: crea i due account e scrive data/config.php nella stessa transazione, così un errore di
     * scrittura non lascia account orfani che bloccherebbero un nuovo tentativo.
     * @param array<string,mixed> $state
     * @return array<string,mixed>|Response
     */
    private function complete(array $state): array|Response
    {
        try {
            $db = Database::connect((string) $state['db']['dsn'], (string) $state['db']['user'], (string) $state['db']['pass']);
        } catch (PDOException $e) {
            return ['errors' => ['complete' => 'Connessione al database non riuscita: ' . $e->getMessage()]];
        }
        // Due invii insieme (doppio clic, due schede) vanno in fila: il secondo trova la config già scritta.
        $lock = self::lockName($this->dataDir);
        try {
            $locked = (int) $db->value('SELECT GET_LOCK(?, ?)', [$lock, $this->lockWait]) === 1;
        } catch (Throwable $e) {
            error_log('Installazione: lock non ottenuto: ' . $e->getMessage());
            $locked = false;
        }
        if (!$locked) {
            return ['errors' => ['complete' => self::IN_PROGRESS]];
        }
        try {
            return $this->completeLocked($state, $db);
        } finally {
            try {
                $db->value('SELECT RELEASE_LOCK(?)', [$lock]);
            } catch (Throwable $e) {
                error_log('Installazione: rilascio del lock non riuscito: ' . $e->getMessage());
            }
        }
    }

    /** Nome del lock dell'ultimo passo, legato alla cartella dati del sito (più siti possono usare lo stesso MySQL). */
    public static function lockName(string $dataDir): string
    {
        return 'install:' . sha1(realpath($dataDir) ?: $dataDir); // 8 + 40 caratteri, entro i 64 di MySQL 5.7
    }

    /**
     * Stessa regola di App, index.php e cron: installato vuol dire una config con db.dsn. Un file che non si riesce
     * a leggere (errore di sintassi) vale come installato: meglio non sovrascriverlo.
     */
    private static function configInstalled(string $path): bool
    {
        try {
            return InstallConfig::load($path)->isInstalled();
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * @param array<string,mixed> $state
     * @return array<string,mixed>|Response
     */
    private function completeLocked(array $state, Database $db): array|Response
    {
        $configPath = $this->dataDir . '/config.php';
        if (self::configInstalled($configPath)) {
            return ['errors' => ['complete' => self::ALREADY_INSTALLED]];
        }
        // Una config che non vale come installazione (vuota perché un'installazione si è interrotta dopo aver
        // riservato il nome, non un array, senza database) si sostituisce: i suoi valori sono già in $this->config.
        if (file_exists($configPath) && !@unlink($configPath)) {
            return ['errors' => ['complete' => 'Il file data/config.php non è valido e non si riesce a sostituire: eliminalo dal file manager o via FTP e riprova.']];
        }

        $config = array_replace_recursive($this->config->all(), $state['salon'], [
            'db' => ['dsn' => $state['db']['dsn'], 'user' => $state['db']['user'], 'pass' => $state['db']['pass']],
            'app' => ['env' => 'prod', 'secret' => bin2hex(random_bytes(32))],
            'branding' => ['logo' => (string) ($state['logo'] ?? '')],
            'smtp' => $state['smtp'],
            'google' => $state['google'],
        ]);
        $auth = ($this->adminAuthFactory)($db);
        $accounts = $state['accounts'];
        try {
            // Conteggio, account e config nella stessa transazione; la config si scrive solo se non esiste ancora
            // (scrittura esclusiva): di due installazioni finite insieme, la seconda annulla i suoi account.
            $created = $db->transaction(function () use ($db, $auth, $accounts, $config, $configPath): bool {
                if ((int) $db->value('SELECT COUNT(*) FROM admin_users') > 0) {
                    return false;
                }
                $auth->createUserWithHash((string) $accounts['installer_email'], (string) $accounts['installer_password_hash'], Role::Installer);
                $auth->createUserWithHash((string) $accounts['owner_email'], (string) $accounts['owner_password_hash'], Role::Owner);
                InstallConfig::writeNew($configPath, $config);

                return true;
            });
        } catch (ConfigExists) {
            return ['errors' => ['complete' => self::ALREADY_INSTALLED]];
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') { // email già presente: un'altra richiesta ha appena creato gli account
                return ['errors' => ['complete' => self::IN_PROGRESS]];
            }
            error_log('Installazione: ' . $e->getMessage());

            return ['errors' => ['complete' => 'Installazione non completata: controlla che la cartella data/ sia scrivibile e riprova.']];
        } catch (Throwable $e) {
            error_log('Installazione: ' . $e->getMessage());

            return ['errors' => ['complete' => 'Installazione non completata: controlla che la cartella data/ sia scrivibile e riprova.']];
        }
        if (!$created) {
            return ['errors' => ['complete' => "Nel database ci sono già account dell'area riservata: usa un database vuoto (torna al passo 2) oppure accedi con gli account esistenti."]];
        }

        $this->session->remove(self::KEY);
        $this->session->regenerate();
        $this->session->flash('notice', "Installazione completata. Accedi con l'account dell'installatore.");

        return Response::redirect($this->basePath . '/admin/login');
    }

    // ---------- pagina ----------

    /**
     * @param array<string,mixed> $state
     * @param array<string,mixed> $extra errori, valori del form e messaggio flash
     */
    private function render(Request $r, array $state, int $step, array $extra = [], int $status = 200): Response
    {
        $csrf = $this->csrf->token();
        $data = $extra + ['errors' => [], 'old' => null, 'flash' => null];
        $data += match ($step) {
            1 => ['checks' => $this->requirements->check()],
            2 => ['values' => $data['old'] ?? [
                'db_host' => (string) ($state['db']['host'] ?? 'localhost'),
                'db_name' => (string) ($state['db']['name'] ?? ''),
                'db_user' => (string) ($state['db']['user'] ?? ''),
            ]],
            3 => ['values' => $data['old'] ?? [
                'installer_email' => (string) ($state['accounts']['installer_email'] ?? ''),
                'owner_email' => (string) ($state['accounts']['owner_email'] ?? ''),
            ]],
            4, 5, 6 => ['values' => ($data['old'] ?? []) + $this->formValues($r, $state)],
            7 => ['summary' => $this->summary($state)],
        };
        $data['hasSmtpPass'] = (string) ($state['smtp']['pass'] ?? '') !== '';
        $data['hasGoogleSecret'] = (string) ($state['google']['client_secret'] ?? '') !== '';
        $data['logoUrl'] = (string) ($state['logo'] ?? '') !== '' ? $this->basePath . '/install/logo?v=' . rawurlencode((string) $state['logo']) : '';

        $body = $this->view->render('install/wizard', [
            'step' => $step,
            'last' => self::LAST,
            'reached' => (int) $state['reached'],
            'titles' => self::TITLES,
            'stepContent' => $this->view->render('install/' . self::TEMPLATES[$step], $data + [
                'csrf' => $csrf,
                'step' => $step,
                'title' => self::TITLES[$step],
            ]),
        ]);

        return Response::html($this->view->render('layout/admin', [
            'title' => 'Installazione – ' . self::TITLES[$step],
            'content' => $body,
            'csrf' => $csrf,
        ]), $status);
    }

    /** @param array<string,mixed> $state @return array<string,string> */
    private function formValues(Request $r, array $state): array
    {
        $values = ConfigForm::formValues(array_replace_recursive(
            $state['salon'] ?? [],
            isset($state['smtp']) ? ['smtp' => $state['smtp']] : [],
            isset($state['google']) ? ['google' => $state['google']] : [],
        ));
        if ($values['base_url'] === '') {
            $values['base_url'] = $this->guessBaseUrl($r);
        }
        if ($values['smtp_from_name'] === '') {
            $values['smtp_from_name'] = (string) ($state['salon']['branding']['salon_name'] ?? '');
        }
        return $values;
    }

    /** @param array<string,mixed> $state @return array<string,string> */
    private function summary(array $state): array
    {
        return [
            'db' => (string) ($state['db']['name'] ?? '') . ' su ' . (string) ($state['db']['host'] ?? ''),
            'installer' => (string) ($state['accounts']['installer_email'] ?? ''),
            'owner' => (string) ($state['accounts']['owner_email'] ?? ''),
            'salon' => (string) ($state['salon']['branding']['salon_name'] ?? ''),
            'base_url' => (string) ($state['salon']['app']['base_url'] ?? ''),
            'timezone' => (string) ($state['salon']['app']['timezone'] ?? ''),
            'smtp' => (string) ($state['smtp']['host'] ?? '') . ':' . (string) ($state['smtp']['port'] ?? '')
                . ' – mittente ' . (string) ($state['smtp']['from_email'] ?? ''),
            'google' => (string) ($state['google']['client_id'] ?? ''),
            'cron' => 'php ' . (realpath($this->root) ?: $this->root) . '/bin/cron.php',
        ];
    }

    /** Indirizzo proposto al passo 4: schema e host della richiesta più la sottocartella dell'installazione. */
    private function guessBaseUrl(Request $r): string
    {
        $host = (string) ($r->headers['host'] ?? '');
        if (preg_match('/^[A-Za-z0-9.-]+(:\d{1,5})?$/', $host) !== 1) {
            return '';
        }
        $https = strtolower((string) ($r->headers['x-forwarded-proto'] ?? '')) === 'https'
            || !in_array(strtolower((string) ($_SERVER['HTTPS'] ?? '')), ['', 'off'], true);

        return ($https ? 'https' : 'http') . '://' . $host . $this->basePath;
    }

    // ---------- stato ----------

    /** @return array<string,mixed> */
    private function state(): array
    {
        $s = $this->session->get(self::KEY);
        if (!is_array($s) || !is_int($s['reached'] ?? null) || !is_int($s['current'] ?? null)) {
            return ['reached' => 1, 'current' => 1];
        }

        return $s;
    }

    /** @param array<string,mixed> $state */
    private function save(array $state): void
    {
        $this->session->set(self::KEY, $state);
    }

    private static function field(Request $r, string $key): string
    {
        return trim($r->string($key));
    }

    private static function notFound(): Response
    {
        return Response::html('Pagina non trovata', 404);
    }
}
