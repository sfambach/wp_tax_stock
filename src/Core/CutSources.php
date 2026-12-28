<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * D-1328 (D9): which longer strips in stock a missing strip can be cut from — same kind, more poles.
 *
 * «Same kind» is the same node (Stiftleiste or Buchsenleiste), the same rows (none = 1), the same pitch, the same
 * orientation and the same Bauform (so a plain strip never stands in for a stacking one). A strip without a pitch or an
 * orientation is never matched: better no proposal than a wrong cut. D-1724 (e2e 06.12.): the same «Kontaktart» too — a
 * Rundkontakt strip is never cut for a Vierkantstift or Federkontakt piece; a piece naming none takes any (Stefan 28.12.). A piece of more rows may also come from single
 * strips of the same kind (2×4 from 2 × 1×4, cut from 1×40): such a source carries `single` = the rows it takes per piece.
 *
 * ```mermaid
 * flowchart LR
 *   W["fehlt: 1×8, 2,54, gerade"] --> K{"gleiche Art?"}
 *   L["Bestand: 1×40, 2,54, gerade"] --> K
 *   K -- "mehr Pole" --> V["Vorschlag: aus 1×40 ablängen"]
 * ```
 */
final class CutSources
{
    /**
     * @param array<int, string|null> $kinds thing → its kind key, null where it lacks pitch or orientation
     * @param array<int, int>         $poles thing → its number of poles
     * @param array<int, mixed>       $contacts thing → its Kontaktart, null for none
     * @param array<int, int>         $rows  thing → its rows (none = 1)
     * @param array<int, string|null> $loose thing → its kind key without rows ({@see kindOf()} with none), for 2 × 1×N
     */
    public function __construct(
        private readonly array $kinds,
        private readonly array $poles,
        private readonly array $contacts = [],
        private readonly array $rows = [],
        private readonly array $loose = []
    ) {
    }

    /**
     * D-1724 with Stefan 28.12. («wieder was Generisches»): a strip is cut only from one of its own «Kontaktart»; a piece that names
     * none (a generic «Buchsenleiste 1×10» on a bill) asks for none, so any kind may give it — the cut then makes the length of the
     * source's kind ({@see self::lengthKey()}), never a generic piece. A source without a kind never gives a piece that names one.
     */
    public static function contactFits(mixed $wanted, mixed $source): bool
    {
        $wanted = self::contactOf($wanted);

        return $wanted === '' || $wanted === self::contactOf($source);
    }

    /** The key a length of a strip is found under: its kind and its «Kontaktart» — a Federkontakt rest never becomes a Rundkontakt one. */
    public static function lengthKey(?string $kind, mixed $contact): string
    {
        return (string) $kind . "\x1F" . self::contactOf($contact);
    }

    private static function contactOf(mixed $contact): string
    {
        return is_scalar($contact) ? trim((string) $contact) : '';
    }

    /**
     * The kind key of a strip: node, rows, pitch, orientation, Bauform; null without pitch or orientation.
     *
     * @param string|null $rows  the rows' unit value as a canonical string, null for none
     * @param string|null $pitch the pitch's unit value as a canonical string
     */
    public static function kindOf(int $node, ?string $rows, ?string $pitch, ?string $orientation, ?string $form): ?string
    {
        if ($pitch === null || $pitch === '' || $orientation === null || $orientation === '') {
            return null;
        }

        return implode('|', [$node, $rows === null || $rows === '' ? '1' : $rows, $pitch, $orientation, $form ?? '']);
    }

    /**
     * @param array<int, float>                     $wanted thing → missing pieces
     * @param array<int, array<int, array<int, float>>> $stock  thing → lot → place → what lies there
     * @param array<int, int>                           $loss   source thing → pins lost per cut
     * @return array<int, list<array{thing: int, pins: int, lot: int, place: int, left: float, single: int, gives: int}>> `single` > 0: single strips,
     *         that many per piece; `gives`: the pieces the lot's whole strips there give
     */
    public function for(array $wanted, array $stock, int $except = 0, array $loss = []): array
    {
        $out = [];

        foreach ($wanted as $thing => $pieces) {
            $kind = $this->kinds[$thing] ?? null;
            $need = $this->poles[$thing] ?? 0;

            if ($kind === null || $need < 1 || $pieces <= 0) {
                continue;
            }

            $rows    = max(1, $this->rows[$thing] ?? 1);
            $columns = $rows > 1 && $need % $rows === 0 ? intdiv($need, $rows) : 0;
            $single  = $columns > 0 ? ($this->loose[$thing] ?? null) : null;

            foreach ($stock as $source => $lots) {
                if ($source === $thing || ! self::contactFits($this->contacts[$thing] ?? null, $this->contacts[$source] ?? null)) {
                    continue;
                }

                $same = ($this->kinds[$source] ?? null) === $kind && ($this->poles[$source] ?? 0) > $need;
                $one  = ! $same && $single !== null && ($this->rows[$source] ?? 1) === 1 && ($this->loose[$source] ?? null) === $single && ($this->poles[$source] ?? 0) >= $columns;

                if (! $same && ! $one) {
                    continue;
                }

                foreach ($lots as $lot => $places) {
                    foreach ($places as $place => $left) {
                        // D-1724 (e2e 06.12.): single strips only where they give one whole piece (2×6 never from one 1×8).
                        $enough = ! $one || intdiv($this->poles[$source], $columns) * (int) floor($left + 1e-9) >= $rows;

                        if ($left > 1e-9 && $enough && ($except === 0 || $place !== $except)) {
                            // E33 (e2e 12.12.): how many pieces this lot gives here, so a cut asks no more of it than it has.
                            $strips = (int) floor($left + 1e-9);
                            $cut    = max(0, (int) ($loss[$source] ?? 0));
                            $gives  = $one
                                ? intdiv(intdiv($this->poles[$source], $columns) * $strips, $rows)
                                : intdiv($this->poles[$source] + $cut, $need + $cut) * $strips;
                            $out[$thing][] = ['thing' => $source, 'pins' => $this->poles[$source], 'lot' => $lot, 'place' => $place, 'left' => $left, 'single' => $one ? $rows : 0, 'gives' => $gives];
                        }
                    }
                }
            }

            if (isset($out[$thing])) {
                // The shortest strip that is long enough first: least waste.
                usort($out[$thing], static fn (array $a, array $b): int => [$a['pins'], -$a['left']] <=> [$b['pins'], -$b['left']]);
            }
        }

        return $out;
    }
}
