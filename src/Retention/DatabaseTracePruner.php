<?php

declare(strict_types=1);

namespace AdilAzhari\LaravelTrace\Retention;

use AdilAzhari\LaravelTrace\Contracts\TracePruner;
use AdilAzhari\LaravelTrace\Models\SpanRecord;
use AdilAzhari\LaravelTrace\Models\TraceRecord;
use AdilAzhari\LaravelTrace\Storage\DatabaseSpanRecorder;
use AdilAzhari\LaravelTrace\Storage\RecordsWithoutTracing;
use AdilAzhari\LaravelTrace\Trace\TraceStatus;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Eloquent\Builder;

/**
 * Prunes terminal traces (and their spans) from `laravel_traces` /
 * `laravel_trace_spans`, plus running traces when the criteria carry a
 * running cutoff.
 *
 * A running row is not necessarily abandoned: it may belong to work that
 * is still in progress, or be an `unknown` placeholder the span recorder
 * created for a propagated trace. Once pruned, a later write for the same
 * trace re-creates it (see {@see DatabaseSpanRecorder}).
 *
 * Walks a deterministic `id`-ordered keyset cursor rather than repeatedly
 * re-selecting the first page - required for dry-run, which must advance
 * through the whole matching set without ever deleting anything, and kept
 * as the one traversal strategy for both paths rather than special-casing
 * dry-run. The cutoff is captured once in {@see PruneCriteria} and never
 * recomputed mid-run.
 *
 * Deletes spans for a chunk's trace IDs before deleting the traces
 * themselves - explicitly, not by relying on the `trace_id` foreign key's
 * `cascadeOnDelete()`. That cascade only fires when the connection
 * enforces foreign keys, which for SQLite depends on the consuming
 * application's own connection configuration; this pruner's correctness
 * does not depend on it. The two deletes are not wrapped in a shared
 * transaction: if the process dies between them, the next run finds the
 * same trace IDs with their spans already gone and simply finishes
 * deleting the traces - safe to re-run by construction.
 *
 * Every query runs inside {@see RecordsWithoutTracing} so pruning cannot
 * generate `database.query` spans for its own SQL. Failures are never
 * swallowed: unlike a trace write, a failed maintenance run must be
 * visible to the operator.
 */
final readonly class DatabaseTracePruner implements TracePruner
{
    /**
     * @var list<TraceStatus>
     */
    private const array ELIGIBLE_STATUSES = [TraceStatus::Completed, TraceStatus::Failed];

    public function __construct(
        private ConfigRepository $config,
    ) {}

    public function prune(PruneCriteria $criteria): PruneResult
    {
        return RecordsWithoutTracing::run(fn (): PruneResult => $this->pruneWithoutTracing($criteria));
    }

    private function pruneWithoutTracing(PruneCriteria $criteria): PruneResult
    {
        $tracesMatched = 0;
        $spansMatched = 0;
        $chunksProcessed = 0;
        $lastId = null;

        while (true) {
            $ids = $this->nextChunk($criteria, $lastId);

            if ($ids === []) {
                break;
            }

            $chunksProcessed++;
            $lastId = end($ids);

            $spanCount = SpanRecord::on($this->connection())
                ->whereIn('trace_id', $ids)
                ->count();

            $tracesMatched += count($ids);
            $spansMatched += $spanCount;

            if ($criteria->dryRun) {
                continue;
            }

            SpanRecord::on($this->connection())->whereIn('trace_id', $ids)->delete();
            TraceRecord::on($this->connection())->whereIn('id', $ids)->delete();
        }

        return new PruneResult(
            tracesMatched: $tracesMatched,
            spansMatched: $spansMatched,
            chunksProcessed: $chunksProcessed,
            dryRun: $criteria->dryRun,
        );
    }

    /**
     * @return list<string>
     */
    private function nextChunk(PruneCriteria $criteria, ?string $afterId): array
    {
        $cutoff = $this->boundTimestamp($criteria->cutoff);
        $runningCutoff = $criteria->runningCutoff === null
            ? null
            : $this->boundTimestamp($criteria->runningCutoff);

        // Both status branches are grouped so the keyset cursor below
        // applies to each of them, not just the last one.
        $query = TraceRecord::on($this->connection())
            ->where(function (Builder $eligible) use ($cutoff, $runningCutoff): void {
                $eligible->where(function (Builder $terminal) use ($cutoff): void {
                    $terminal->whereIn('status', array_map(
                        static fn (TraceStatus $status): string => $status->value,
                        self::ELIGIBLE_STATUSES,
                    ))->where('started_at', '<', $cutoff);
                });

                if ($runningCutoff !== null) {
                    $eligible->orWhere(function (Builder $running) use ($runningCutoff): void {
                        $running->where('status', TraceStatus::Running->value)
                            ->where('started_at', '<', $runningCutoff);
                    });
                }
            });

        if ($afterId !== null) {
            $query->where('id', '>', $afterId);
        }

        /** @var list<string> $ids */
        $ids = $query->orderBy('id')
            ->limit($criteria->chunkSize)
            ->pluck('id')
            ->all();

        return $ids;
    }

    /**
     * A cutoff as the string `started_at` is compared against.
     *
     * `started_at` is stored as wall-clock time with no offset: the model
     * formats each timestamp in its own timezone, and every timestamp the
     * package records is created in the PHP default timezone (Laravel's
     * `app.timezone`), which is also the timezone the model reads stored
     * values back in. So the cutoff is moved to that timezone first - the
     * same instant, read on the same clock as the stored values - rather
     * than formatted in whatever offset the caller gave it.
     *
     * Bound explicitly rather than relying on the query grammar's default
     * datetime format, which drops microseconds; a cutoff must be compared
     * at the same precision it was stored.
     */
    private function boundTimestamp(DateTimeImmutable $cutoff): string
    {
        return $cutoff
            ->setTimezone(new DateTimeZone(date_default_timezone_get()))
            ->format('Y-m-d H:i:s.u');
    }

    private function connection(): ?string
    {
        /** @var string|null $connection */
        $connection = $this->config->get('laravel-trace.storage.database.connection');

        return $connection;
    }
}
