<?php

declare(strict_types=1);

// Uso: php book-once.php <servizio> <operatore> "<Y-m-d H:i>" [clienteId=1] [istanteDiPartenza (microtime)]
// Prenota online sul database di test GIA' popolato (non lo ricrea).
// Uscita: 0 prenotato, 3 SlotUnavailable, 1 altro errore.

use App\Availability\AvailabilityCalculator;
use App\Booking\AppointmentRepository;
use App\Booking\BookingRequest;
use App\Booking\BookingService;
use App\Booking\SlotUnavailable;
use App\Catalog\OperatorRepository;
use App\Catalog\ServiceRepository;
use App\Config\Settings;
use App\Customers\CustomerRepository;
use App\Db\Database;
use App\Notify\Kind;
use App\Notify\Notifier;
use App\Schedule\DayContextLoader;
use App\Schedule\ScheduleRepository;
use Tests\Support\DbTestCase;
use Tests\Support\FixedClock;

require __DIR__ . '/../../vendor/autoload.php';

date_default_timezone_set('Europe/Rome');

try {
    if ($argc < 4) {
        throw new InvalidArgumentException('Argomenti: <servizio> <operatore> "<Y-m-d H:i>" [clienteId] [istante]');
    }
    $serviceId = (int) $argv[1];
    $operatorId = (int) $argv[2];
    $start = new DateTimeImmutable($argv[3]);
    $customerId = (int) ($argv[4] ?? 1);

    // Stessa connessione dei test (variabili TEST_DB_*), senza ricreare il database.
    $db = Database::connect(
        DbTestCase::dsn(DbTestCase::databaseName()),
        DbTestCase::env('TEST_DB_USER', 'booking'),
        DbTestCase::env('TEST_DB_PASS', 'booking')
    );
    $operators = new OperatorRepository($db);
    $appointments = new AppointmentRepository($db);
    $customers = new CustomerRepository($db);
    $service = new BookingService(
        $db,
        new ServiceRepository($db),
        $operators,
        new DayContextLoader($operators, $schedule = new ScheduleRepository($db), $appointments, 'Europe/Rome'),
        $appointments,
        $customers,
        new AvailabilityCalculator(),
        new Settings($db),
        new class implements Notifier {
            public function notify(Kind $kind, App\Booking\Appointment $a): void
            {
            }
        },
        new FixedClock('2026-12-15 08:00'),
        $schedule,
    );
    $customer = $customers->findById($customerId) ?? throw new RuntimeException("Cliente $customerId inesistente");

    if (isset($argv[5])) {
        // Barriera: tutti i processi partono nello stesso istante.
        while (microtime(true) < (float) $argv[5]) {
            usleep(200);
        }
    }

    $a = $service->bookOnline(new BookingRequest([$serviceId], $operatorId, $start), $customer, (new FixedClock('2026-12-15 08:00'))->now());
    echo "prenotato {$a->id}\n";
    exit(0);
} catch (SlotUnavailable $e) {
    echo "slot non disponibile\n";
    exit(3);
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
}
