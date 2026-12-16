<?php

declare(strict_types=1);

namespace App\Config;

use RuntimeException;

/** InstallConfig::writeNew: il file di configurazione esiste già (un'altra installazione è appena finita). */
final class ConfigExists extends RuntimeException
{
}
