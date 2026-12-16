<?php

declare(strict_types=1);

namespace App\Security;

use App\Clock;
use App\Config\InstallConfig;
use App\Db\Database;
use App\Notify\Mailer;
use App\Support\Branding;
use App\View;
use InvalidArgumentException;

final class AdminAuth
{
    public const MIN_PASSWORD = 10;
    /** Errori in 15 minuti per la stessa email dallo stesso indirizzo IP, poi quell'indirizzo è bloccato. */
    private const MAX_FAILURES = 5;
    /** Errori in 15 minuti per la stessa email da tutti gli indirizzi insieme, poi è bloccata per tutti. */
    private const MAX_FAILURES_PER_EMAIL = 50;
    private const WINDOW_MINUTES = 15;
    private const RESET_MINUTES = 60;
    private const SESSION_KEY = 'admin_user_id';
    /** Impronta della password con cui si è fatto l'accesso: se la password cambia, la sessione non vale più. */
    private const SESSION_PASSWORD = 'admin_password_mark';
    /** Lunghezza della colonna email di admin_users e login_attempts. */
    private const MAX_EMAIL_LENGTH = 190;
    /** Hash fittizio verificato quando l'utenza non esiste, per non rivelare con i tempi quali email esistono. */
    private const DUMMY_HASH = '$2y$10$8vqihNq//ha5to.9V7xeh.kxbtuqpHQExSVGmCvo0cgV6U6ywK3oy';

    /**
     * Attesa massima predefinita del lock per email (GET_LOCK): chi non lo ottiene in tempo è trattato come bloccato.
     * Breve, perché sugli hosting condivisi i processi PHP sono pochi e uno fermo ad aspettare ne toglie uno al sito.
     */
    public const LOCK_WAIT_SECONDS = 2;

    public function __construct(
        private readonly Database $db,
        private readonly Session $session,
        private readonly Mailer $mailer,
        private readonly View $view,
        private readonly InstallConfig $config,
        private readonly Clock $clock,
        /** Attesa massima del lock per email (test: 0); vedi LOCK_WAIT_SECONDS. */
        private readonly int $lockSeconds = self::LOCK_WAIT_SECONDS,
    ) {
    }

    /**
     * Blocco (R23): 5 errori in 15 minuti per la coppia email + indirizzo IP bloccano quell'indirizzo; 50 errori in
     * 15 minuti per l'email, da qualunque indirizzo, la bloccano per tutti. Così un solo attaccante non tiene fuori il
     * titolare, ma un attacco distribuito resta limitato.
     *
     * Registrazione e conteggio avvengono con un lock MySQL per email (GET_LOCK, rilasciato nel finally): richieste
     * parallele per la stessa email entrano una alla volta, e ognuna conta la riga già scritta (autocommit) dalle
     * precedenti, quindi nessuna supera i limiti. Il tentativo è registrato prima di verificare la password; se va
     * oltre un limite la riga viene tolta (un tentativo bloccato non allunga il blocco). Chi non ottiene il lock entro
     * $lockSeconds è trattato come bloccato. Un accesso riuscito toglie gli errori del proprio indirizzo.
     * @throws TooManyAttempts oltre i limiti, anche con la password giusta
     */
    public function attempt(string $email, string $password, string $ip): ?AdminUser
    {
        $email = mb_check_encoding($email, 'UTF-8') ? self::normalize($email) : '';
        if ($email === '' || mb_strlen($email) > self::MAX_EMAIL_LENGTH) {
            // Email vuota, non UTF-8 valida o più lunga della colonna: nessuna utenza corrisponde. Tentativo fallito,
            // senza interrogare il database (che rifiuterebbe o altererebbe la stringa).
            password_verify($password, self::DUMMY_HASH);
            return null;
        }
        $ip = self::ipKey($ip);
        $this->recordAttempt($email, $ip);

        $row = $this->db->one('SELECT id, email, password_hash, role FROM admin_users WHERE email = ?', [$email]);
        // Verifica sempre un hash, per non rivelare con i tempi quali email esistono.
        $hash = $row['password_hash'] ?? self::DUMMY_HASH;
        $ok = password_verify($password, (string) $hash) && $row !== null;

        if (!$ok) {
            return null; // la riga del tentativo resta: è un errore
        }

        $this->db->exec('DELETE FROM login_attempts WHERE email = ? AND ip = ?', [$email, $ip]);
        $this->session->regenerate();
        $this->session->remove(Csrf::SESSION_KEY); // nuovo token CSRF per la sessione autenticata
        $this->session->set(self::SESSION_KEY, (int) $row['id']);
        $this->session->set(self::SESSION_PASSWORD, self::passwordMark((string) $row['password_hash']));

        return new AdminUser((int) $row['id'], (string) $row['email'], Role::from((string) $row['role']));
    }

    /** Toglie i tentativi più vecchi della finestra di blocco (pseudo-cron); restituisce quante righe ha tolto. */
    public function purgeAttempts(\DateTimeImmutable $now): int
    {
        return $this->db->exec(
            'DELETE FROM login_attempts WHERE attempted_at <= ?',
            [self::fmt($now->modify('-' . self::WINDOW_MINUTES . ' minutes'))]
        );
    }

    /** @throws TooManyAttempts lock non ottenuto o limiti superati (la riga appena scritta viene tolta) */
    private function recordAttempt(string $email, string $ip): void
    {
        $lock = 'login:' . sha1($email);
        if ((int) $this->db->value('SELECT GET_LOCK(?, ?)', [$lock, $this->lockSeconds]) !== 1) {
            throw new TooManyAttempts('Troppi tentativi di accesso.');
        }
        try {
            $now = $this->clock->now();
            $attemptId = $this->db->insert('login_attempts', ['email' => $email, 'ip' => $ip, 'attempted_at' => self::fmt($now)]);
            $counts = $this->db->one(
                'SELECT COUNT(*) AS email_total, COALESCE(SUM(ip = ?), 0) AS from_ip
                 FROM login_attempts WHERE email = ? AND attempted_at > ?',
                [$ip, $email, self::fmt($now->modify('-' . self::WINDOW_MINUTES . ' minutes'))]
            );
            if ((int) $counts['from_ip'] > self::MAX_FAILURES || (int) $counts['email_total'] > self::MAX_FAILURES_PER_EMAIL) {
                $this->db->exec('DELETE FROM login_attempts WHERE id = ?', [$attemptId]);
                throw new TooManyAttempts('Troppi tentativi di accesso.');
            }
        } finally {
            try {
                $this->db->value('SELECT RELEASE_LOCK(?)', [$lock]);
            } catch (\Throwable $e) {
                // Non deve coprire l'esito (o l'eccezione) del tentativo; MySQL rilascia comunque il lock quando la
                // connessione si chiude, a fine richiesta.
                error_log('Login: rilascio del lock non riuscito: ' . get_class($e) . ': ' . $e->getMessage());
            }
        }
    }

    /**
     * Chiave dell'indirizzo per i tentativi: un IPv4 (anche mappato in IPv6) resta com'è; un IPv6 diventa la sua rete
     * /64, che di solito è assegnata intera a un solo cliente (cambiare indirizzo dentro la /64 non aggira il blocco).
     */
    public static function ipKey(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return $ip;
        }
        $bin = (string) inet_pton($ip);
        if (str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff")) {
            return $ip;
        }

        return inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8)) . '/64';
    }

    public function current(): ?AdminUser
    {
        $id = $this->session->get(self::SESSION_KEY);
        if (!is_int($id)) {
            return null;
        }
        $row = $this->db->one('SELECT id, email, role, password_hash FROM admin_users WHERE id = ?', [$id]);
        $mark = $this->session->get(self::SESSION_PASSWORD);
        if ($row === null || !is_string($mark) || !hash_equals(self::passwordMark((string) $row['password_hash']), $mark)) {
            // Utenza cancellata o password cambiata (reset) dopo l'accesso: si esce.
            $this->session->remove(self::SESSION_KEY);
            $this->session->remove(self::SESSION_PASSWORD);
            return null;
        }

        return new AdminUser((int) $row['id'], (string) $row['email'], Role::from((string) $row['role']));
    }

    public function logout(): void
    {
        $this->session->remove(self::SESSION_KEY);
        $this->session->remove(self::SESSION_PASSWORD);
        $this->session->regenerate();
    }

    public function createUser(string $email, string $password, Role $r): int
    {
        self::assertPassword($password);

        return $this->db->insert('admin_users', [
            'email' => self::normalize($email),
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'role' => $r->value,
        ]);
    }

    /**
     * Account con una password già trasformata in hash (procedura guidata: dal passo 3 la sessione tiene solo
     * l'hash, mai la password).
     * @throws InvalidArgumentException se il valore non è un hash di password_hash()
     */
    public function createUserWithHash(string $email, string $passwordHash, Role $r): int
    {
        if (password_get_info($passwordHash)['algo'] === null) {
            throw new InvalidArgumentException('Hash della password non valido.');
        }

        return $this->db->insert('admin_users', [
            'email' => self::normalize($email),
            'password_hash' => $passwordHash,
            'role' => $r->value,
        ]);
    }

    /**
     * Email sconosciuta: nessun errore e nessuna email (non riveliamo quali account esistono). Finché il link già
     * inviato è valido (60 minuti) una nuova richiesta non manda nulla e non lo annulla: così nessuno può invalidare
     * di continuo i link del titolare. L'UPDATE condizionale vale anche per richieste parallele.
     * Va chiamato dopo l'invio della risposta (AdminAuthController lo accoda), così i tempi sono uguali in ogni caso.
     */
    public function startReset(string $email): void
    {
        $email = mb_check_encoding($email, 'UTF-8') ? self::normalize($email) : '';
        if ($email === '' || mb_strlen($email) > self::MAX_EMAIL_LENGTH) {
            return;
        }
        $row = $this->db->one('SELECT id, email FROM admin_users WHERE email = ?', [$email]);
        if ($row === null) {
            return;
        }
        $token = bin2hex(random_bytes(32));
        $now = $this->clock->now();
        // Il link è valido fino a reset_expires_at compreso (vedi completeReset): uno nuovo solo dopo.
        $claimed = $this->db->exec(
            'UPDATE admin_users SET reset_token_hash = ?, reset_expires_at = ?
             WHERE id = ? AND (reset_expires_at IS NULL OR reset_expires_at < ?)',
            [hash('sha256', $token), self::fmt($now->modify('+' . self::RESET_MINUTES . ' minutes')), (int) $row['id'], self::fmt($now)]
        );
        if ($claimed !== 1) {
            return;
        }

        $branding = new Branding($this->config);
        $data = [
            'salonName' => $branding->salonName(),
            'color' => $branding->primaryColor(),
            'resetUrl' => rtrim((string) $this->config->get('app.base_url', ''), '/') . '/admin/reset?token=' . $token,
        ];
        $subject = 'Reimposta la password';
        $body = $this->view->render('email/password-reset', $data);
        $logo = $branding->emailLogo();
        $html = $this->view->render('email/layout', $data + ['title' => $subject, 'body' => $body, 'logoCid' => $logo['cid'] ?? null]);
        $text = 'Per scegliere una nuova password apri questo link (valido 1 ora): ' . $data['resetUrl'] . "\n";

        $this->mailer->send((string) $row['email'], '', $subject, $html, $text, $logo === null ? [] : [$logo]);
    }

    /**
     * La nuova password chiude le sessioni aperte con quella vecchia (vedi current()) e azzera i tentativi falliti.
     * @throws InvalidArgumentException password troppo corta (il token resta utilizzabile)
     */
    public function completeReset(string $token, string $newPassword): bool
    {
        if (preg_match('/^[0-9a-f]{64}$/', $token) !== 1) {
            return false;
        }
        self::assertPassword($newPassword);
        $tokenHash = hash('sha256', $token);
        $now = self::fmt($this->clock->now());

        $email = $this->db->value('SELECT email FROM admin_users WHERE reset_token_hash = ? AND reset_expires_at >= ?', [$tokenHash, $now]);
        if (!is_string($email)) {
            return false;
        }
        $changed = $this->db->exec(
            'UPDATE admin_users SET password_hash = ?, reset_token_hash = NULL, reset_expires_at = NULL
             WHERE reset_token_hash = ? AND reset_expires_at >= ?',
            [password_hash($newPassword, PASSWORD_DEFAULT), $tokenHash, $now]
        );
        if ($changed !== 1) {
            return false;
        }
        $this->db->exec('DELETE FROM login_attempts WHERE email = ?', [$email]);

        return true;
    }

    /** True se il token esiste ed è ancora valido (per mostrare il form). */
    public function resetTokenValid(string $token): bool
    {
        if (preg_match('/^[0-9a-f]{64}$/', $token) !== 1) {
            return false;
        }

        return $this->db->value(
            'SELECT COUNT(*) FROM admin_users WHERE reset_token_hash = ? AND reset_expires_at >= ?',
            [hash('sha256', $token), self::fmt($this->clock->now())]
        ) > 0;
    }

    /** Impronta dell'hash della password (non l'hash stesso) da tenere in sessione. */
    private static function passwordMark(string $passwordHash): string
    {
        return substr(hash('sha256', 'admin-session|' . $passwordHash), 0, 32);
    }

    private static function assertPassword(string $password): void
    {
        if (mb_strlen($password) < self::MIN_PASSWORD) {
            throw new InvalidArgumentException('La password deve avere almeno ' . self::MIN_PASSWORD . ' caratteri.');
        }
    }

    private static function normalize(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    private static function fmt(\DateTimeImmutable $d): string
    {
        return $d->format('Y-m-d H:i:s');
    }
}
