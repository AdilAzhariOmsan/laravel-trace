<?php

declare(strict_types=1);

namespace AdilAzhari\LaravelTrace\Storage;

use Closure;
use Throwable;

/**
 * Suppresses a database recorder's writes for a fixed window after a
 * swallowed persistence failure, so an outage costs one failed attempt per
 * window instead of one per trace or span.
 *
 * Expiry only grants permission to attempt the next write; it does not
 * mean that write will succeed. A failed write after expiry starts a new
 * window. Checking {@see self::allows()} never moves the deadline, and a
 * successful write does not clear it either - the window always runs out
 * on its own.
 *
 * Each database recorder owns its own instance (it is deliberately not a
 * container singleton), so a span-write failure never suppresses trace
 * writes or the other way round. The bound holds per instance under
 * sequential execution only; it says nothing about other processes or
 * concurrently interleaved writes.
 *
 * Time is monotonic seconds as a float, read from `hrtime(true)` divided by
 * a float: a wall-clock adjustment cannot shorten or stretch a window, and
 * no step converts the reading to an int, so a 32-bit build (where
 * `hrtime(true)` returns a float) needs no integer arithmetic. A float
 * keeps far better than microsecond precision for any realistic monotonic
 * reading, which is ample for a 10-second window. Expiry is exact against
 * the computed deadline: a reading equal to it is allowed.
 *
 * The clock fails open. A reading that is unavailable (`hrtime` returning
 * false, an injected clock returning null or throwing) or not finite is
 * treated as "no time known": {@see self::allows()} permits the write and
 * {@see self::trip()} leaves the deadline as it was. While the clock is
 * unavailable every write is attempted, as if there were no cooldown; a
 * deadline set earlier applies again once readings return. A clock failure
 * never throws out of this class.
 *
 * @internal Database-storage implementation detail; not part of the
 *           package's public API.
 */
final class WriteCooldown
{
    public const float DURATION_SECONDS = 10.0;

    /**
     * @var Closure(): (float|null)
     */
    private readonly Closure $clock;

    private ?float $suppressedUntil = null;

    /**
     * @param  (Closure(): (float|null))|null  $clock  Monotonic time in
     *                                                 seconds, or null when no reading is available.
     */
    public function __construct(?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): ?float => self::secondsFromHrtime(hrtime(true));
    }

    public function allows(): bool
    {
        if ($this->suppressedUntil === null) {
            return true;
        }

        $now = $this->now();

        return $now === null || $now >= $this->suppressedUntil;
    }

    public function trip(): void
    {
        $now = $this->now();

        if ($now !== null) {
            $this->suppressedUntil = $now + self::DURATION_SECONDS;
        }
    }

    private function now(): ?float
    {
        try {
            $now = ($this->clock)();
        } catch (Throwable) {
            return null;
        }

        return $now !== null && is_finite($now) ? $now : null;
    }

    /**
     * Converts an `hrtime(true)` reading to seconds. The parameter takes
     * PHP's declared return type for `hrtime()`, which includes false for
     * "no monotonic timer available"; that maps to null (no reading). The
     * division is by a float, so an int or a 32-bit float reading never
     * passes through integer arithmetic.
     */
    public static function secondsFromHrtime(int|float|false $nanoseconds): ?float
    {
        return $nanoseconds === false ? null : $nanoseconds / 1_000_000_000.0;
    }
}
