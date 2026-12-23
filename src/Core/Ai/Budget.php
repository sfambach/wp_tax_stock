<?php declare(strict_types=1);

namespace TaxmodStock\Core\Ai;

/**
 * Stage 1.6 (question 11, recommendation «Claude-API mit Monatsgrenze»): what an AI call costs and whether the month still has room.
 * Prices in euro per million tokens, as set; the month is the calendar month of the site.
 */
final class Budget
{
    /**
     * @param array{month?: string, euro?: float} $used what this month cost so far
     */
    public function __construct(private readonly float $limitEuro, private readonly array $used, private readonly string $month)
    {
    }

    public function spent(): float
    {
        return ($this->used['month'] ?? '') === $this->month ? (float) ($this->used['euro'] ?? 0.0) : 0.0;
    }

    public function allows(): bool
    {
        return $this->limitEuro > 0.0 && $this->spent() < $this->limitEuro;
    }

    public static function cost(int $inTokens, int $outTokens, float $inPerMillion, float $outPerMillion): float
    {
        return ($inTokens * $inPerMillion + $outTokens * $outPerMillion) / 1_000_000;
    }

    /** @return array{month: string, euro: float} the usage after a call of `$euro` */
    public function after(float $euro): array
    {
        return ['month' => $this->month, 'euro' => round($this->spent() + $euro, 6)];
    }
}
