<?php

declare(strict_types=1);

namespace BOA\API\Tests;

use BOA\API\RefetchGuard;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @author shimomo
 */
final class RefetchGuardTest extends TestCase
{
    /**
     * @param array $overrides
     * @return array
     */
    private static function race(array $overrides = []): array
    {
        return array_replace_recursive([
            'preview' => [
                'air_temperature' => 20,
                'racers' => [1 => ['exhibition_time' => 6.8]],
            ],
            'result' => [
                'racers' => [1 => ['place_number' => 2]],
                'payouts' => [
                    'win' => [['combination' => '1', 'amount' => 120]],
                    'place' => [],
                    'trifecta' => [],
                ],
            ],
        ], $overrides);
    }

    /**
     * @param array ...$races
     * @return array
     */
    private static function day(array ...$races): array
    {
        return ['programs' => ['stadiums' => [1 => ['races' => array_combine(range(1, count($races)), $races)]]]];
    }

    /**
     * @return void
     */
    #[Test]
    public function lostValuesIsEmptyWhenNewOnlyAddsKeys(): void
    {
        $old = self::day(self::race());
        $new = self::day(self::race([
            'preview' => ['racers' => [1 => ['propeller' => null, 'parts' => []]]],
            'result' => [
                'remarks' => null,
                'refunds' => [],
                'payouts' => ['win' => [['label' => null]]],
            ],
        ]));

        $this->assertSame([], RefetchGuard::lostValues($old, $new));
    }

    /**
     * @return void
     */
    #[Test]
    public function lostValuesReportsValueThatBecameNull(): void
    {
        $old = self::day(self::race());
        $new = self::day(self::race(['result' => ['racers' => [1 => ['place_number' => null]]]]));

        $this->assertSame(
            ['programs.stadiums.1.races.1.result.racers.1.place_number: 2 -> null'],
            RefetchGuard::lostValues($old, $new),
        );
    }

    /**
     * @return void
     */
    #[Test]
    public function lostValuesReportsMissingRace(): void
    {
        $old = self::day(self::race(), self::race());
        $new = self::day(self::race());

        $this->assertSame(
            ['programs.stadiums.1.races.2: missing'],
            RefetchGuard::lostValues($old, $new),
        );
    }

    /**
     * @return void
     */
    #[Test]
    public function lostValuesAllowsZeroPayoutAmountToBecomeNull(): void
    {
        $old = self::day(self::race());
        $old['programs']['stadiums'][1]['races'][1]['result']['payouts']['place'] = [
            ['combination' => '4', 'amount' => 380],
            ['combination' => '6', 'amount' => 0],
        ];
        $new = self::day(self::race());
        $new['programs']['stadiums'][1]['races'][1]['result']['payouts']['place'] = [
            ['combination' => '4', 'amount' => 380, 'label' => null],
            ['combination' => '6', 'amount' => null, 'label' => null],
        ];

        $this->assertSame([], RefetchGuard::lostValues($old, $new));
    }

    /**
     * @return void
     */
    #[Test]
    public function lostValuesReportsLostPayout(): void
    {
        $old = self::day(self::race());
        $old['programs']['stadiums'][1]['races'][1]['result']['payouts']['trifecta'] = [
            ['combination' => '1-2-3', 'amount' => 1230],
        ];
        $new = self::day(self::race());

        $this->assertSame(
            ['programs.stadiums.1.races.1.result.payouts.trifecta: 1-2-3=1230 missing'],
            RefetchGuard::lostValues($old, $new),
        );
    }

    /**
     * @return void
     */
    #[Test]
    public function lostValuesTreatsIntAndFloatAsEqual(): void
    {
        $old = self::day(self::race());
        $new = self::day(self::race());
        $new['programs']['stadiums'][1]['races'][1]['preview']['air_temperature'] = 20.0;

        $this->assertSame([], RefetchGuard::lostValues($old, $new));
    }
}
