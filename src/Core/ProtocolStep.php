<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * B25 (2.0): one step of a test plan and what the test found for it. The plan hangs at the revision (D-1396) or the hardware
 * category (Entwicklung §4, decided 26.12.); here only its result is kept, with the instruction copied, so a later change of
 * the plan leaves old protocols as they were.
 *
 * Kinds (Entwicklung §4): ok/not ok · measuring point target ± tolerance (5 V ± 0,25 V) · measured value without tolerance
 * (benchmark) · «Firmware aufspielen» with its version.
 */
final class ProtocolStep
{
    public const CHECK    = 'check';
    public const POINT    = 'point';
    public const MEASURE  = 'measure';
    public const FIRMWARE = 'firmware';

    public const KINDS = [self::CHECK, self::POINT, self::MEASURE, self::FIRMWARE];

    public function __construct(
        public readonly string $instruction,
        public readonly string $kind = self::CHECK,
        public readonly ?float $target = null,
        public readonly ?float $tolerance = null,
        public readonly int $unit = 0,
        public readonly string $firmware = '',
        public readonly ?bool $ok = null,
        public readonly ?float $value = null,
        public readonly string $version = '',
    ) {
    }

    /** The plan's step with what was found; the plan's own fields stay. */
    public function found(?bool $ok, ?float $value, string $version): self
    {
        return new self($this->instruction, $this->kind, $this->target, $this->tolerance, $this->unit, $this->firmware, $ok, $value, trim($version));
    }

    /**
     * Whether the step is passed: null while nothing is entered. A measuring point passes inside target ± tolerance (without a
     * tolerance: exactly the target); a measured value passes once it is there; a firmware step once a version is named; an
     * ok/not ok step by its tick. A tick «not ok» fails every kind.
     */
    public function passes(): ?bool
    {
        if ($this->ok === false) {
            return false;
        }

        return match ($this->kind) {
            self::POINT    => $this->value === null ? $this->ok : ($this->target === null ? true : abs($this->value - $this->target) <= ($this->tolerance ?? 0.0) + 1e-9),
            self::MEASURE  => $this->value === null ? $this->ok : true,
            self::FIRMWARE => $this->version === '' ? $this->ok : true,
            default        => $this->ok,
        };
    }

    /**
     * @param list<self> $steps
     * @return list<string> the instructions of the steps that failed
     */
    public static function failed(array $steps): array
    {
        return array_values(array_map(static fn (self $s): string => $s->instruction, array_filter($steps, static fn (self $s): bool => $s->passes() === false)));
    }

    /**
     * @param list<self> $steps
     * @return list<string> the instructions of the steps nothing was entered for
     */
    public static function open(array $steps): array
    {
        return array_values(array_map(static fn (self $s): string => $s->instruction, array_filter($steps, static fn (self $s): bool => $s->passes() === null)));
    }
}
