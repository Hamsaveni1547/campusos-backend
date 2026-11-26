<?php

namespace App\Modules\AI\Support;

/**
 * Time left for AI work in this request. The gateway starts it; each provider call takes at most what is left (and
 * at most its own timeout), so a slow provider plus the fallback can never run past PHP's max_execution_time and
 * crash the request: the caller gets a clean "AI is busy" instead.
 */
final class AiBudget
{
    private static ?float $deadline = null;

    /** Below this, starting another provider call is pointless. */
    private const MINIMUM = 3;

    /**
     * Start a budget of `seconds`, never more than PHP allows this request (minus a margin to answer).
     */
    public static function start(int $seconds): void
    {
        $limit = (int) ini_get('max_execution_time');
        $usable = $limit > 0 ? max(self::MINIMUM, $limit - 5 - (int) (microtime(true) - (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true)))) : $seconds;

        self::$deadline = microtime(true) + min($seconds, $usable);
    }

    /**
     * Seconds the next provider call may take: its own cap, or less when the budget is running out.
     *
     * @throws AiUnavailable when too little time is left to try
     */
    public static function seconds(int $cap): int
    {
        if (self::$deadline === null) {
            return $cap;
        }

        $left = (int) floor(self::$deadline - microtime(true));

        if ($left < self::MINIMUM) {
            throw new AiUnavailable('Out of time for AI in this request.');
        }

        return min($cap, $left);
    }

    public static function clear(): void
    {
        self::$deadline = null;
    }
}
