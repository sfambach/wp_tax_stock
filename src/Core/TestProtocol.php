<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * B25 / INF-128 (2.0): every test is a protocol of its own at the lot — date, result, finding, the build order it belongs to and
 * the result of each step — so a test after rework adds one and the earlier one stays (D-1304 «mehrere je Posten»). The lot's
 * «Zustand», «Getestet am» and «Testbefund» stay the current state as before (D-1342); the protocol is the history beside it.
 *
 * Nothing is written while the model has no protocol (roles missing): the test works as before.
 *
 * ```mermaid
 * flowchart LR
 *   T["test result"] --> Z["lot: Zustand · Getestet am · Testbefund (current)"]
 *   T --> P["lot › Prüfprotokolle: + one protocol"]
 *   P --> S["› Prüfergebnisse: one per step (Anweisung, ok, Messwert, Einheit, Firmware)"]
 * ```
 */
final class TestProtocol
{
    private int $refs = 0;

    public function __construct(private readonly Structure $structure)
    {
    }

    /** Whether the model keeps protocols at all. */
    public function isConfigured(): bool
    {
        $s = $this->structure;

        return $s->hasNode('test_protocol') && $s->hasField('lot_protocols') && $s->hasField('protocol_date') && $s->hasField('protocol_result');
    }

    /** Whether the model keeps the step results of a protocol too. */
    public function keepsSteps(): bool
    {
        $s = $this->structure;

        return $this->isConfigured() && $s->hasNode('test_protocol_step') && $s->hasField('protocol_steps') && $s->hasField('step_instruction');
    }

    /**
     * The changes that add one protocol to the lot; [] while the model keeps none, or for «back to test» (no result, no test).
     *
     * The protocol and its step results are records of their own, the lot and the protocol point at them (aggregation): a list
     * of parts written whole would need {part key: {inner field: value}}, nested twice (CI check 26.12.). An aggregation is
     * written whole, so the lot's earlier protocols go first.
     *
     * @param list<ProtocolStep> $steps
     * @param list<int>          $held  the protocols the lot holds already
     * @return list<array<string, mixed>>
     */
    public function changes(int $lot, ?TestResult $result, string $note, string $date, int $order = 0, array $steps = [], array $held = []): array
    {
        $s = $this->structure;

        if ($result === null || ! $this->isConfigured() || ! $s->hasValue($result->value)) {
            return [];
        }

        $ref     = 'tp' . $lot . '_' . (++$this->refs);
        $values  = [
            (string) $s->field('protocol_date')   => substr($date, 0, 10),
            (string) $s->field('protocol_result') => (string) $s->value($result->value),
        ];

        if ($s->hasField('protocol_note') && trim($note) !== '') {
            $values[(string) $s->field('protocol_note')] = trim($note);
        }

        if ($s->hasField('protocol_order') && $order > 0) {
            $values[(string) $s->field('protocol_order')] = (string) $order;
        }

        $changes = [
            ['op' => 'create_record', 'ref' => $ref, 'node' => $s->node('test_protocol')],
            ['op' => 'set_values', 'record' => '@' . $ref, 'values' => $values],
        ];
        $parts   = [];

        foreach ($this->keepsSteps() ? $steps : [] as $step) {
            $part    = $ref . 's' . count($parts);
            $parts[] = '@' . $part;
            $changes[] = ['op' => 'create_record', 'ref' => $part, 'node' => $s->node('test_protocol_step')];
            $changes[] = ['op' => 'set_values', 'record' => '@' . $part, 'values' => $this->stepValues($step)];
        }

        if ($parts !== []) {
            $changes[] = ['op' => 'set_values', 'record' => '@' . $ref, 'values' => [(string) $s->field('protocol_steps') => ['values' => $parts]]];
        }

        $changes[] = ['op' => 'set_values', 'record' => (string) $lot, 'values' => [
            (string) $s->field('lot_protocols') => ['values' => [...array_map('strval', $held), '@' . $ref]],
        ]];

        return $changes;
    }

    /** @return array<string, string> */
    private function stepValues(ProtocolStep $step): array
    {
        $s      = $this->structure;
        $values = [(string) $s->field('step_instruction') => $step->instruction];
        $passes = $step->passes();

        if ($s->hasField('step_ok') && $passes !== null && $s->hasValue($passes ? TestResult::Ok->value : TestResult::Defect->value)) {
            $values[(string) $s->field('step_ok')] = (string) $s->value($passes ? TestResult::Ok->value : TestResult::Defect->value);
        }

        if ($s->hasField('step_value') && $step->value !== null) {
            $values[(string) $s->field('step_value')] = self::number($step->value);
        }

        if ($s->hasField('step_unit') && $step->unit > 0) {
            $values[(string) $s->field('step_unit')] = (string) $step->unit;
        }

        if ($s->hasField('step_firmware') && $step->version !== '') {
            $values[(string) $s->field('step_firmware')] = $step->version;
        }

        return $values;
    }

    /** A measured value as the model stores numbers: a point, no thousands, no trailing zeros. */
    private static function number(float $value): string
    {
        $text = rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');

        return $text === '-0' ? '0' : $text;
    }

    /**
     * The protocols of lots as stored, oldest first; the result as {@see TestResult}, a step's ok as true/false/null.
     *
     * @param array<int, list<int>> $protocolsOfLot lot → its protocol records
     * @param Table                 $protocols      the protocol records
     * @param Table                 $steps          their step records
     * @return array<int, list<array{id: int, date: string, result: ?TestResult, note: string, order: int, steps: list<array{instruction: string, ok: ?bool, value: ?float, unit: int, firmware: string}>}>>
     */
    public function read(array $protocolsOfLot, Table $protocols, Table $steps): array
    {
        $s    = $this->structure;
        $text = static fn (Table $t, int $id, string $key): string => $s->hasField($key) ? trim((string) ($t->first($id, $s->field($key)) ?? '')) : '';
        $out  = [];

        foreach ($protocolsOfLot as $lot => $ids) {
            $rows = [];

            foreach ($ids as $id) {
                $list = [];

                foreach ($s->hasField('protocol_steps') ? $protocols->all($id, $s->field('protocol_steps')) : [] as $step) {
                    $ok     = TestResult::ofValue($s, $text($steps, (int) $step, 'step_ok'));
                    $value  = $text($steps, (int) $step, 'step_value');
                    $list[] = [
                        'instruction' => $text($steps, (int) $step, 'step_instruction'),
                        'ok'          => $ok === null ? null : $ok === TestResult::Ok,
                        'value'       => $value === '' ? null : (float) $value,
                        'unit'        => (int) $text($steps, (int) $step, 'step_unit'),
                        'firmware'    => $text($steps, (int) $step, 'step_firmware'),
                    ];
                }

                $rows[] = [
                    'id'     => $id,
                    'date'   => substr($text($protocols, $id, 'protocol_date'), 0, 10),
                    'result' => TestResult::ofValue($s, $text($protocols, $id, 'protocol_result')),
                    'note'   => $text($protocols, $id, 'protocol_note'),
                    'order'  => (int) $text($protocols, $id, 'protocol_order'),
                    'steps'  => $list,
                ];
            }

            usort($rows, static fn (array $a, array $b): int => [$a['date'], $a['id']] <=> [$b['date'], $b['id']]);
            $out[$lot] = $rows;
        }

        return $out;
    }

    /**
     * B25 «Erstmuster»: of the lots of one material, the one tested first — the first article of its revision. Derived, never
     * stored: the earliest protocol (date, then record), so it stays the same when later pieces are tested.
     *
     * @param array<int, list<array{id: int, date: string}>> $protocols lot → its protocols
     */
    public static function firstArticle(array $protocols): ?int
    {
        $best = null;
        $lot  = null;

        foreach ($protocols as $candidate => $rows) {
            foreach ($rows as $row) {
                $key = [$row['date'], $row['id']];

                if ($row['date'] !== '' && ($best === null || $key < $best)) {
                    $best = $key;
                    $lot  = (int) $candidate;
                }
            }
        }

        return $lot;
    }
}
