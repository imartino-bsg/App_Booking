<?php

declare(strict_types=1);

namespace App\Notify;

use App\Booking\Appointment;
use App\Customers\PhoneNumber;
use App\Support\ItalianDate;

final class WhatsAppLink
{
    public static function reminder(Appointment $a, string $salonName): ?string
    {
        if ($a->customerPhone === null || $a->customerPhone === '') {
            return null;
        }
        $phone = PhoneNumber::normalize($a->customerPhone);
        if ($phone === null) {
            return null;
        }
        $services = implode(', ', array_map(static fn ($s) => $s->name, $a->services));
        $text = sprintf(
            "Ciao %s, ti ricordiamo l'appuntamento da %s %s alle %s (%s). A presto!",
            $a->customerName,
            $salonName,
            ItalianDate::long($a->start),
            ItalianDate::time($a->start),
            $services
        );

        return 'https://wa.me/' . PhoneNumber::digits($phone) . '?text=' . rawurlencode($text);
    }
}
