<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Security\Role;
use Tests\Support\WebTestCase;

/** Le email della richiesta partono dopo la risposta (index.php svuota la coda dopo averla inviata). */
final class DeferredMailTest extends WebTestCase
{
    public function test_confirmation_is_queued_during_the_request_and_sent_when_the_queue_is_drained(): void
    {
        $ids = $this->seedSalon();
        $this->loginAdmin(Role::Owner);

        $r = $this->request('POST', '/admin/api/appointments', [
            'operatorId' => $ids['giulia'], 'serviceIds' => [$ids['taglio']], 'date' => '2026-12-16', 'time' => '10:00',
            'customerName' => 'Carla Verdi', 'phone' => '', 'email' => 'carla@example.com', 'sendEmails' => true,
        ], ['Content-Type' => 'application/json', 'X-CSRF-Token' => $this->csrf()], runDeferred: false);

        $this->assertSame(201, $r->status, $r->body);
        $this->assertSame([], $this->mailer()->sent, 'la risposta non aspetta lo SMTP');
        $this->assertSame(1, $this->app()->afterResponse()->pending());

        $this->app()->afterResponse()->run();
        $this->assertSame(['carla@example.com'], array_column($this->mailer()->sent, 'to'));
        $this->assertSame('sent', self::$db->value('SELECT status FROM notification_log'));
    }

    public function test_failed_delivery_after_the_response_stays_in_the_log(): void
    {
        $ids = $this->seedSalon();
        $this->loginAdmin(Role::Owner);
        $this->mailer()->failWith(new \RuntimeException('SMTP giù'));

        $this->request('POST', '/admin/api/appointments', [
            'operatorId' => $ids['giulia'], 'serviceIds' => [$ids['taglio']], 'date' => '2026-12-16', 'time' => '10:00',
            'customerName' => 'Carla Verdi', 'email' => 'carla@example.com', 'sendEmails' => true,
        ], ['Content-Type' => 'application/json', 'X-CSRF-Token' => $this->csrf()]);

        $this->assertSame(0, $this->app()->afterResponse()->pending());
        $this->assertSame(['failed', 'SMTP giù'], array_values(self::$db->one('SELECT status, error FROM notification_log')));
    }
}
