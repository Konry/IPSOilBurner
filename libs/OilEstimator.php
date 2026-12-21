<?php

declare(strict_types=1);

/**
 * Estimates oil consumption from the burner hour counters.
 *
 * litres = hours in stage 1 only * flow of stage 1 + hours in stage 2 * flow of stage 2
 *
 * Some controllers keep the stage 1 counter running while stage 2 is on. Then the time in
 * stage 1 only is "stage 1 hours - stage 2 hours" ($stage2Included).
 *
 * The counters only ever grow, so the estimate stays exact over downtime of the module:
 * every step looks at the difference to the last reading. A counter that goes backwards
 * (reset) or grows faster than real time allows (read error) restarts the baseline
 * and adds nothing.
 */
class OilBurnerEstimator
{
    /** The controller counts in float32, a few seconds of rounding must not look like a jump. */
    private const TOLERANCE_HOURS = 0.01;

    /**
     * @param array|null $state previous state ['h1', 'h2', 'time'] or null for the first reading
     * @param float $flow1 fuel flow in l/h while stage 1 runs
     * @param float $flow2 fuel flow in l/h while stage 2 runs (the whole flow, not the extra)
     * @param bool $stage2Included true when the stage 1 counter keeps running during stage 2
     * @return array{state: array, litres: float, note: string}
     */
    public static function Step(?array $state, float $hours1, float $hours2, int $now, float $flow1, float $flow2, bool $stage2Included = false): array
    {
        $fresh = ['h1' => $hours1, 'h2' => $hours2, 'time' => $now];

        if ($state === null || !isset($state['h1'], $state['h2'], $state['time'])) {
            return ['state' => $fresh, 'litres' => 0.0, 'note' => 'baseline'];
        }

        $delta1 = $hours1 - (float) $state['h1'];
        $delta2 = $hours2 - (float) $state['h2'];
        $elapsedHours = max(0, $now - (int) $state['time']) / 3600;

        if ($delta1 < -1.0E-6 || $delta2 < -1.0E-6) {
            return ['state' => $fresh, 'litres' => 0.0, 'note' => 'counter went backwards'];
        }
        if ($delta1 > $elapsedHours + self::TOLERANCE_HOURS || $delta2 > $elapsedHours + self::TOLERANCE_HOURS) {
            return ['state' => $fresh, 'litres' => 0.0, 'note' => 'counter grew faster than time allows'];
        }

        $delta2 = max(0.0, $delta2);
        $stage1Only = max(0.0, $stage2Included ? $delta1 - $delta2 : $delta1);

        return [
            'state' => $fresh,
            'litres' => $stage1Only * max(0.0, $flow1) + $delta2 * max(0.0, $flow2),
            'note' => 'ok',
        ];
    }
}
