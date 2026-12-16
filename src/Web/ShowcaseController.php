<?php

declare(strict_types=1);

namespace App\Web;

use App\Catalog\OperatorRepository;
use App\Catalog\ServiceRepository;
use App\Clock;
use App\Config\InstallConfig;
use App\Config\Settings;
use App\Customers\PhoneNumber;
use App\Http\Request;
use App\Http\Response;
use App\Schedule\ScheduleRepository;
use App\Support\Branding;
use App\Support\ItalianDate;
use App\View;

/** Pagina vetrina pubblica (GET /): il salone, i servizi, gli orari e i contatti. */
final class ShowcaseController
{
    private const DAYS = [1 => 'Lunedì', 2 => 'Martedì', 3 => 'Mercoledì', 4 => 'Giovedì', 5 => 'Venerdì', 6 => 'Sabato', 7 => 'Domenica'];
    private const CLOSURE_DAYS = 30;
    private const DESCRIPTION_LENGTH = 155;

    public function __construct(
        private readonly ServiceRepository $services,
        private readonly OperatorRepository $operators,
        private readonly ScheduleRepository $schedule,
        private readonly Settings $settings,
        private readonly InstallConfig $config,
        private readonly View $view,
        private readonly Branding $branding,
        private readonly Clock $clock,
        private readonly string $basePath,
    ) {
    }

    public function home(Request $r): Response
    {
        $s = $this->settings;
        $title = $this->branding->salonName() . ' – Prenota online';
        $description = trim($s->get('salon_description'));
        // Nella meta description niente a capo né spazi ripetuti; il taglio conta i caratteri, non i byte.
        $summary = trim(mb_substr((string) preg_replace('/\s+/u', ' ', $description), 0, self::DESCRIPTION_LENGTH));
        $hero = trim($s->get('hero_photo'));

        $meta = [['property', 'og:title', $title]];
        if ($summary !== '') {
            $meta[] = ['name', 'description', $summary];
            $meta[] = ['property', 'og:description', $summary];
        }
        $base = rtrim((string) $this->config->get('app.base_url', ''), '/');
        if ($hero !== '' && $base !== '') { // base_url comprende già l'eventuale sottocartella
            $meta[] = ['property', 'og:image', $base . '/media/' . rawurlencode($hero)];
        }

        $phone = PhoneNumber::normalize($s->get('salon_phone'));
        $whatsapp = PhoneNumber::normalize($s->get('salon_whatsapp'));
        $instagram = trim($s->get('instagram_url'));
        $address = trim($s->get('salon_address'));

        $content = $this->view->render('showcase/home', [
            'salonName' => $this->branding->salonName(),
            'heroUrl' => $hero === '' ? null : $this->basePath . '/media/' . rawurlencode($hero),
            'description' => $description,
            'categories' => $this->categories(),
            'team' => $this->team(),
            'hours' => $this->hours(),
            'closures' => $this->closures(),
            'address' => $address,
            'mapsUrl' => $address === '' ? null : 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($address),
            'phone' => trim($s->get('salon_phone')),
            'phoneUrl' => $phone === null ? null : 'tel:' . $phone,
            'whatsappUrl' => $whatsapp === null ? null : 'https://wa.me/' . PhoneNumber::digits($whatsapp),
            'instagramUrl' => str_starts_with($instagram, 'https://') ? $instagram : null,
            'legalName' => trim($s->get('legal_name')),
            'vatNumber' => trim($s->get('vat_number')),
        ]);

        return Response::html($this->view->render('layout/public', [
            'title' => $title,
            'content' => $content,
            'branding' => $this->branding,
            'meta' => $meta,
        ]));
    }

    /** @return array<string, list<array{name:string, price:?string, duration:string}>> */
    private function categories(): array
    {
        $out = [];
        foreach ($this->services->findActive() as $svc) {
            $out[$svc->category][] = [
                'name' => $svc->name,
                'price' => $svc->priceFromCents === null ? null : 'da ' . BookingController::euro($svc->priceFromCents) . ' €',
                'duration' => BookingController::duration($svc->durationMinutes),
            ];
        }

        return $out;
    }

    /** @return list<array{name:string, photoUrl:string}> solo gli operatori con foto */
    private function team(): array
    {
        $out = [];
        foreach ($this->operators->findActive() as $o) {
            if ($o->photo !== null && $o->photo !== '') {
                $out[] = ['name' => $o->name, 'photoUrl' => $this->basePath . '/media/' . rawurlencode($o->photo)];
            }
        }

        return $out;
    }

    /** @return list<array{day:string, text:string}> da lunedì a domenica */
    private function hours(): array
    {
        $byDay = [];
        foreach ($this->schedule->openingHours() as $range) {
            $byDay[$range->weekday][] = substr($range->start, 0, 5) . ' – ' . substr($range->end, 0, 5);
        }
        $out = [];
        foreach (self::DAYS as $n => $name) {
            $out[] = ['day' => $name, 'text' => isset($byDay[$n]) ? implode(' · ', $byDay[$n]) : 'Chiuso'];
        }

        return $out;
    }

    /**
     * "Chiuso <giorno>" o "Chiuso dal <giorno> al <giorno>" per giornate intere; con un orario che non è la
     * mezzanotte compaiono le ore ("dalle 14:00 alle 18:00"). La fine è esclusiva: mezzanotte appartiene al giorno dopo.
     */
    private static function closureText(\DateTimeImmutable $start, \DateTimeImmutable $end): string
    {
        $last = $end->modify('-1 second');
        $sameDay = $start->format('Y-m-d') === $last->format('Y-m-d');
        $wholeDays = $start->format('H:i') === '00:00' && $end->format('H:i') === '00:00';
        $endTime = $end->format('H:i') === '00:00' ? '24:00' : $end->format('H:i');
        if ($wholeDays) {
            return $sameDay
                ? 'Chiuso ' . ItalianDate::long($start)
                : 'Chiuso dal ' . ItalianDate::long($start) . ' al ' . ItalianDate::long($last);
        }
        if ($sameDay) {
            return 'Chiuso ' . ItalianDate::long($start) . ' dalle ' . $start->format('H:i') . ' alle ' . $endTime;
        }

        return 'Chiuso dal ' . ItalianDate::long($start) . ' alle ' . $start->format('H:i')
            . ' al ' . ItalianDate::long($last) . ' alle ' . $endTime;
    }

    /** @return list<array{text:string, reason:?string}> chiusure del salone nei prossimi 30 giorni */
    private function closures(): array
    {
        $from = $this->clock->now();
        $to = $from->modify('+' . self::CLOSURE_DAYS . ' days');
        $out = [];
        foreach ($this->schedule->closuresBetween($from, $to) as $c) {
            if ($c->operatorId !== null) {
                continue;
            }
            $out[] = [
                'text' => self::closureText($c->start, $c->end),
                'reason' => $c->reason === null || trim($c->reason) === '' ? null : trim($c->reason),
            ];
        }

        return $out;
    }
}
