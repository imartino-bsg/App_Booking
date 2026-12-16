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
    private const SESSION_KEY = 'admin_user_id';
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

    /** @throws TooManyAttempts dopo 5 errori in 15 minuti per la stessa email, anche con la password giusta */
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

        $failures = (int) $this->db->value(
            'SELECT COUNT(*) FROM login_attempts WHERE email = ? AND attempted_at > ?',
            [$email, self::fmt($since)]
        );
        if ($failures >= self::MAX_FAILURES) {
            throw new TooManyAttempts('Troppi tentativi di accesso.');
        }

        $row = $this->db->one('SELECT id, email, password_hash, role FROM admin_users WHERE email = ?', [$email]);
        // Verifica sempre un hash, per non rivelare con i tempi quali email esistono.
        $hash = $row['password_hash'] ?? self::DUMMY_HASH;
        $ok = password_verify($password, (string) $hash) && $row !== null;

        if (!$ok) {
            $this->db->insert('login_attempts', ['email' => $email, 'ip' => $ip, 'attempted_at' => self::fmt($now)]);
            return null;
        }

        $this->db->exec('DELETE FROM login_attempts WHERE email = ?', [$email]);
        $this->session->regenerate();
        $this->session->set(self::SESSION_KEY, (int) $row['id']);

        return new AdminUser((int) $row['id'], (string) $row['email'], Role::from((string) $row['role']));
    }

    public function current(): ?AdminUser
    {
        $id = $this->session->get(self::SESSION_KEY);
        if (!is_int($id)) {
            return null;
        }
        $row = $this->db->one('SELECT id, email, role FROM admin_users WHERE id = ?', [$id]);
        if ($row === null) {
            $this->session->remove(self::SESSION_KEY);
            return null;
        }

        return new AdminUser((int) $row['id'], (string) $row['email'], Role::from((string) $row['role']));
    }

    public function logout(): void
    {
        $this->session->remove(self::SESSION_KEY);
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

    /** Email sconosciuta: nessun errore e nessuna email (non riveliamo quali account esistono). */
    public function startReset(string $email): void
    {
        $email = self::normalize($email);
        $row = $this->db->one('SELECT id, email FROM admin_users WHERE email = ?', [$email]);
        if ($row === null) {
            return;
        }
        $token = bin2hex(random_bytes(32));
        $now = $this->clock->now();
        $this->db->update('admin_users', [
            'reset_token_hash' => hash('sha256', $token),
            'reset_expires_at' => self::fmt($now->modify('+' . self::RESET_MINUTES . ' minutes')),
        ], ['id' => (int) $row['id']]);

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

    /** @throws InvalidArgumentException password troppo corta (il token resta utilizzabile) */
    public function completeReset(string $token, string $newPassword): bool
    {
        if (preg_match('/^[0-9a-f]{64}$/', $token) !== 1) {
            return false;
        }
        self::assertPassword($newPassword);

        $changed = $this->db->exec(
            'UPDATE admin_users SET password_hash = ?, reset_token_hash = NULL, reset_expires_at = NULL
             WHERE reset_token_hash = ? AND reset_expires_at >= ?',
            [password_hash($newPassword, PASSWORD_DEFAULT), hash('sha256', $token), self::fmt($this->clock->now())]
        );

        return $changed === 1;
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
