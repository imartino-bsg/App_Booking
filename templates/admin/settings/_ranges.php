<?php
/** @var string $namePrefix es. "ranges" o "shifts[2]" */
/** @var array<int, mixed> $rows fasce già impostate (WeeklyRange o array start/end) */
$norm = [];
foreach ($rows as $row) {
    $norm[] = is_array($row)
        ? ['start' => (string) ($row['start'] ?? ''), 'end' => (string) ($row['end'] ?? '')]
        : ['start' => $row->start, 'end' => $row->end];
}
?>
<div class="ranges">
<?php for ($i = 0; $i < $maxRanges; $i++):
    $start = $norm[$i]['start'] ?? '';
    $end = $norm[$i]['end'] ?? '';
?>
    <span class="range">
        <input type="time" name="<?= $e($namePrefix) ?>[<?= $i ?>][start]" value="<?= $e($start) ?>" aria-label="Inizio fascia <?= $i + 1 ?>">
        <span aria-hidden="true">–</span>
        <input type="time" name="<?= $e($namePrefix) ?>[<?= $i ?>][end]" value="<?= $e($end) ?>" aria-label="Fine fascia <?= $i + 1 ?>">
    </span>
<?php endfor; ?>
</div>
