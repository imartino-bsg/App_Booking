<?php

declare(strict_types=1);

namespace App\Web;

use App\Catalog\Operator;
use App\Catalog\OperatorRepository;
use App\Catalog\Service;
use App\Catalog\ServiceRepository;

/**
 * Valida la scelta di servizi e operatore arrivata dal cliente (API e form di prenotazione):
 * servizi esistenti e attivi, operatore "any" oppure un operatore attivo capace di tutti i servizi.
 */
final class CatalogSelection
{
    private const MAX_SERVICES = 20;

    public function __construct(
        private readonly ServiceRepository $services,
        private readonly OperatorRepository $operators,
    ) {
    }

    /**
     * @param array<mixed> $rawServiceIds
     * @return array{services: list<Service>, operatorId: ?int, candidateIds: list<int>}|null
     *         null se la scelta non è valida; candidateIds = operatori su cui cercare gli orari
     */
    public function resolve(array $rawServiceIds, mixed $rawOperator): ?array
    {
        $ids = [];
        foreach ($rawServiceIds as $raw) {
            if (!is_string($raw) && !is_int($raw)) {
                return null;
            }
            $raw = trim((string) $raw);
            if (preg_match('/^[1-9]\d{0,9}$/', $raw) !== 1) {
                return null;
            }
            $ids[(int) $raw] = (int) $raw;
        }
        $ids = array_values($ids);
        // Mai findCapableOf([]): restituirebbe tutti gli operatori.
        if ($ids === [] || count($ids) > self::MAX_SERVICES) {
            return null;
        }

        $found = $this->services->findByIds($ids);
        $services = [];
        foreach ($ids as $id) {
            if (!isset($found[$id]) || !$found[$id]->active) {
                return null;
            }
            $services[] = $found[$id];
        }

        $capable = array_map(static fn (Operator $o): int => (int) $o->id, $this->operators->findCapableOf($ids));
        if ($rawOperator === 'any') {
            return ['services' => $services, 'operatorId' => null, 'candidateIds' => $capable];
        }
        if (!is_string($rawOperator) || preg_match('/^[1-9]\d{0,9}$/', $rawOperator) !== 1) {
            return null;
        }
        $operatorId = (int) $rawOperator;
        if (!in_array($operatorId, $capable, true)) {
            return null;
        }

        return ['services' => $services, 'operatorId' => $operatorId, 'candidateIds' => [$operatorId]];
    }

    /** @param list<Service> $services */
    public static function totalMinutes(array $services): int
    {
        return array_sum(array_map(static fn (Service $s): int => $s->durationMinutes, $services));
    }
}
