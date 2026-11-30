<?php

declare(strict_types=1);

use AdilAzhari\LaravelTrace\Contracts\Tracer;
use AdilAzhari\LaravelTrace\Models\SpanRecord;
use AdilAzhari\LaravelTrace\Models\TraceRecord;
use AdilAzhari\LaravelTrace\Retention\DatabaseTracePruner;
use AdilAzhari\LaravelTrace\Retention\PruneCriteria;
use AdilAzhari\LaravelTrace\Trace\TraceId;
use AdilAzhari\LaravelTrace\Trace\TraceStatus;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    config()->set('laravel-trace.storage.driver', 'database');
});

$cutoff = new DateTimeImmutable('2026-06-01 00:00:00.000000');

// --- A. Boundary ---------------------------------------------------------

it('retains a trace started exactly at the cutoff', function () use ($cutoff): void {
    recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: $cutoff));

    $result = app(DatabaseTracePruner::class)->prune(new PruneCriteria($cutoff));

    expect($result->tracesMatched)->toBe(0)
        ->and(TraceRecord::query()->count())->toBe(1);
});

it('prunes a trace started one microsecond before the cutoff', function () use ($cutoff): void {
    recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: $cutoff->modify('-1 microsecond')));

    $result = app(DatabaseTracePruner::class)->prune(new PruneCriteria($cutoff));

    expect($result->tracesMatched)->toBe(1)
        ->and(TraceRecord::query()->count())->toBe(0);
});

// --- B. Status ---------------------------------------------------------------

it('prunes a completed trace older than the cutoff', function () use ($cutoff): void {
    recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: $cutoff->modify('-1 day')));

    expect(app(DatabaseTracePruner::class)->prune(new PruneCriteria($cutoff))->tracesMatched)->toBe(1);
});

it('prunes a failed trace older than the cutoff', function () use ($cutoff): void {
    recordTrace(makeTrace(status: TraceStatus::Failed, startedAt: $cutoff->modify('-1 day'), withError: true));

    expect(app(DatabaseTracePruner::class)->prune(new PruneCriteria($cutoff))->tracesMatched)->toBe(1);
});

it('never prunes a running trace, no matter how old', function () use ($cutoff): void {
    recordTrace(makeTrace(status: TraceStatus::Running, startedAt: $cutoff->modify('-30 days')));

    $result = app(DatabaseTracePruner::class)->prune(new PruneCriteria($cutoff));

    expect($result->tracesMatched)->toBe(0)
        ->and(TraceRecord::query()->count())->toBe(1);
});

// --- C. New traces -------------------------------------------------------------

it('retains completed and failed traces newer than the cutoff', function () use ($cutoff): void {
    recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: $cutoff->modify('+1 day')));
    recordTrace(makeTrace(status: TraceStatus::Failed, startedAt: $cutoff->modify('+1 day'), withError: true));

    $result = app(DatabaseTracePruner::class)->prune(new PruneCriteria($cutoff));

    expect($result->tracesMatched)->toBe(0)
        ->and(TraceRecord::query()->count())->toBe(2);
});

// --- D. Span cleanup -----------------------------------------------------

it('deletes the spans of a pruned trace and keeps the spans of a retained trace', function () use ($cutoff): void {
    $oldTraceId = TraceId::generate();
    $newTraceId = TraceId::generate();

    recordTrace(makeTrace(id: $oldTraceId, status: TraceStatus::Completed, startedAt: $cutoff->modify('-1 day')));
    recordTrace(makeTrace(id: $newTraceId, status: TraceStatus::Completed, startedAt: $cutoff->modify('+1 day')));

    $oldSpan = recordSpan(makeSpan($oldTraceId, 'old-span'));
    $newSpan = recordSpan(makeSpan($newTraceId, 'new-span'));

    $result = app(DatabaseTracePruner::class)->prune(new PruneCriteria($cutoff));

    expect($result->spansMatched)->toBe(1)
        ->and(SpanRecord::query()->find($oldSpan->id->value))->toBeNull()
        ->and(SpanRecord::query()->find($newSpan->id->value))->not->toBeNull();
});

// --- E. Dry-run ----------------------------------------------------------------

it('reports exact matching counts for a dry run without modifying storage', function () use ($cutoff): void {
    $traceId = TraceId::generate();
    recordTrace(makeTrace(id: $traceId, status: TraceStatus::Completed, startedAt: $cutoff->modify('-1 day')));
    recordSpan(makeSpan($traceId, 'span'));

    $result = app(DatabaseTracePruner::class)->prune(new PruneCriteria($cutoff, dryRun: true));

    expect($result->dryRun)->toBeTrue()
        ->and($result->tracesMatched)->toBe(1)
        ->and($result->spansMatched)->toBe(1)
        ->and(TraceRecord::query()->count())->toBe(1)
        ->and(SpanRecord::query()->count())->toBe(1);
});

// --- F. Chunking -----------------------------------------------------------------

it('exhausts every eligible trace across multiple chunks in a single call', function () use ($cutoff): void {
    foreach (range(1, 12) as $i) {
        recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: $cutoff->modify('-1 day')));
    }

    $result = app(DatabaseTracePruner::class)->prune(new PruneCriteria($cutoff, chunkSize: 5));

    expect($result->tracesMatched)->toBe(12)
        ->and($result->chunksProcessed)->toBe(3)
        ->and(TraceRecord::query()->count())->toBe(0);
});

// --- G. Idempotency ------------------------------------------------------------

it('matches nothing on a second run once the first exhausted eligible traces', function () use ($cutoff): void {
    recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: $cutoff->modify('-1 day')));

    app(DatabaseTracePruner::class)->prune(new PruneCriteria($cutoff));
    $second = app(DatabaseTracePruner::class)->prune(new PruneCriteria($cutoff));

    expect($second->tracesMatched)->toBe(0)
        ->and($second->spansMatched)->toBe(0);
});

it('is safe to re-run after a partial failure between the span and trace delete', function () use ($cutoff): void {
    // Simulates the process dying after spans were deleted but before the
    // trace row was: the next run must still finish deleting the trace.
    $traceId = TraceId::generate();
    recordTrace(makeTrace(id: $traceId, status: TraceStatus::Completed, startedAt: $cutoff->modify('-1 day')));

    SpanRecord::query()->where('trace_id', $traceId->value)->delete();

    $result = app(DatabaseTracePruner::class)->prune(new PruneCriteria($cutoff));

    expect($result->tracesMatched)->toBe(1)
        ->and(TraceRecord::query()->count())->toBe(0);
});

// --- H. Failure visibility ------------------------------------------------------

it('lets a database failure propagate instead of swallowing it', function () use ($cutoff): void {
    Schema::dropIfExists('laravel_trace_spans');
    Schema::dropIfExists('laravel_traces');

    expect(fn () => app(DatabaseTracePruner::class)->prune(new PruneCriteria($cutoff)))
        ->toThrow(QueryException::class);
});

// --- I. Non-instrumentation ------------------------------------------------------

it('does not generate database.query spans for its own queries', function () use ($cutoff): void {
    recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: $cutoff->modify('-1 day')));

    DB::enableQueryLog();

    app(Tracer::class)->start('outer');
    app(DatabaseTracePruner::class)->prune(new PruneCriteria($cutoff));

    // The pruning queries themselves must not have been recorded as spans:
    // no trace/span rows should exist for a "database.query" span pointing
    // at the pruner's own SQL.
    expect(SpanRecord::query()->where('type', 'database')->count())->toBe(0);
});

// --- J. Running traces (opt-in grace) ---------------------------------------

$runningCutoff = $cutoff->modify('-1 day');

it('prunes a running trace started one microsecond before the running cutoff', function () use ($cutoff, $runningCutoff): void {
    recordTrace(makeTrace(status: TraceStatus::Running, startedAt: $runningCutoff->modify('-1 microsecond')));

    $result = app(DatabaseTracePruner::class)->prune(new PruneCriteria($cutoff, runningCutoff: $runningCutoff));

    expect($result->tracesMatched)->toBe(1)
        ->and(TraceRecord::query()->count())->toBe(0);
});

it('retains a running trace started exactly at the running cutoff', function () use ($cutoff, $runningCutoff): void {
    recordTrace(makeTrace(status: TraceStatus::Running, startedAt: $runningCutoff));

    $result = app(DatabaseTracePruner::class)->prune(new PruneCriteria($cutoff, runningCutoff: $runningCutoff));

    expect($result->tracesMatched)->toBe(0)
        ->and(TraceRecord::query()->count())->toBe(1);
});

it('retains a running trace inside the grace period even when it is older than the retention cutoff', function () use ($cutoff, $runningCutoff): void {
    // Between the running cutoff and the retention cutoff: a terminal
    // trace here is pruned, a running one is still protected.
    $startedAt = $runningCutoff->modify('+1 hour');
    recordTrace(makeTrace(status: TraceStatus::Running, startedAt: $startedAt));
    recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: $startedAt));

    $result = app(DatabaseTracePruner::class)->prune(new PruneCriteria($cutoff, runningCutoff: $runningCutoff));

    expect($result->tracesMatched)->toBe(1)
        ->and(TraceRecord::query()->pluck('status')->all())->toBe([TraceStatus::Running->value]);
});

it('leaves terminal eligibility unchanged when a running cutoff is set', function () use ($cutoff, $runningCutoff): void {
    recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: $cutoff));
    recordTrace(makeTrace(status: TraceStatus::Failed, startedAt: $cutoff, withError: true));
    recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: $cutoff->modify('-1 microsecond')));
    recordTrace(makeTrace(status: TraceStatus::Failed, startedAt: $cutoff->modify('-1 microsecond'), withError: true));

    $result = app(DatabaseTracePruner::class)->prune(new PruneCriteria($cutoff, runningCutoff: $runningCutoff));

    expect($result->tracesMatched)->toBe(2)
        ->and(TraceRecord::query()->count())->toBe(2);
});

it('deletes the spans of a pruned running trace and keeps those of a protected one', function () use ($cutoff, $runningCutoff): void {
    $abandonedId = TraceId::generate();
    $recentId = TraceId::generate();

    recordTrace(makeTrace(id: $abandonedId, status: TraceStatus::Running, startedAt: $runningCutoff->modify('-1 day')));
    recordTrace(makeTrace(id: $recentId, status: TraceStatus::Running, startedAt: $runningCutoff->modify('+1 hour')));

    $abandonedSpan = recordSpan(makeSpan($abandonedId, 'abandoned-span'));
    $recentSpan = recordSpan(makeSpan($recentId, 'recent-span'));

    $result = app(DatabaseTracePruner::class)->prune(new PruneCriteria($cutoff, runningCutoff: $runningCutoff));

    expect($result->tracesMatched)->toBe(1)
        ->and($result->spansMatched)->toBe(1)
        ->and(SpanRecord::query()->find($abandonedSpan->id->value))->toBeNull()
        ->and(SpanRecord::query()->find($recentSpan->id->value))->not->toBeNull();
});

it('walks mixed terminal and running traces across chunks without revisiting or skipping any', function (bool $dryRun) use ($cutoff, $runningCutoff): void {
    // Interleaved in id order, so every chunk boundary falls between rows
    // of different statuses. Without the status branches grouped under the
    // keyset cursor, a dry run would re-match the same terminal rows on
    // every chunk; the query guard turns that into a failure, not a hang.
    $eligible = [];
    $retained = [];

    foreach (range(1, 4) as $i) {
        $eligible[] = recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: $cutoff->modify('-2 days')))->id->value;
        $retained[] = recordTrace(makeTrace(status: TraceStatus::Running, startedAt: $runningCutoff->modify('+1 hour')))->id->value;
        $eligible[] = recordTrace(makeTrace(status: TraceStatus::Running, startedAt: $runningCutoff->modify('-1 day')))->id->value;
        $retained[] = recordTrace(makeTrace(status: TraceStatus::Failed, startedAt: $cutoff->modify('+1 day'), withError: true))->id->value;
    }

    $selects = 0;
    DB::listen(function ($query) use (&$selects): void {
        if (str_starts_with(strtolower($query->sql), 'select') && ++$selects > 50) {
            throw new RuntimeException('Pruner did not terminate within the expected number of chunks.');
        }
    });

    $result = app(DatabaseTracePruner::class)->prune(new PruneCriteria($cutoff, chunkSize: 3, dryRun: $dryRun, runningCutoff: $runningCutoff));

    $expectedRemaining = $dryRun ? [...$eligible, ...$retained] : $retained;
    sort($expectedRemaining);

    expect($result->tracesMatched)->toBe(8)
        ->and($result->chunksProcessed)->toBe(3)
        ->and(TraceRecord::query()->orderBy('id')->pluck('id')->all())->toBe($expectedRemaining);
})->with(['real run' => false, 'dry run' => true]);

it('judges a propagated placeholder trace by its persisted started_at', function () use ($cutoff): void {
    // A span for a trace with no local Trace creates an unknown/running
    // placeholder row; its age is whatever started_at was actually stored.
    $traceId = TraceId::generate();
    recordSpan(makeSpan($traceId, 'propagated', startedAt: $cutoff->modify('-2 days')));

    $placeholder = TraceRecord::query()->findOrFail($traceId->value);
    $persistedStartedAt = new DateTimeImmutable((string) $placeholder->getRawOriginal('started_at'));

    expect($placeholder->name)->toBe('unknown')
        ->and($placeholder->status)->toBe(TraceStatus::Running->value);

    $atBoundary = app(DatabaseTracePruner::class)->prune(new PruneCriteria($cutoff, runningCutoff: $persistedStartedAt));

    expect($atBoundary->tracesMatched)->toBe(0)
        ->and(TraceRecord::query()->count())->toBe(1);

    $pastBoundary = app(DatabaseTracePruner::class)->prune(new PruneCriteria(
        $cutoff,
        runningCutoff: $persistedStartedAt->modify('+1 microsecond'),
    ));

    expect($pastBoundary->tracesMatched)->toBe(1)
        ->and($pastBoundary->spansMatched)->toBe(1)
        ->and(TraceRecord::query()->count())->toBe(0)
        ->and(SpanRecord::query()->count())->toBe(0);
});

// --- K. Cutoff timezone normalization ----------------------------------------------
//
// started_at is persisted as wall-clock time in the application (PHP
// default) timezone with no offset, so a cutoff carrying another offset must
// be compared at the instant it represents, not at its own wall-clock time.
// The test application runs in UTC; every instant below is unambiguous.

it('compares a positive-offset terminal cutoff at the instant it represents', function (): void {
    // 05:00+05:00 is 00:00Z: a trace started at 02:00Z is newer, and must
    // not be pruned just because 02:00 reads earlier than 05:00.
    $retained = recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: new DateTimeImmutable('2026-06-01 02:00:00')));
    recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: new DateTimeImmutable('2026-05-31 23:00:00')));

    $result = app(DatabaseTracePruner::class)->prune(new PruneCriteria(new DateTimeImmutable('2026-06-01T05:00:00+05:00')));

    expect($result->tracesMatched)->toBe(1)
        ->and(TraceRecord::query()->pluck('id')->all())->toBe([$retained->id->value]);
});

it('compares a negative-offset terminal cutoff at the instant it represents', function (): void {
    // 20:00-04:00 on 31 May is 00:00Z on 1 June: a trace started at 22:00Z
    // on 31 May is older, and must be pruned although 22:00 reads later.
    recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: new DateTimeImmutable('2026-05-31 22:00:00')));
    $retained = recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: new DateTimeImmutable('2026-06-01 01:00:00')));

    $result = app(DatabaseTracePruner::class)->prune(new PruneCriteria(new DateTimeImmutable('2026-05-31T20:00:00-04:00')));

    expect($result->tracesMatched)->toBe(1)
        ->and(TraceRecord::query()->pluck('id')->all())->toBe([$retained->id->value]);
});

it('matches the same traces for one instant written with different offsets', function (string $cutoff): void {
    recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: new DateTimeImmutable('2026-05-31 21:00:00')));
    recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: new DateTimeImmutable('2026-06-01 03:00:00')));
    recordTrace(makeTrace(status: TraceStatus::Running, startedAt: new DateTimeImmutable('2026-05-31 18:00:00')));
    recordTrace(makeTrace(status: TraceStatus::Running, startedAt: new DateTimeImmutable('2026-05-31 23:30:00')));

    $instant = new DateTimeImmutable($cutoff);

    $result = app(DatabaseTracePruner::class)->prune(new PruneCriteria(
        $instant,
        dryRun: true,
        runningCutoff: $instant->sub(new DateInterval('PT1H')),
    ));

    // Terminal: 21:00Z only. Running cutoff 23:00Z: 18:00Z only.
    expect($result->tracesMatched)->toBe(2);
})->with([
    'UTC' => '2026-06-01T00:00:00+00:00',
    'positive offset' => '2026-06-01T05:30:00+05:30',
    'negative offset' => '2026-05-31T20:00:00-04:00',
]);

it('keeps exact cutoff equality exclusive after normalization', function (): void {
    $atCutoff = recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: new DateTimeImmutable('2026-06-01 00:00:00.000000')));
    recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: new DateTimeImmutable('2026-05-31 23:59:59.999999')));

    $result = app(DatabaseTracePruner::class)->prune(new PruneCriteria(new DateTimeImmutable('2026-06-01T05:00:00.000000+05:00')));

    expect($result->tracesMatched)->toBe(1)
        ->and(TraceRecord::query()->pluck('id')->all())->toBe([$atCutoff->id->value]);
});

it('compares an offset-bearing running cutoff at the instant it represents', function (): void {
    // Running cutoff 05:00+05:00 is 00:00Z. A running trace started at
    // 02:00Z is inside the grace period and must survive; reading the cutoff
    // as 05:00 wall-clock would delete it early.
    $protected = recordTrace(makeTrace(status: TraceStatus::Running, startedAt: new DateTimeImmutable('2026-06-01 02:00:00')));
    recordTrace(makeTrace(status: TraceStatus::Running, startedAt: new DateTimeImmutable('2026-05-31 23:00:00')));

    $result = app(DatabaseTracePruner::class)->prune(new PruneCriteria(
        new DateTimeImmutable('2026-06-02 00:00:00'),
        runningCutoff: new DateTimeImmutable('2026-06-01T05:00:00+05:00'),
    ));

    expect($result->tracesMatched)->toBe(1)
        ->and(TraceRecord::query()->pluck('id')->all())->toBe([$protected->id->value]);
});

it('normalizes cutoffs to a non-UTC application timezone', function (): void {
    // Rows recorded while the default timezone is +08:00 store +08:00
    // wall-clock time; a UTC cutoff has to be compared in that timezone.
    $previous = date_default_timezone_get();
    date_default_timezone_set('Asia/Kuala_Lumpur');

    try {
        recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: new DateTimeImmutable('2026-06-01 07:00:00')));
        $retained = recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: new DateTimeImmutable('2026-06-01 09:00:00')));

        // 00:00Z is 08:00 in Kuala Lumpur.
        $result = app(DatabaseTracePruner::class)->prune(new PruneCriteria(new DateTimeImmutable('2026-06-01T00:00:00+00:00')));

        expect($result->tracesMatched)->toBe(1)
            ->and(TraceRecord::query()->pluck('id')->all())->toBe([$retained->id->value]);
    } finally {
        date_default_timezone_set($previous);
    }
});
