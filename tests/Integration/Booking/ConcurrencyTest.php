<?php

declare(strict_types=1);

namespace Tests\Integration\Booking;

use App\Catalog\Operator;
use App\Catalog\OperatorRepository;
use App\Catalog\Service;
use App\Catalog\ServiceRepository;
use App\Catalog\WeeklyRange;
use App\Customers\Customer;
use App\Customers\CustomerRepository;
use App\Schedule\ScheduleRepository;
use DateTimeImmutable;
use Tests\Support\DbTestCase;

final class ConcurrencyTest extends DbTestCase
{
    public function test_two_simultaneous_bookings_create_exactly_one_appointment(): void
    {
        $service = (new ServiceRepository(self::$db))->save(new Service(null, 'Donna', 'Taglio donna', 45, 2500, true, 1));
        $operators = new OperatorRepository(self::$db);
        $operator = $operators->save(new Operator(null, 'Giulia', null, true, 1, [$service]));
        $hours = [new WeeklyRange(3, '09:00', '19:00')];
        (new ScheduleRepository(self::$db))->saveOpeningHours($hours);
        $operators->saveShifts($operator, $hours);
        $customers = new CustomerRepository(self::$db);
        $customer = $customers->create(new Customer(null, 'Anna Bianchi', null, '+393331234567', 'sub-1', new DateTimeImmutable()));

        // Entrambi i processi aspettano lo stesso istante prima di prenotare, per massimizzare la sovrapposizione.
        $startAt = sprintf('%.3F', microtime(true) + 1.5);
        $script = __DIR__ . '/../../Support/book-once.php';
        $cmd = [PHP_BINARY, $script, (string) $service, (string) $operator, '2026-12-16 10:00', (string) $customer, $startAt];

        // stderr confluisce in stdout: leggere due pipe una dopo l'altra può bloccarsi se il processo riempie
        // il buffer di quella non ancora letta.
        $procs = [];
        $pipes = [];
        for ($i = 0; $i < 2; $i++) {
            $procs[$i] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes[$i]);
            $this->assertIsResource($procs[$i]);
        }
        $codes = [];
        $output = [];
        foreach ($procs as $i => $proc) {
            $output[$i] = stream_get_contents($pipes[$i][1]);
            fclose($pipes[$i][1]);
            $codes[$i] = proc_close($proc);
        }

        sort($codes);
        $this->assertSame([0, 3], $codes, implode("\n", $output));
        $this->assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM appointments WHERE status='confirmed'"));
    }
}
