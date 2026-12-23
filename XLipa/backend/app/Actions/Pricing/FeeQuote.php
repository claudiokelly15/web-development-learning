<?php

declare(strict_types=1);

namespace App\Actions\Pricing;

use DomainException;

/** Immutable calculation inputs and result. No inference about who bears provider costs. */
final readonly class FeeQuote
{
    public int $feeTzs;

    private function __construct(
        public FeeRule $rule,
        public string $merchant,
        public int $at,
        public int $grossTzs,
    ) {
        $this->feeTzs = $rule->calculate($grossTzs);
    }

    public static function select(
        string $merchant,
        string $tier,
        string $operation,
        int $at,
        int $grossTzs,
        FeeRule ...$rules,
    ): self {
        if (trim($merchant) === '') {
            throw new DomainException('Merchant required.');
        }
        $matches = [];
        foreach ($rules as $rule) {
            if ($rule->operation !== $operation || $rule->tier !== $tier
                || ($rule->merchant !== null && $rule->merchant !== $merchant)
                || $at < $rule->effectiveFrom
                || ($rule->effectiveUntil !== null && $at >= $rule->effectiveUntil)) {
                continue;
            }
            $scope = $rule->merchant === null ? 'tier' : 'merchant';
            if (isset($matches[$scope])) {
                throw new DomainException('Overlapping active fee rules.');
            }
            $matches[$scope] = $rule;
        }
        $selected = $matches['merchant'] ?? $matches['tier'] ?? throw new DomainException('No active fee rule.');

        return new self($selected, $merchant, $at, $grossTzs);
    }
}
