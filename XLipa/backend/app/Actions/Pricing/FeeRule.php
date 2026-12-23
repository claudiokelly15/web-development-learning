<?php

declare(strict_types=1);

namespace App\Actions\Pricing;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

/** Provider-independent calculation only. No default tariff or posting authority. */
final readonly class FeeRule
{
    public function __construct(
        public string $version,
        public string $operation,
        public string $tier,
        public ?string $merchant,
        public int $effectiveFrom,
        public ?int $effectiveUntil,
        public string $percent,
        public int $fixedTzs,
        public ?int $minimumTzs,
        public ?int $maximumTzs,
        public RoundingMode $rounding,
    ) {
        if (trim($version) === '' || ! in_array($operation, ['transaction', 'withdrawal'], true)
            || ! in_array($tier, ['Starter', 'Business', 'Enterprise'], true)
            || ($merchant !== null && trim($merchant) === '')
            || ($effectiveUntil !== null && $effectiveUntil <= $effectiveFrom)
            || ! preg_match('/^(?:0|[1-9][0-9]*)(?:[.][0-9]+)?$/D', $percent)
            || $fixedTzs < 0 || ($minimumTzs ?? 0) < 0
            || ($maximumTzs !== null && $maximumTzs < ($minimumTzs ?? 0))) {
            throw new InvalidArgumentException('Invalid fee rule.');
        }
    }

    public function calculate(int $grossTzs): int
    {
        if ($grossTzs <= 0) {
            throw new InvalidArgumentException('A positive TZS amount is required.');
        }
        $fee = BigDecimal::of($this->percent)->multipliedBy($grossTzs)
            ->dividedByExact(100)->plus($this->fixedTzs)->toScale(0, $this->rounding);
        if ($this->maximumTzs !== null && $fee->isGreaterThan($this->maximumTzs)) {
            return $this->maximumTzs;
        }

        return max($this->minimumTzs ?? 0, $fee->toInt());
    }
}
