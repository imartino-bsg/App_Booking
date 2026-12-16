<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Http\Response;
use App\Schedule\Closure;
use App\Security\Role;
use App\Support\Uploads;
use DateTimeImmutable;
use DateTimeZone;
use Tests\Support\WebTestCase;
use Tests\Unit\Support\UploadsTest;

final class AdminSettingsTest extends WebTestCase
{
    private const BASE = '/admin/impostazioni/';

    /** @var array{taglio:int, colore:int, piega:int, giulia:int, marco:int} */
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ids = $this->seedSalon();
        $this->loginAdmin(Role::Owner);
        $this->useRenamingUploads();
    }

    /** I file di prova non sono "caricati" via HTTP: il passo di spostamento è sostituito. */
    private function useRenamingUploads(): void
    {
        $this->app()->useUploads(new Uploads($this->dataDir() . '/uploads', static fn (string $from, string $to): bool => rename($from, $to)));
    }

    /** @param array<string,mixed> $data */
    private function post(string $section, array $data, array $files = []): Response
    {
        return $this->request('POST', self::BASE . $section, ['_csrf' => $this->csrf()] + $data, [], $files);
    }

    private function assertSaved(Response $r, string $section): void
    {
        $this->assertSame(302, $r->status, $r->body);
        $this->assertSame(self::BASE . $section, $r->headers['Location']);
        $this->assertStringContainsString('Modifiche salvate.', $this->request('GET', self::BASE . $section)->body);
    }

    private function assertRejected(Response $r, string $message): void
    {
        $this->assertSame(422, $r->status);
        $this->assertStringContainsString(htmlspecialchars($message, ENT_QUOTES), $r->body);
    }

    private function serviceData(array $o = []): array
    {
        return $o + ['action' => 'save', 'category' => 'Donna', 'name' => 'Balayage', 'duration' => '60', 'price' => '80'];
    }

    private function operatorData(array $o = []): array
    {
        $shifts = [];
        for ($d = 2; $d <= 6; $d++) {
            $shifts[$d] = [['start' => '09:00', 'end' => '13:00'], ['start' => '14:00', 'end' => '18:00']];
        }

        return $o + ['action' => 'save', 'name' => 'Sara', 'services' => [$this->ids['taglio']], 'shifts' => $shifts];
    }

    /** @return list<array<string,mixed>> */
    private function rows(string $sql, array $p = []): array
    {
        return $this->app()->db()->all($sql, $p);
    }

    private function uploadPng(): array
    {
        $path = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($path, base64_decode(UploadsTest::PNG));

        return ['name' => 'x.png', 'type' => 'image/png', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => filesize($path)];
    }

    public function test_pages_require_owner_login_and_csrf(): void
    {
        $this->app()->adminAuth()->logout();
        foreach (['servizi', 'operatori', 'orari', 'chiusure', 'regole', 'vetrina'] as $s) {
            $r = $this->request('GET', self::BASE . $s);
            $this->assertSame(302, $r->status, $s);
            $this->assertSame('/admin/login', $r->headers['Location']);
            $this->assertSame(302, $this->request('POST', self::BASE . $s)->status, $s);
        }
        $this->loginAdmin(Role::Installer);
        foreach (['servizi', 'operatori', 'orari', 'chiusure', 'regole', 'vetrina'] as $s) {
            $this->assertSame(200, $this->request('GET', self::BASE . $s)->status, $s);
        }
        $r = $this->request('POST', self::BASE . 'regole', ['grid_minutes' => '30']);
        $this->assertSame(403, $r->status);
        $this->assertSame('15', $this->app()->settings()->get('grid_minutes'));
    }

    public function test_admin_menu_shows_technical_link_only_to_installer(): void
    {
        $owner = $this->request('GET', self::BASE . 'servizi')->body;
        foreach (['Agenda', 'Servizi', 'Operatori', 'Orari', 'Chiusure', 'Regole', 'Vetrina'] as $label) {
            $this->assertStringContainsString('>' . $label . '</a>', $owner);
        }
        $this->assertStringNotContainsString('/admin/tecnico', $owner);

        $this->app()->adminAuth()->logout();
        $this->loginAdmin(Role::Installer);
        $this->assertStringContainsString('href="/admin/tecnico"', $this->request('GET', self::BASE . 'servizi')->body);
    }

    public function test_service_validation_messages(): void
    {
        $this->assertRejected($this->post('servizi', $this->serviceData(['name' => '  '])), 'Inserisci il nome.');
        $msg = 'La durata deve essere tra 5 e 480 minuti, a passi di 5.';
        foreach (['0', '4', '12', '485', 'abc', ''] as $bad) {
            $this->assertRejected($this->post('servizi', $this->serviceData(['duration' => $bad])), $msg);
        }
        $this->assertRejected($this->post('servizi', $this->serviceData(['price' => '-5'])), 'Il prezzo deve essere vuoto o maggiore o uguale a zero.');
        $this->assertSame(3, (int) $this->rows('SELECT COUNT(*) c FROM services')[0]['c']);

        $this->assertSaved($this->post('servizi', $this->serviceData(['price' => ''])), 'servizi');
        $this->assertSaved($this->post('servizi', $this->serviceData(['name' => 'Meches', 'price' => '12,50'])), 'servizi');
        $rows = $this->rows("SELECT price_from_cents p, duration_min d FROM services WHERE name IN ('Balayage','Meches') ORDER BY name");
        $this->assertNull($rows[0]['p']);
        $this->assertSame(1250, (int) $rows[1]['p']);
        $this->assertSame(60, (int) $rows[1]['d']);
    }

    public function test_service_can_be_edited_and_toggled_but_not_deleted(): void
    {
        $id = $this->ids['piega'];
        $this->assertSaved($this->post('servizi', $this->serviceData(['id' => (string) $id, 'name' => 'Piega lunga', 'duration' => '40'])), 'servizi');
        $this->assertSame('Piega lunga', $this->rows('SELECT name FROM services WHERE id = ?', [$id])[0]['name']);

        $this->post('servizi', ['action' => 'deactivate', 'id' => (string) $id]);
        $this->assertSame(0, (int) $this->rows('SELECT active FROM services WHERE id = ?', [$id])[0]['active']);
        $this->post('servizi', ['action' => 'activate', 'id' => (string) $id]);
        $this->assertSame(1, (int) $this->rows('SELECT active FROM services WHERE id = ?', [$id])[0]['active']);

        $this->assertSame(400, $this->post('servizi', ['action' => 'delete', 'id' => (string) $id])->status);
        $this->assertSame(3, (int) $this->rows('SELECT COUNT(*) c FROM services')[0]['c']);
    }

    private function insertColoreAppointment(): int
    {
        return $this->app()->appointments()->insert([
            'operator_id' => $this->ids['giulia'], 'customer_id' => null, 'customer_name' => 'Anna Rossi',
            'customer_phone' => '+393331234567', 'customer_email' => null,
            'start_at' => '2026-12-16 10:00:00', 'end_at' => '2026-12-16 11:30:00',
            'source' => 'web', 'status' => 'confirmed', 'send_emails' => 0, 'notes' => null, 'created_at' => '2026-12-01 10:00:00',
        ], [['service_id' => $this->ids['colore'], 'name' => 'Colore', 'duration_min' => 90, 'price_from_cents' => 5000]]);
    }

    public function test_deactivated_service_keeps_existing_appointments_visible(): void
    {
        $this->insertColoreAppointment();
        $this->post('servizi', ['action' => 'deactivate', 'id' => (string) $this->ids['colore']]);

        $day = json_decode($this->request('GET', '/admin/api/day?date=2026-12-16')->body, true);
        $this->assertSame('Colore', $day['appointments'][0]['services'][0]['name']);

        $catalog = json_decode($this->request('GET', '/api/catalog')->body, true);
        $names = array_column($catalog['services'], 'name');
        $this->assertNotContains('Colore', $names);
        $this->assertContains('Taglio donna', $names);
    }

    public function test_deactivated_operator_keeps_appointments_and_leaves_public_catalog(): void
    {
        $this->insertColoreAppointment();
        $r = $this->post('operatori', ['action' => 'deactivate', 'id' => (string) $this->ids['giulia']]);
        $this->assertSame(302, $r->status);

        $day = json_decode($this->request('GET', '/admin/api/day?date=2026-12-16')->body, true);
        $this->assertContains('Giulia', array_column($day['operators'], 'name'));
        $this->assertCount(1, $day['appointments']);

        $catalog = json_decode($this->request('GET', '/api/catalog')->body, true);
        $this->assertNotContains('Giulia', array_column($catalog['operators'], 'name'));

        $this->post('operatori', ['action' => 'activate', 'id' => (string) $this->ids['giulia']]);
        $this->assertSame(1, (int) $this->rows('SELECT active FROM operators WHERE id = ?', [$this->ids['giulia']])[0]['active']);
    }

    public function test_operator_validation_and_save_with_photo(): void
    {
        $this->assertRejected($this->post('operatori', $this->operatorData(['name' => ''])), 'Inserisci il nome.');
        $this->assertRejected($this->post('operatori', $this->operatorData(['services' => []])), 'Scegli almeno un servizio.');
        $this->assertSame(2, (int) $this->rows('SELECT COUNT(*) c FROM operators')[0]['c']);

        $r = $this->post('operatori', $this->operatorData(), ['photo' => $this->uploadPng()]);
        $this->assertSaved($r, 'operatori');
        $op = $this->rows("SELECT id, photo FROM operators WHERE name = 'Sara'")[0];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}\.png$/', $op['photo']);
        $this->assertFileExists($this->dataDir() . '/uploads/' . $op['photo']);
        $this->assertCount(10, $this->rows('SELECT id FROM operator_shifts WHERE operator_id = ?', [$op['id']]));

        $media = $this->request('GET', '/media/' . $op['photo']);
        $this->assertSame(200, $media->status);
        $this->assertSame('image/png', $media->headers['Content-Type']);
        $this->assertSame('public, max-age=604800', $media->headers['Cache-Control']);
    }

    public function test_operator_photo_kept_when_editing_without_new_upload(): void
    {
        $this->post('operatori', $this->operatorData(), ['photo' => $this->uploadPng()]);
        $op = $this->rows("SELECT id, photo FROM operators WHERE name = 'Sara'")[0];
        $this->assertSaved($this->post('operatori', $this->operatorData(['id' => (string) $op['id'], 'name' => 'Sara B.'])), 'operatori');
        $this->assertSame($op['photo'], $this->rows('SELECT photo FROM operators WHERE id = ?', [$op['id']])[0]['photo']);
    }

    public function test_bad_photo_rejects_whole_operator_form(): void
    {
        $bad = $this->uploadPng();
        file_put_contents($bad['tmp_name'], 'not an image');
        $this->assertRejected($this->post('operatori', $this->operatorData(), ['photo' => $bad]), 'Formato non supportato: usa JPG, PNG o WebP.');
        $this->assertSame(2, (int) $this->rows('SELECT COUNT(*) c FROM operators')[0]['c']);
    }

    public function test_shift_outside_opening_rejected(): void
    {
        $data = $this->operatorData();
        $data['shifts'][2] = [['start' => '08:00', 'end' => '12:00']]; // il salone apre alle 9
        $this->assertRejected($this->post('operatori', $data), 'Il turno deve stare dentro gli orari del salone.');

        $data = $this->operatorData();
        $data['shifts'][1] = [['start' => '09:00', 'end' => '12:00']]; // lunedì chiuso
        $this->assertRejected($this->post('operatori', $data), 'Il turno deve stare dentro gli orari del salone.');
        $this->assertSame(2, (int) $this->rows('SELECT COUNT(*) c FROM operators')[0]['c']);
    }

    public function test_overlapping_ranges_rejected(): void
    {
        $data = $this->operatorData();
        $data['shifts'][3] = [['start' => '09:00', 'end' => '13:00'], ['start' => '12:00', 'end' => '16:00']];
        $this->assertRejected($this->post('operatori', $data), 'Le fasce dello stesso giorno si sovrappongono.');

        $before = $this->rows('SELECT weekday, start_time, end_time FROM opening_hours ORDER BY weekday');
        $r = $this->post('orari', ['weekday' => '2', 'ranges' => [['start' => '09:00', 'end' => '13:00'], ['start' => '12:30', 'end' => '19:00']]]);
        $this->assertRejected($r, 'Le fasce dello stesso giorno si sovrappongono.');
        $this->assertSame($before, $this->rows('SELECT weekday, start_time, end_time FROM opening_hours ORDER BY weekday'));
    }

    public function test_end_must_be_after_start(): void
    {
        $r = $this->post('orari', ['weekday' => '2', 'ranges' => [['start' => '13:00', 'end' => '13:00']]]);
        $this->assertRejected($r, "L'orario di fine deve essere dopo l'inizio.");
        $r = $this->post('orari', ['weekday' => '2', 'ranges' => [['start' => '15:00', 'end' => '13:00']]]);
        $this->assertRejected($r, "L'orario di fine deve essere dopo l'inizio.");
    }

    public function test_hours_form_saves_only_its_weekday_with_up_to_three_ranges(): void
    {
        $r = $this->post('orari', ['weekday' => '1', 'ranges' => [
            ['start' => '09:00', 'end' => '12:00'], ['start' => '14:00', 'end' => '16:00'], ['start' => '17:00', 'end' => '19:00'], ['start' => '', 'end' => ''],
        ]]);
        $this->assertSaved($r, 'orari');
        $rows = $this->rows('SELECT weekday, start_time, end_time FROM opening_hours ORDER BY weekday, start_time');
        $this->assertCount(5 + 3, $rows);
        $this->assertSame(['1', '09:00', '12:00'], array_map('strval', array_values($rows[0])));

        // Tutte vuote = giorno di chiusura.
        $this->assertSaved($this->post('orari', ['weekday' => '1', 'ranges' => [['start' => '', 'end' => '']]]), 'orari');
        $this->assertCount(5, $this->rows('SELECT id FROM opening_hours'));

        // Giorno manomesso (il form ha un campo nascosto): richiesta non valida, non un errore da mostrare.
        foreach (['9', '0', 'abc', ['2']] as $bad) {
            $this->assertSame(400, $this->post('orari', ['weekday' => $bad, 'ranges' => []])->status, json_encode($bad));
        }
        $this->assertCount(5, $this->rows('SELECT id FROM opening_hours'));
        $this->assertSame(422, $this->post('orari', ['weekday' => '2', 'ranges' => [['start' => '9', 'end' => '12']]])->status);
    }

    public function test_changing_salon_hours_does_not_touch_appointments(): void
    {
        $id = $this->insertColoreAppointment();
        $this->assertSaved($this->post('orari', ['weekday' => '3', 'ranges' => [['start' => '14:00', 'end' => '18:00']]]), 'orari');
        $a = $this->rows('SELECT status, start_at FROM appointments WHERE id = ?', [$id])[0];
        $this->assertSame('confirmed', $a['status']);
        $this->assertSame('2026-12-16 10:00:00', $a['start_at']);
    }

    public function test_closures_page_lists_all_unfinished_closures_and_deletes_multi_day(): void
    {
        $tz = new DateTimeZone('Europe/Rome');
        $repo = $this->app()->schedule();
        $d = static fn (string $s): DateTimeImmutable => new DateTimeImmutable($s, $tz);
        // NOW = 15/12/2026 08:00
        $ongoing = $repo->addClosure(new Closure(null, null, $d('2026-12-14 00:00'), $d('2026-12-18 00:00'), 'Ferie natalizie'));
        $operator = $repo->addClosure(new Closure(null, $this->ids['marco'], $d('2026-12-20 09:00'), $d('2026-12-20 12:00'), 'Dentista'));
        $past = $repo->addClosure(new Closure(null, null, $d('2026-12-01 00:00'), $d('2026-12-03 00:00'), 'Vecchia'));
        $endedToday = $repo->addClosure(new Closure(null, null, $d('2026-12-15 06:00'), $d('2026-12-15 07:00'), 'Finita da poco'));

        $body = $this->request('GET', self::BASE . 'chiusure')->body;
        $this->assertStringContainsString('Ferie natalizie', $body);
        $this->assertStringContainsString('Dentista', $body);
        $this->assertStringContainsString('Marco', $body);
        $this->assertStringContainsString('Tutto il salone', $body);
        $this->assertStringContainsString('14/12/2026', $body);
        $this->assertStringContainsString('18/12/2026', $body);
        $this->assertStringNotContainsString('Vecchia', $body);
        $this->assertStringNotContainsString('Finita da poco', $body);
        $this->assertStringContainsString('Elimina', $body);

        $this->assertSame(403, $this->request('POST', self::BASE . 'chiusure', ['action' => 'delete', 'id' => (string) $ongoing])->status);
        $this->assertNotNull($repo->findClosure($ongoing, $tz));

        $this->assertSaved($this->post('chiusure', ['action' => 'delete', 'id' => (string) $ongoing]), 'chiusure');
        $this->assertNull($repo->findClosure($ongoing, $tz));
        $this->assertNotNull($repo->findClosure($operator, $tz));
        $this->assertNotNull($repo->findClosure($past, $tz));
        $this->assertStringNotContainsString('Ferie natalizie', $this->request('GET', self::BASE . 'chiusure')->body);
        $this->assertNotNull($endedToday);
    }

    public function test_closure_creation_and_validation(): void
    {
        $r = $this->post('chiusure', ['action' => 'add', 'operator_id' => '', 'start' => '2026-12-24T09:00', 'end' => '2026-12-24T09:00', 'reason' => '']);
        $this->assertRejected($r, 'La fine deve essere dopo l\'inizio.');
        $r = $this->post('chiusure', ['action' => 'add', 'operator_id' => '', 'start' => 'boh', 'end' => '2026-12-24T09:00']);
        $this->assertRejected($r, 'Indica data e ora di inizio e di fine.');
        $r = $this->post('chiusure', ['action' => 'add', 'operator_id' => '9999', 'start' => '2026-12-24T09:00', 'end' => '2026-12-24T12:00']);
        $this->assertRejected($r, 'Operatore non valido.');
        $this->assertSame(0, (int) $this->rows('SELECT COUNT(*) c FROM closures')[0]['c']);

        $this->assertSaved($this->post('chiusure', ['action' => 'add', 'operator_id' => '', 'start' => '2026-12-24T09:00', 'end' => '2026-12-26T19:00', 'reason' => 'Natale']), 'chiusure');
        $this->assertSaved($this->post('chiusure', ['action' => 'add', 'operator_id' => (string) $this->ids['giulia'], 'start' => '2026-12-28T09:00', 'end' => '2026-12-28T12:00', 'reason' => '']), 'chiusure');
        $rows = $this->rows('SELECT operator_id, start_at, end_at, reason FROM closures ORDER BY start_at');
        $this->assertNull($rows[0]['operator_id']);
        $this->assertSame('2026-12-26 19:00:00', $rows[0]['end_at']);
        $this->assertSame('Natale', $rows[0]['reason']);
        $this->assertSame($this->ids['giulia'], (int) $rows[1]['operator_id']);
        $this->assertNull($rows[1]['reason']);
    }

    public function test_rules_bounds(): void
    {
        $ok = ['grid_minutes' => '15', 'min_notice_minutes' => '120', 'max_window_days' => '60', 'cancel_deadline_hours' => '24', 'reminder_hours' => '24'];
        $this->assertRejected($this->post('regole', ['grid_minutes' => '7'] + $ok), 'La griglia deve essere 5, 10, 15, 20, 30 o 60 minuti.');
        $this->assertRejected($this->post('regole', ['min_notice_minutes' => '2881'] + $ok), "L'anticipo minimo deve essere tra 0 e 2880 minuti.");
        $this->assertRejected($this->post('regole', ['max_window_days' => '0'] + $ok), 'La finestra deve essere tra 1 e 365 giorni.');
        $this->assertRejected($this->post('regole', ['cancel_deadline_hours' => '169'] + $ok), 'La disdetta deve essere tra 0 e 168 ore prima.');
        $this->assertRejected($this->post('regole', ['reminder_hours' => '73'] + $ok), 'Il promemoria deve essere tra 1 e 72 ore prima.');
        $this->assertRejected($this->post('regole', ['reminder_hours' => 'x'] + $ok), 'Il promemoria deve essere tra 1 e 72 ore prima.');
        $this->assertSame('15', $this->app()->settings()->get('grid_minutes'));

        $this->assertSaved($this->post('regole', ['grid_minutes' => '30', 'min_notice_minutes' => '0', 'max_window_days' => '365', 'cancel_deadline_hours' => '0', 'reminder_hours' => '72']), 'regole');
        $s = $this->app()->settings();
        $this->assertSame([30, 0, 365, 0, 72], [$s->int('grid_minutes'), $s->int('min_notice_minutes'), $s->int('max_window_days'), $s->int('cancel_deadline_hours'), $s->int('reminder_hours')]);
    }

    private function showcaseData(array $o = []): array
    {
        return $o + [
            'salon_description' => 'Un salone <b>accogliente</b>.', 'salon_address' => 'Via Roma 1, Milano', 'salon_phone' => '02 1234567',
            'salon_whatsapp' => '333 1234567', 'salon_email' => 'info@salone.test', 'instagram_url' => 'https://instagram.com/salone',
            'legal_name' => 'Salone Rosa di Anna Bianchi', 'vat_number' => 'IT01234567890',
        ];
    }

    public function test_showcase_texts_saved(): void
    {
        $this->assertSaved($this->post('vetrina', $this->showcaseData(), ['hero_photo' => $this->uploadPng()]), 'vetrina');
        $s = $this->app()->settings();
        $this->assertSame('Un salone <b>accogliente</b>.', $s->get('salon_description'));
        $this->assertSame('Via Roma 1, Milano', $s->get('salon_address'));
        $this->assertSame('info@salone.test', $s->get('salon_email'));
        $this->assertSame('https://instagram.com/salone', $s->get('instagram_url'));
        $this->assertSame('IT01234567890', $s->get('vat_number'));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}\.png$/', $s->get('hero_photo'));

        $page = $this->request('GET', self::BASE . 'vetrina')->body;
        $this->assertStringContainsString('Un salone &lt;b&gt;accogliente&lt;/b&gt;.', $page);
        $this->assertStringNotContainsString('<b>accogliente', $page);
    }

    public function test_showcase_validation(): void
    {
        $this->assertRejected($this->post('vetrina', $this->showcaseData(['salon_description' => str_repeat('a', 1001)])), 'La descrizione può avere al massimo 1000 caratteri.');
        $this->assertRejected($this->post('vetrina', $this->showcaseData(['instagram_url' => 'http://instagram.com/x'])), 'Il link deve iniziare con https://.');
        $this->assertRejected($this->post('vetrina', $this->showcaseData(['salon_email' => 'non-una-email'])), 'Email non valida.');
        $this->assertSame('', $this->app()->settings()->get('salon_address'));

        $this->assertSaved($this->post('vetrina', $this->showcaseData(['instagram_url' => '', 'salon_email' => ''])), 'vetrina');
    }

    public function test_media_serves_only_safe_names(): void
    {
        $name = str_repeat('ab', 16) . '.png';
        file_put_contents($this->dataDir() . '/uploads/' . $name, base64_decode(UploadsTest::PNG));
        file_put_contents($this->dataDir() . '/config.php', '<?php return [];');
        file_put_contents($this->dataDir() . '/uploads/' . str_repeat('cd', 16) . '.gif', 'GIF89a');
        file_put_contents($this->dataDir() . '/uploads/' . strtoupper(str_repeat('ef', 16)) . '.png', 'x');

        $ok = $this->request('GET', '/media/' . $name);
        $this->assertSame(200, $ok->status);
        $this->assertSame('image/png', $ok->headers['Content-Type']);
        $this->assertSame(base64_decode(UploadsTest::PNG), $ok->body);

        foreach (['../config.php', '..%2Fconfig.php', 'config.php', str_repeat('cd', 16) . '.gif', strtoupper(str_repeat('ef', 16)) . '.png', str_repeat('00', 16) . '.png', 'abc.png'] as $bad) {
            $this->assertSame(404, $this->request('GET', '/media/' . $bad)->status, $bad);
        }
    }

    public function test_media_does_not_follow_symlinks_out_of_uploads(): void
    {
        $secret = $this->dataDir() . '/secret.png';
        file_put_contents($secret, base64_decode(UploadsTest::PNG));
        $name = str_repeat('12', 16) . '.png';
        symlink($secret, $this->dataDir() . '/uploads/' . $name);
        $this->assertSame(404, $this->request('GET', '/media/' . $name)->status);
    }

    public function test_shift_across_contiguous_salon_ranges_is_accepted(): void
    {
        $this->assertSaved($this->post('orari', ['weekday' => '2', 'ranges' => [
            ['start' => '09:00', 'end' => '13:00'], ['start' => '13:00', 'end' => '19:00'],
        ]]), 'orari');
        $data = $this->operatorData();
        $data['shifts'][2] = [['start' => '10:00', 'end' => '15:00']];
        $this->assertSaved($this->post('operatori', $data), 'operatori');

        $data['name'] = 'Sara 2';
        $this->post('orari', ['weekday' => '2', 'ranges' => [['start' => '09:00', 'end' => '12:00'], ['start' => '13:00', 'end' => '19:00']]]);
        $this->assertRejected($this->post('operatori', $data), 'Il turno deve stare dentro gli orari del salone.');
    }

    public function test_array_values_in_text_fields_count_as_empty(): void
    {
        $this->assertRejected($this->post('servizi', $this->serviceData(['name' => ['Balayage']])), 'Inserisci il nome.');
        $this->assertRejected($this->post('operatori', $this->operatorData(['name' => ['x']])), 'Inserisci il nome.');
        $this->assertRejected($this->post('chiusure', ['action' => 'add', 'start' => ['x'], 'end' => '2026-12-20T10:00', 'operator_id' => '', 'reason' => '']), 'Indica data e ora di inizio e di fine.');
        $this->assertRejected($this->post('regole', ['grid_minutes' => ['15'], 'min_notice_minutes' => '120', 'max_window_days' => '60', 'cancel_deadline_hours' => '24', 'reminder_hours' => '24']), 'La griglia deve essere 5, 10, 15, 20, 30 o 60 minuti.');
        $this->assertSaved($this->post('vetrina', $this->showcaseData(['salon_address' => ['Via Roma']])), 'vetrina');
        $this->assertSame('', $this->app()->settings()->get('salon_address'));
        $this->assertSame(400, $this->post('servizi', $this->serviceData(['action' => ['save']]))->status);
    }

    public function test_replaced_and_removed_operator_photos_are_deleted_from_disk(): void
    {
        $this->post('operatori', $this->operatorData(), ['photo' => $this->uploadPng()]);
        $op = $this->rows("SELECT id, photo FROM operators WHERE name = 'Sara'")[0];
        $first = $this->dataDir() . '/uploads/' . $op['photo'];
        $this->assertFileExists($first);

        $this->assertSaved($this->post('operatori', $this->operatorData(['id' => (string) $op['id']]), ['photo' => $this->uploadPng()]), 'operatori');
        $second = $this->rows('SELECT photo FROM operators WHERE id = ?', [$op['id']])[0]['photo'];
        $this->assertNotSame($op['photo'], $second);
        $this->assertFileDoesNotExist($first, 'la foto sostituita non resta sul disco');
        $this->assertFileExists($this->dataDir() . '/uploads/' . $second);

        $page = $this->request('GET', self::BASE . 'operatori')->body;
        $this->assertStringContainsString('<input type="hidden" name="action" value="remove_photo">', $page);
        $this->assertStringContainsString('Rimuovi foto</button>', $page);

        $this->assertSaved($this->post('operatori', ['action' => 'remove_photo', 'id' => (string) $op['id']]), 'operatori');
        $this->assertNull($this->rows('SELECT photo FROM operators WHERE id = ?', [$op['id']])[0]['photo']);
        $this->assertFileDoesNotExist($this->dataDir() . '/uploads/' . $second);
        $this->assertSame(400, $this->post('operatori', ['action' => 'remove_photo', 'id' => '999'])->status);
    }

    public function test_replaced_and_removed_hero_photo_is_deleted_from_disk(): void
    {
        $this->post('vetrina', $this->showcaseData(), ['hero_photo' => $this->uploadPng()]);
        $first = $this->app()->settings()->fresh('hero_photo');
        $this->assertFileExists($this->dataDir() . '/uploads/' . $first);

        $this->assertSaved($this->post('vetrina', $this->showcaseData(), ['hero_photo' => $this->uploadPng()]), 'vetrina');
        $second = $this->app()->settings()->fresh('hero_photo');
        $this->assertFileDoesNotExist($this->dataDir() . '/uploads/' . $first);

        $this->assertStringContainsString('Rimuovi foto</button>', $this->request('GET', self::BASE . 'vetrina')->body);
        $this->assertSaved($this->post('vetrina', ['action' => 'remove_photo']), 'vetrina');
        $this->assertSame('', $this->app()->settings()->fresh('hero_photo'));
        $this->assertSame('Via Roma 1, Milano', $this->app()->settings()->fresh('salon_address'), 'i testi restano');
        $this->assertFileDoesNotExist($this->dataDir() . '/uploads/' . $second);
    }

    public function test_settings_pages_and_redirects_use_a_non_empty_base_path(): void
    {
        $this->rebuildApp(['salon_name' => 'Salone Rosa'], [], '/sub/index.php');
        $this->useRenamingUploads();
        $this->loginAdmin(Role::Installer);
        $page = $this->request('GET', self::BASE . 'servizi')->body;
        $this->assertStringContainsString('action="/sub/admin/impostazioni/servizi"', $page);
        $this->assertStringContainsString('href="/sub/admin/impostazioni/operatori"', $page);
        $r = $this->post('servizi', $this->serviceData());
        $this->assertSame(302, $r->status);
        $this->assertSame('/sub/admin/impostazioni/servizi', $r->headers['Location']);

        $this->post('operatori', $this->operatorData(), ['photo' => $this->uploadPng()]);
        $photo = $this->rows("SELECT photo FROM operators WHERE name = 'Sara'")[0]['photo'];
        $this->assertStringContainsString('src="/sub/media/' . $photo . '"', $this->request('GET', self::BASE . 'operatori')->body);
    }
}
