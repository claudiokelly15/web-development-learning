<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Actions\Pricing\FeeQuote;
use App\Actions\Pricing\FeeRule;
use Brick\Math\Exception\RoundingNecessaryException;
use Brick\Math\RoundingMode;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FeeQuoteTest extends TestCase
{
    private function rule(array $changes = []): FeeRule
    {
        return new FeeRule(...array_replace([
            'version' => 'fixture-a', 'operation' => 'transaction', 'tier' => 'Starter',
            'merchant' => null, 'effectiveFrom' => 100, 'effectiveUntil' => 200,
            'percent' => '0', 'fixedTzs' => 0, 'minimumTzs' => null,
            'maximumTzs' => null, 'rounding' => RoundingMode::Unnecessary,
        ], $changes));
    }

    public function test_exact_tzs_and_explicit_rounding(): void
    {
        self::assertSame(13, $this->rule(['fixedTzs' => 13])->calculate(100));
        self::assertSame(25, $this->rule(['percent' => '0.125'])->calculate(20000));
        self::assertSame(28, $this->rule(['percent' => '0.125', 'fixedTzs' => 3])->calculate(20000));
        self::assertSame(2, $this->rule(['percent' => '1', 'fixedTzs' => 1, 'rounding' => RoundingMode::HalfEven])->calculate(50));
        self::assertSame(9, $this->rule(['minimumTzs' => 9])->calculate(100));
        self::assertSame(7, $this->rule(['maximumTzs' => 7, 'percent' => '100', 'fixedTzs' => 1])->calculate(PHP_INT_MAX));
        self::assertSame(PHP_INT_MAX, $this->rule(['percent' => '100'])->calculate(PHP_INT_MAX));
        $this->expectException(RoundingNecessaryException::class);
        $this->rule(['percent' => '0.1'])->calculate(1);
    }

    public function test_merchant_and_effective_version_are_bound_to_quote(): void
    {
        $base = $this->rule();
        $override = $this->rule(['merchant' => 'one', 'version' => 'fixture-b', 'fixedTzs' => 1]);
        $next = $this->rule(['version' => 'fixture-c', 'effectiveFrom' => 200, 'effectiveUntil' => null]);
        $quote = FeeQuote::select('one', 'Starter', 'transaction', 100, 50, $override, $base);
        self::assertSame($override, $quote->rule);
        self::assertSame(1, $quote->feeTzs);
        self::assertSame($base, FeeQuote::select('two', 'Starter', 'transaction', 199, 50, $override, $base)->rule);
        self::assertSame($next, FeeQuote::select('one', 'Starter', 'transaction', 200, 50, $base, $override, $next)->rule);
        $this->expectException(\Error::class);
        $quote->feeTzs = 9;
    }

    public static function invalid(): iterable
    {
        foreach (['1e2', '-1', '1%', ' 1', '01', '0.'] as $percent) {
            yield [['percent' => $percent]];
        }
        yield [['operation' => 'notification']];
        yield [['minimumTzs' => 8, 'maximumTzs' => 7]];
        yield [['effectiveUntil' => 100]];
        yield [['fixedTzs' => -1]];
    }

    #[DataProvider('invalid')]
    public function test_rejects_invalid_terms(array $changes): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->rule($changes);
    }

    public function test_no_cross_operation_fallback(): void
    {
        $rule = $this->rule(['tier' => 'Enterprise', 'operation' => 'withdrawal']);
        self::assertSame($rule, FeeQuote::select('one', 'Enterprise', 'withdrawal', 100, 20, $rule)->rule);
        $this->expectException(DomainException::class);
        FeeQuote::select('one', 'Enterprise', 'transaction', 100, 20, $rule);
    }

    public function test_ambiguous_rules_deny(): void
    {
        $this->expectException(DomainException::class);
        FeeQuote::select('one', 'Starter', 'transaction', 150, 20, $this->rule(), $this->rule());
    }
}
