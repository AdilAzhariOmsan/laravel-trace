<?php

declare(strict_types=1);

use AdilAzhari\LaravelTrace\Models\SpanRecord;
use AdilAzhari\LaravelTrace\Models\TraceRecord;
use AdilAzhari\LaravelTrace\Retention\DatabaseTracePruner;
use AdilAzhari\LaravelTrace\Retention\PruneCriteria;
use AdilAzhari\LaravelTrace\Storage\DatabaseSpanRecorder;
use AdilAzhari\LaravelTrace\Storage\SpanRecordMapper;
use AdilAzhari\LaravelTrace\Storage\WriteCooldown;
use AdilAzhari\LaravelTrace\Trace\TraceId;
use AdilAzhari\LaravelTrace\Trace\TraceStatus;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Psr\Log\AbstractLogger;

/*
 * How opt-in running-trace pruning interacts with the database recorders
 * and their per-instance write cooldown.
 *
 * These are deterministic, single-process interleavings: the "concurrent"
 * prune is triggered from a model event at a chosen point in a recorder's
 * write. They characterise what happens when the operations interleave
 * that way; they are not multi-connection concurrency tests and prove
 * nothing about other orderings or timing.
 */

beforeEach(function (): void {
    config()->set('laravel-trace.storage.driver', 'database');
});

$cutoff = new DateTimeImmutable('2026-06-01 00:00:00.000000');
$runningCutoff = $cutoff->modify('-1 day');

it('resurrects a pruned running trace as a fresh placeholder when a late span arrives', function () use ($cutoff, $runningCutoff): void {
    $traceId = TraceId::generate();
    $originalStart = $runningCutoff->modify('-1 day');

    recordTrace(makeTrace(id: $traceId, name: 'long.job', status: TraceStatus::Running, startedAt: $originalStart));
    $earlySpan = recordSpan(makeSpan($traceId, 'early', startedAt: $originalStart));

    $criteria = new PruneCriteria($cutoff, runningCutoff: $runningCutoff);

    expect(app(DatabaseTracePruner::class)->prune($criteria)->tracesMatched)->toBe(1);

    // The trace was still active: a span closes after it was pruned.
    $lateStart = $runningCutoff->modify('+1 hour');
    $lateSpan = recordSpan(makeSpan($traceId, 'late', startedAt: $lateStart));

    $placeholder = TraceRecord::query()->findOrFail($traceId->value);

    expect($placeholder->name)->toBe('unknown')
        ->and($placeholder->status)->toBe(TraceStatus::Running->value)
        ->and(new DateTimeImmutable((string) $placeholder->getRawOriginal('started_at')) == $lateStart)->toBeTrue()
        // Judged by the placeholder's own started_at, it is inside the
        // grace period, so re-running the same prune leaves it alone.
        ->and(app(DatabaseTracePruner::class)->prune($criteria)->tracesMatched)->toBe(0);

    // The trace's own final write then overwrites the placeholder with its
    // real start time: terminal, old, and holding only the late span.
    recordTrace(makeTrace(id: $traceId, name: 'long.job', status: TraceStatus::Completed, startedAt: $originalStart));

    $resurrected = TraceRecord::query()->findOrFail($traceId->value);

    expect($resurrected->name)->toBe('long.job')
        ->and($resurrected->status)->toBe(TraceStatus::Completed->value)
        ->and(SpanRecord::query()->where('trace_id', $traceId->value)->pluck('id')->all())->toBe([$lateSpan->id->value])
        ->and(SpanRecord::query()->find($earlySpan->id->value))->toBeNull()
        ->and(app(DatabaseTracePruner::class)->prune($criteria)->tracesMatched)->toBe(1);
});

it('suppresses unrelated span writes after a prune collides with a span insert, then recovers', function () use ($cutoff, $runningCutoff): void {
    // The default test connection cannot enforce foreign keys inside
    // RefreshDatabase's open transaction (see MigrationSchemaTest), so this
    // runs against a dedicated connection that does.
    $previousConnectionConfig = config('database.connections.trace_fk');
    $previousStorageConnection = config('laravel-trace.storage.database.connection');

    config()->set('database.connections.trace_fk', [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
        'foreign_key_constraints' => true,
    ]);

    try {
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('trace_fk');

        try {
            (require __DIR__.'/../../../database/migrations/2026_01_01_000000_create_laravel_trace_tables.php')->up();
        } finally {
            DB::setDefaultConnection($default);
        }

        config()->set('laravel-trace.storage.database.connection', 'trace_fk');

        $clock = new class
        {
            public ?float $now = 0.0;
        };

        $logger = new class extends AbstractLogger
        {
            /** @var list<array<mixed>> */
            public array $warnings = [];

            /**
             * @param  array<mixed>  $context
             */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->warnings[] = $context;
            }
        };

        $recorder = new DatabaseSpanRecorder(
            config(),
            $logger,
            app(SpanRecordMapper::class),
            new WriteCooldown(fn (): ?float => $clock->now),
        );

        $abandonedId = TraceId::generate();
        recordTrace(makeTrace(id: $abandonedId, status: TraceStatus::Running, startedAt: $runningCutoff->modify('-1 day')));

        $healthyId = TraceId::generate();
        recordTrace(makeTrace(id: $healthyId, status: TraceStatus::Running, startedAt: $runningCutoff->modify('+1 hour')));

        // The recorder has already ensured the abandoned trace exists; the
        // prune runs before its span row is inserted.
        $pruneResult = null;

        SpanRecord::creating(function (SpanRecord $record) use ($abandonedId, $cutoff, $runningCutoff, &$pruneResult): void {
            if ($pruneResult === null && $record->trace_id === $abandonedId->value) {
                $pruneResult = app(DatabaseTracePruner::class)->prune(new PruneCriteria($cutoff, runningCutoff: $runningCutoff));
            }
        });

        $collidingSpan = makeSpan($abandonedId, 'colliding');
        $recorder->record($collidingSpan);

        // The database is healthy and this trace was never pruned, but the
        // collision's window still costs this span.
        $collateralSpan = makeSpan($healthyId, 'collateral');
        $recorder->record($collateralSpan);

        $clock->now = WriteCooldown::DURATION_SECONDS;

        $recoveredSpan = makeSpan($healthyId, 'recovered');
        $recorder->record($recoveredSpan);

        expect($pruneResult?->tracesMatched)->toBe(1)
            ->and(TraceRecord::on('trace_fk')->find($abandonedId->value))->toBeNull()
            ->and(SpanRecord::on('trace_fk')->find($collidingSpan->id->value))->toBeNull()
            ->and($logger->warnings)->toHaveCount(1)
            ->and($logger->warnings[0]['exception'])->toBeInstanceOf(QueryException::class)
            ->and($logger->warnings[0]['exception']->getMessage())->toContain('FOREIGN KEY constraint failed')
            ->and(SpanRecord::on('trace_fk')->find($collateralSpan->id->value))->toBeNull()
            ->and(SpanRecord::on('trace_fk')->find($recoveredSpan->id->value))->not->toBeNull();
    } finally {
        DB::purge('trace_fk');
        config()->set('database.connections.trace_fk', $previousConnectionConfig);
        config()->set('laravel-trace.storage.database.connection', $previousStorageConnection);
    }
});
