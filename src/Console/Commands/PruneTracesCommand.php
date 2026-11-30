<?php

declare(strict_types=1);

namespace AdilAzhari\LaravelTrace\Console\Commands;

use AdilAzhari\LaravelTrace\Config\ConfigBoolean;
use AdilAzhari\LaravelTrace\Contracts\TracePruner;
use AdilAzhari\LaravelTrace\Retention\PruneCriteria;
use AdilAzhari\LaravelTrace\Retention\PruneResult;
use DateInterval;
use DateTimeImmutable;
use Exception;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * Deletes completed/failed traces (and their spans) older than a cutoff,
 * and - only when `retention.running_grace_hours` is set - running traces
 * older than the effective running cutoff.
 *
 * Thin: all eligibility, chunking and deletion logic lives in the
 * {@see TracePruner} the container resolves for the active storage driver.
 * This command only turns options/config into a {@see PruneCriteria},
 * confirms, and reports the {@see PruneResult}.
 */
class PruneTracesCommand extends Command
{
    /**
     * The largest accepted `retention.running_grace_hours`: 100 years.
     * Anything longer is indistinguishable from "never" for retention, and
     * the bound keeps the cutoff arithmetic far from integer and date-range
     * limits.
     */
    public const int MAX_RUNNING_GRACE_HOURS = 876_000;

    /**
     * The command signature.
     */
    protected $signature = 'laravel-trace:prune
        {--days= : Prune traces started more than this many days ago, overriding the configured retention.days}
        {--before= : Prune traces started before this date/time, overriding --days}
        {--chunk= : Traces deleted per batch, overriding the configured retention.chunk_size}
        {--dry-run : Report what would be pruned without deleting anything}
        {--force : Skip the confirmation prompt}';

    /**
     * The command description.
     */
    protected $description = 'Delete completed/failed traces (and their spans) older than the retention cutoff, '.
        'and running traces past the optional running grace period.';

    /**
     * Execute the console command.
     */
    public function handle(ConfigRepository $config, TracePruner $pruner): int
    {
        if ($this->option('days') !== null && $this->option('before') !== null) {
            $this->components->error('Use either --days or --before, not both.');

            return self::INVALID;
        }

        $explicitOverride = $this->option('days') !== null || $this->option('before') !== null;
        $enabled = ConfigBoolean::resolve($config->get('laravel-trace.storage.retention.enabled', false), false);

        if (! $enabled && ! $explicitOverride) {
            $this->components->info(
                'laravel-trace.storage.retention.enabled is false and no --days/--before override '.
                'was given. Nothing to prune.',
            );

            return self::SUCCESS;
        }

        // One reference time for every cutoff derived from "now", so the
        // day-based and grace-period cutoffs cannot drift apart. An explicit
        // --before is an absolute timestamp and is not derived from it.
        $now = new DateTimeImmutable;

        $cutoff = $this->resolveCutoff($config, $now);

        if ($cutoff === null) {
            return self::INVALID;
        }

        $chunkSize = $this->resolveChunkSize($config);

        if ($chunkSize === null) {
            return self::INVALID;
        }

        $graceHours = $this->resolveRunningGraceHours($config);

        if ($graceHours === false) {
            return self::INVALID;
        }

        $dryRun = (bool) $this->option('dry-run');
        $driver = (string) $config->get('laravel-trace.storage.driver', 'memory');

        $criteria = new PruneCriteria(
            cutoff: $cutoff,
            chunkSize: $chunkSize,
            dryRun: $dryRun,
            runningCutoff: $graceHours === null ? null : self::runningGraceCutoff($now, $graceHours),
        );

        if (! $dryRun && ! $this->option('force') && ! $this->confirmDeletion($driver, $criteria)) {
            $this->components->warn('Aborted; nothing was pruned.');

            return self::FAILURE;
        }

        $result = $pruner->prune($criteria);

        $this->reportResult($driver, $criteria, $result);

        if ($driver === 'memory') {
            $this->components->warn(
                'The memory driver only holds data recorded by the process that recorded it - it does '.
                'not persist between artisan invocations. The counts above reflect that this process '.
                'has nothing of its own to prune, not a database query that happened to match zero rows.',
            );
        }

        return self::SUCCESS;
    }

    private function resolveCutoff(ConfigRepository $config, DateTimeImmutable $now): ?DateTimeImmutable
    {
        $before = $this->option('before');

        if (is_string($before)) {
            return $this->resolveExplicitCutoff($before);
        }

        return $this->resolveCutoffFromDays($config, $now);
    }

    private function resolveExplicitCutoff(string $before): ?DateTimeImmutable
    {
        try {
            $cutoff = new DateTimeImmutable($before);
        } catch (Exception) {
            $this->components->error(sprintf(
                'Invalid --before value [%s]: could not be parsed as a date/time.',
                $before,
            ));

            return null;
        }

        if ($cutoff > new DateTimeImmutable) {
            $this->components->error('--before must not be in the future.');

            return null;
        }

        return $cutoff;
    }

    private function resolveCutoffFromDays(ConfigRepository $config, DateTimeImmutable $now): ?DateTimeImmutable
    {
        /** @var mixed $days */
        $days = $this->option('days') ?? $config->get('laravel-trace.storage.retention.days', 7);

        if (! $this->isPositiveInteger($days)) {
            $this->components->error(sprintf(
                'Invalid retention days [%s]: must be a positive integer.',
                is_scalar($days) ? (string) $days : get_debug_type($days),
            ));

            return null;
        }

        return $now->modify(sprintf('-%d days', (int) $days));
    }

    private function resolveChunkSize(ConfigRepository $config): ?int
    {
        /** @var mixed $chunk */
        $chunk = $this->option('chunk') ?? $config->get('laravel-trace.storage.retention.chunk_size', 500);

        if (! $this->isPositiveInteger($chunk)) {
            $this->components->error(sprintf(
                'Invalid chunk size [%s]: must be a positive integer.',
                is_scalar($chunk) ? (string) $chunk : get_debug_type($chunk),
            ));

            return null;
        }

        return (int) $chunk;
    }

    /**
     * Null when the grace period is unset (running traces are never
     * pruned), the whole number of hours when it is valid, false after
     * reporting an invalid value.
     *
     * Stricter than {@see self::isPositiveInteger()} on purpose: only an int
     * or a plain decimal digit string (how an environment variable arrives)
     * is accepted, so nothing is truncated, rounded or otherwise coerced
     * into a different grace period than the one written. The digit-count
     * bound in the pattern rejects strings too long to convert safely
     * before any integer conversion happens.
     */
    private function resolveRunningGraceHours(ConfigRepository $config): int|false|null
    {
        /** @var mixed $hours */
        $hours = $config->get('laravel-trace.storage.retention.running_grace_hours');

        if ($hours === null) {
            return null;
        }

        $parsed = match (true) {
            is_int($hours) => $hours,
            is_string($hours) && preg_match('/^[1-9][0-9]{0,6}$/', $hours) === 1 => (int) $hours,
            default => null,
        };

        if ($parsed !== null && $parsed >= 1 && $parsed <= self::MAX_RUNNING_GRACE_HOURS) {
            return $parsed;
        }

        $this->components->error(sprintf(
            'Invalid running grace hours [%s]: must be null or a whole number of hours from 1 to %d.',
            match (true) {
                is_string($hours), is_int($hours) => (string) $hours,
                is_bool($hours) => $hours ? 'true' : 'false',
                is_float($hours) => sprintf('%s (float)', $hours),
                default => get_debug_type($hours),
            },
            self::MAX_RUNNING_GRACE_HOURS,
        ));

        return false;
    }

    /**
     * `$now` minus `$graceHours` of elapsed time, keeping its timezone and
     * microseconds.
     *
     * Subtracts a `PT{n}H` interval rather than calling
     * `modify('-n hours')`: in a timezone with daylight saving, `modify()`
     * moves the wall clock, so across a transition the result can be an
     * hour more or less than the elapsed duration - zero elapsed for a
     * one-hour grace period at the spring-forward gap.
     *
     * @internal Exposed only so the arithmetic can be tested against fixed
     *           reference times; not part of the package's public API.
     */
    public static function runningGraceCutoff(DateTimeImmutable $now, int $graceHours): DateTimeImmutable
    {
        return $now->sub(new DateInterval(sprintf('PT%dH', $graceHours)));
    }

    private function isPositiveInteger(mixed $value): bool
    {
        if (! is_numeric($value)) {
            return false;
        }

        return (float) $value === floor((float) $value) && (int) $value > 0;
    }

    private function confirmDeletion(string $driver, PruneCriteria $criteria): bool
    {
        $running = $criteria->runningCutoff === null
            ? ''
            : sprintf(
                ', and running traces (and their spans) started before %s',
                $criteria->runningCutoff->format('Y-m-d H:i:s'),
            );

        return $this->confirm(sprintf(
            'This will permanently delete completed/failed traces (and their spans) started before '.
            '%s%s, using the "%s" storage driver. Continue?',
            $criteria->cutoff->format('Y-m-d H:i:s'),
            $running,
            $driver,
        ));
    }

    private function reportResult(string $driver, PruneCriteria $criteria, PruneResult $result): void
    {
        $verb = $result->dryRun ? 'Would delete' : 'Deleted';

        $this->newLine();
        $this->components->twoColumnDetail('Driver', $driver);
        $this->components->twoColumnDetail('Mode', $result->dryRun ? 'Dry run' : 'Delete');
        $this->components->twoColumnDetail('Cutoff', $criteria->cutoff->format('Y-m-d H:i:s.u'));

        if ($criteria->runningCutoff !== null) {
            $this->components->twoColumnDetail('Running cutoff', $criteria->runningCutoff->format('Y-m-d H:i:s.u'));
        }

        $this->components->twoColumnDetail('Chunks processed', (string) $result->chunksProcessed);
        $this->components->twoColumnDetail(sprintf('%s traces', $verb), (string) $result->tracesMatched);
        $this->components->twoColumnDetail(sprintf('%s spans', $verb), (string) $result->spansMatched);
        $this->newLine();
    }
}
