<?php

declare(strict_types=1);

namespace App\Notify;

use App\Booking\Appointment;
use App\Clock;
use App\Config\InstallConfig;
use App\Config\Settings;
use App\Support\Branding;
use App\Support\ItalianDate;
use App\SystemClock;
use App\View;

final class MessageFactory
{
    private readonly Clock $clock;

    private readonly Branding $branding;

    public function __construct(
        private readonly View $view,
        private readonly InstallConfig $config,
        private readonly Settings $settings,
        private readonly IcsGenerator $ics,
        ?Clock $clock = null,
    ) {
        $this->clock = $clock ?? new SystemClock($this->timezone());
        $this->branding = new Branding($config);
    }

    public function forCustomer(Kind $k, Appointment $a): ?Message
    {
        if (in_array($k, [Kind::SalonNewBooking, Kind::SalonCancellation], true)) {
            return null;
        }
        if (!$a->sendEmails || $a->customerEmail === null || trim($a->customerEmail) === '') {
            return null;
        }
        $salon = $this->salonName();
        $subject = match ($k) {
            Kind::BookingConfirmed => "Prenotazione confermata – {$salon}",
            Kind::Reminder => $this->isTomorrow($a) ? "Promemoria: domani da {$salon}" : "Promemoria appuntamento – {$salon}",
            Kind::CancelledByCustomer => "Prenotazione disdetta – {$salon}",
            Kind::ChangedBySalon => "Il tuo appuntamento è cambiato – {$salon}",
            Kind::CancelledBySalon => "Appuntamento annullato – {$salon}",
        };
        $attachments = [];
        if ($k === Kind::BookingConfirmed) {
            $attachments[] = [
                'name' => 'appuntamento.ics',
                'content' => $this->ics->forAppointment(
                    $a,
                    $salon,
                    $this->settings->get('salon_address'),
                    $this->domain(),
                    $this->timezone()
                ),
                'mime' => IcsGenerator::MIME,
            ];
        }

        return $this->build($k, $a, new Recipient($a->customerName, trim($a->customerEmail), $a->customerPhone), $subject, $attachments);
    }

    public function forSalon(Kind $k, Appointment $a): ?Message
    {
        $subject = match ($k) {
            Kind::SalonNewBooking => 'Nuova prenotazione online: ',
            Kind::SalonCancellation => 'Disdetta online: ',
            default => null,
        };
        if ($subject === null) {
            return null;
        }
        $email = trim($this->settings->get('salon_email'));
        if ($email === '') {
            $email = trim((string) $this->config->get('smtp.from_email', ''));
        }
        $subject .= sprintf('%s %s %s', $a->customerName, ItalianDate::short($a->start), ItalianDate::time($a->start));

        return $this->build($k, $a, new Recipient($this->salonName(), $email, null), $subject, []);
    }

    /** @param list<array{name:string,content:string,mime:string,cid?:string}> $attachments */
    private function build(Kind $k, Appointment $a, Recipient $to, string $subject, array $attachments): Message
    {
        $data = [
            'salonName' => $this->salonName(),
            'color' => $this->color(),
            'customerName' => $a->customerName,
            'customerPhone' => $a->customerPhone,
            'dateLong' => ItalianDate::long($a->start),
            'time' => ItalianDate::time($a->start),
            'services' => array_map(static fn ($s) => $s->name, $a->services),
            'address' => $this->settings->get('salon_address'),
            'salonPhone' => $this->settings->get('salon_phone'),
            'accountUrl' => rtrim((string) $this->config->get('app.base_url', ''), '/') . '/account',
            'source' => $a->source,
        ];
        $logo = $this->branding->emailLogo();
        if ($logo !== null) {
            $attachments[] = $logo;
        }
        $body = $this->view->render('email/' . $k->value, $data);
        $html = $this->view->render('email/layout', $data + ['title' => $subject, 'body' => $body, 'logoCid' => $logo['cid'] ?? null]);

        return new Message($k, $to, $subject, $html, self::toText($body), $attachments);
    }

    private static function toText(string $html): string
    {
        $t = preg_replace('~<\s*(br|/p|/tr|/h[1-6]|/li)\b[^>]*>~i', "\n", $html);
        $t = preg_replace('~</t[dh]>~i', ' ', $t);
        $t = html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $t = preg_replace('/[ \t]+/', ' ', $t);
        $t = preg_replace('/ ?\n ?/', "\n", $t);

        return trim(preg_replace("/\n{3,}/", "\n\n", $t)) . "\n";
    }

    private function isTomorrow(Appointment $a): bool
    {
        $tomorrow = $this->clock->now()->setTimezone($a->start->getTimezone())->modify('+1 day');

        return $tomorrow->format('Y-m-d') === $a->start->format('Y-m-d');
    }

    private function salonName(): string
    {
        return $this->branding->salonName();
    }

    private function color(): string
    {
        return $this->branding->primaryColor();
    }

    private function timezone(): string
    {
        return (string) $this->config->get('app.timezone', 'Europe/Rome');
    }

    private function domain(): string
    {
        $host = parse_url((string) $this->config->get('app.base_url', ''), PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : 'localhost';
    }
}
