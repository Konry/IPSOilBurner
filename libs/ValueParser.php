<?php

declare(strict_types=1);

/** Turns the text vcontrold returns into numbers, error entries and schedules. */
class OilBurnerValueParser
{
    /** "6.700000 Grad Celsius" -> 6.7, "1" -> 1.0, anything else -> null. */
    public static function Number(string $text): ?float
    {
        if (preg_match('/^\s*(-?\d+(?:\.\d+)?)/', $text, $m) !== 1) {
            return null;
        }
        return (float) $m[1];
    }

    /** First line of the reply, trimmed. */
    public static function Text(string $text): string
    {
        $lines = preg_split('/\R/', trim($text));
        return trim((string) ($lines[0] ?? ''));
    }

    /**
     * "2026-06-02T13:56:32+0100 Some message (0F)" -> time, code, text.
     * Returns null for an empty reply.
     */
    public static function ErrorEntry(string $text): ?array
    {
        $line = self::Text($text);
        if ($line === '') {
            return null;
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2}T\S+)\s+(.*?)\s*\(([0-9A-Fa-f]{2})\)\s*$/', $line, $m) === 1) {
            return ['time' => $m[1], 'code' => strtoupper($m[3]), 'text' => $m[2]];
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2}T\S+)\s+(.*)$/', $line, $m) === 1) {
            return ['time' => $m[1], 'code' => '', 'text' => $m[2]];
        }
        return ['time' => '', 'code' => '', 'text' => $line];
    }

    /**
     * Switching times, one line per slot:
     *   1:An:04:30  Aus:08:30
     *   2:An:--     Aus:--
     * Returns the used slots as list of ['on' => 'HH:MM', 'off' => 'HH:MM'].
     */
    public static function Schedule(string $text): array
    {
        $slots = [];
        foreach (preg_split('/\R/', trim($text)) as $line) {
            if (preg_match('/^\s*\d+\s*:\s*An\s*:\s*(\S+)\s+Aus\s*:\s*(\S+)\s*$/', $line, $m) !== 1) {
                continue;
            }
            if ($m[1] === '--' || $m[2] === '--') {
                continue;
            }
            $slots[] = ['on' => $m[1], 'off' => $m[2]];
        }
        return $slots;
    }
}
