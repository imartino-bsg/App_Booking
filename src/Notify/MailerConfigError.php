<?php

declare(strict_types=1);

namespace App\Notify;

use RuntimeException;

/** Configurazione SMTP inutilizzabile; il messaggio è in italiano e si può mostrare all'installatore. */
final class MailerConfigError extends RuntimeException
{
}
