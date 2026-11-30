<?php

declare(strict_types=1);

namespace AdilAzhari\LaravelTrace\Retention;

use AdilAzhari\LaravelTrace\Contracts\TracePruner;
use AdilAzhari\LaravelTrace\Read\TraceQuery;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * An immutable description of what a {@see TracePruner} should remove:
 * terminal traces started strictly before `cutoff` and, when
 * `runningCutoff` is set, running traces started strictly before it,
 * walked in batches of `chunkSize`, either for real or as a `dryRun` that
 * reports what would be removed without changing anything.
 *
 * `runningCutoff` is never later than `cutoff`: a later value is clamped to
 * `cutoff` on construction, so a running trace is never eligible where a
 * terminal trace of the same age would not be. Null (the default) keeps
 * running traces out of pruning entirely.
 *
 * Deliberately narrower than a read query: retention has no name/status/
 * attribute filters, only an age boundary. Not reused with
 * {@see TraceQuery} on purpose.
 */
final readonly class PruneCriteria
{
    /**
     * @var positive-int
     */
    public int $chunkSize;

    public ?DateTimeImmutable $runningCutoff;

    /**
     * @throws InvalidArgumentException if $chunkSize is not greater than zero
     */
    public function __construct(
        public DateTimeImmutable $cutoff,
        int $chunkSize = 500,
        public bool $dryRun = false,
        ?DateTimeImmutable $runningCutoff = null,
    ) {
        if ($chunkSize <= 0) {
            throw new InvalidArgumentException(sprintf(
                'PruneCriteria chunk size must be greater than zero, got [%d].',
                $chunkSize,
            ));
        }

        $this->chunkSize = $chunkSize;
        $this->runningCutoff = $runningCutoff !== null && $runningCutoff > $cutoff ? $cutoff : $runningCutoff;
    }
}
