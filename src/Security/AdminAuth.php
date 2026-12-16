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
    private const MAX_FAILURES = 5;
    private const WINDOW_MINUTES = 15;
    private const RESET_MINUTES = 60;
    /** Una nuova richiesta di reset entro questi minuti dalla precedente viene ignorata in silenzio. */
    private const RESET_COOLDOWN_MINUTES = 5;
    private const SESSION_KEY = 'admin_user_id';
    /** Impronta della password con cui si è fatto l'accesso: se la password cambia, la sessione non vale più. */
    private const SESSION_PASSWORD = 'admin_password_mark';
    /** Lunghezza della colonna email di admin_users e login_attempts. */
    private const MAX_EMAIL_LENGTH = 190;
    /** Hash fittizio verificato quando l'utenza non esiste, per non rivelare con i tempi quali email esistono. */
    private const DUMMY_HASH = '$2y$10$8vqihNq//ha5to.9V7xeh.kxbtuqpHQExSVGmCvo0cgV6U6ywK3oy';

    public function __construct(
        private readonly Database $db,
        private readonly Session $session,
        private readonly Mailer $mailer,
        private readonly View $view,
        private readonly InstallConfig $config,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Il tentativo viene registrato prima di verificare la password e poi si conta la sua posizione tra quelli degli
     * ultimi 15 minuti: due richieste parallele si vedono a vicenda, quindi oltre il quinto nessuna arriva a provare
     * la password. Un tentativo bloccato toglie la sua riga (non allunga il blocco); un accesso riuscito le toglie tutte.
     * @throws TooManyAttempts dopo 5 errori in 15 minuti per la stessa email, anche con la password giusta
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
        $now = $this->clock->now();
        $since = $now->modify('-' . self::WINDOW_MINUTES . ' minutes');

        $attemptId = $this->db->insert('login_attempts', ['email' => $email, 'ip' => $ip, 'attempted_at' => self::fmt($now)]);
        $position = (int) $this->db->value(
            'SELECT COUNT(*) FROM login_attempts WHERE email = ? AND attempted_at > ? AND id <= ?',
            [$email, self::fmt($since), $attemptId]
        );
        if ($position > self::MAX_FAILURES) {
            $this->db->exec('DELETE FROM login_attempts WHERE id = ?', [$attemptId]);
            throw new TooManyAttempts('Troppi tentativi di accesso.');
        }

        $row = $this->db->one('SELECT id, email, password_hash, role FROM admin_users WHERE email = ?', [$email]);
        // Verifica sempre un hash, per non rivelare con i tempi quali email esistono.
        $hash = $row['password_hash'] ?? self::DUMMY_HASH;
        $ok = password_verify($password, (string) $hash) && $row !== null;

        if (!$ok) {
            return null; // la riga del tentativo resta: è un errore
        }

        $this->db->exec('DELETE FROM login_attempts WHERE email = ?', [$email]);
        $this->session->regenerate();
        $this->session->remove(Csrf::SESSION_KEY); // nuovo token CSRF per la sessione autenticata
        $this->session->set(self::SESSION_KEY, (int) $row['id']);
        $this->session->set(self::SESSION_PASSWORD, self::passwordMark((string) $row['password_hash']));

        return new AdminUser((int) $row['id'], (string) $row['email'], Role::from((string) $row['role']));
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
     * Email sconosciuta: nessun errore e nessuna email (non riveliamo quali account esistono). Una richiesta entro
     * 5 minuti dalla precedente non manda nulla e lascia valido il link già inviato: la scadenza del link (richiesta
     * + 60 minuti) dice quando è stata fatta, e l'UPDATE condizionale vale anche per richieste parallele.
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
        $latestAllowed = $now->modify('+' . (self::RESET_MINUTES - self::RESET_COOLDOWN_MINUTES) . ' minutes');
        $claimed = $this->db->exec(
            'UPDATE admin_users SET reset_token_hash = ?, reset_expires_at = ?
             WHERE id = ? AND (reset_expires_at IS NULL OR reset_expires_at <= ?)',
            [hash('sha256', $token), self::fmt($now->modify('+' . self::RESET_MINUTES . ' minutes')), (int) $row['id'], self::fmt($latestAllowed)]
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
        $html = $this->view->render('email/layout', $data + ['title' => $subject, 'body' => $body]);
        $text = 'Per scegliere una nuova password apri questo link (valido 1 ora): ' . $data['resetUrl'] . "\n";

        $this->mailer->send((string) $row['email'], '', $subject, $html, $text, []);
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
