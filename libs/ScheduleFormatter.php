<?php

declare(strict_types=1);

/** Turns the schedule structure into text and an HTML table that people can read. */
class OilBurnerScheduleFormatter
{
    private const CIRCUIT_NAMES = [
        'heating1' => 'Heating circuit 1',
        'heating2' => 'Heating circuit 2',
        'dhw' => 'Hot water',
        'circulation' => 'Circulation',
    ];

    /**
     * @param array $schedules ['heating1' => ['Mon' => [['on' => '06:50', 'off' => '08:00'], ...], ...], ...]
     */
    public static function Text(array $schedules): string
    {
        $lines = [];
        foreach (self::Days($schedules) as $day) {
            $lines[] = $day;
            foreach (self::CIRCUIT_NAMES as $key => $name) {
                if (!isset($schedules[$key])) {
                    continue;
                }
                $lines[] = '  ' . $name . ': ' . self::Slots($schedules[$key][$day] ?? []);
            }
        }
        return implode("\n", $lines);
    }

    public static function Html(array $schedules): string
    {
        $cell = 'style="padding:2px 10px;text-align:left;vertical-align:top;border-bottom:1px solid #8885"';
        $html = '<table style="border-collapse:collapse"><tr><th ' . $cell . '></th>';
        foreach (self::CIRCUIT_NAMES as $key => $name) {
            if (isset($schedules[$key])) {
                $html .= '<th ' . $cell . '>' . $name . '</th>';
            }
        }
        $html .= '</tr>';
        foreach (self::Days($schedules) as $day) {
            $html .= '<tr><td ' . $cell . '><b>' . $day . '</b></td>';
            foreach (self::CIRCUIT_NAMES as $key => $name) {
                if (isset($schedules[$key])) {
                    $html .= '<td ' . $cell . '>' . str_replace(', ', '<br>', self::Slots($schedules[$key][$day] ?? [])) . '</td>';
                }
            }
            $html .= '</tr>';
        }
        return $html . '</table>';
    }

    /** @return string[] */
    private static function Days(array $schedules): array
    {
        foreach ($schedules as $circuit) {
            return array_keys($circuit);
        }
        return [];
    }

    /** "06:50-08:00, 17:30-22:00", sorted by start time, "-" when nothing is switched on. */
    private static function Slots(array $slots): string
    {
        if (count($slots) === 0) {
            return '-';
        }
        usort($slots, function ($a, $b) {
            return strcmp($a['on'], $b['on']);
        });
        $parts = [];
        foreach ($slots as $slot) {
            $parts[] = $slot['on'] . '-' . $slot['off'];
        }
        return implode(', ', $parts);
    }
}
