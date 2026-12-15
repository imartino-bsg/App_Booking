<?php

declare(strict_types=1);

namespace App\Notify;

enum Kind: string
{
    case BookingConfirmed = 'booking_confirmed';
    case Reminder = 'reminder';
    case CancelledByCustomer = 'cancelled_by_customer';
    case ChangedBySalon = 'changed_by_salon';
    case CancelledBySalon = 'cancelled_by_salon';
    case SalonNewBooking = 'salon_new_booking';
    case SalonCancellation = 'salon_cancellation';
}
