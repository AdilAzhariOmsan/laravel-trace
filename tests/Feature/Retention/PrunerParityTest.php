<?php

declare(strict_types=1);

use AdilAzhari\LaravelTrace\Retention\DatabaseTracePruner;
use AdilAzhari\LaravelTrace\Retention\InMemoryTracePruner;
use AdilAzhari\LaravelTrace\Retention\PruneCriteria;
use AdilAzhari\LaravelTrace\Trace\TraceId;
use AdilAzhari\LaravelTrace\Trace\TraceStatus;
use Illuminate\Support\Facades\DB;

/*
 * Proves the in-memory and database pruners agree: the same data recorded
 * through the same driver's recorder, pruned with the same criteria,
 * produces the same PruneResult counts. Extends the read milestone's
 * cross-driver parity guarantee to retention.
 */

it('matches identical trace/span counts across drivers for the same data and cutoff', function (string $driver): void {
    useStorageDriver($driver);

    $cutoff = new DateTimeImmutable('2026-06-01 00:00:00.000000');

    // Eligible: completed, older than cutoff, with two spans.
    $eligibleTraceId = TraceId::generate();
    recordTrace(makeTrace(id: $eligibleTraceId, status: TraceStatus::Completed, startedAt: $cutoff->modify('-1 day')));
    recordSpan(makeSpan($eligibleTraceId, 'span-a'));
    recordSpan(makeSpan($eligibleTraceId, 'span-b'));

    // Retained: failed, older than cutoff, but... newer than cutoff.
    $newTraceId = TraceId::generate();
    recordTrace(makeTrace(id: $newTraceId, status: TraceStatus::Failed, startedAt: $cutoff->modify('+1 day'), withError: true));
    recordSpan(makeSpan($newTraceId, 'span-c'));

    // Retained: running, older than cutoff.
    $runningTraceId = TraceId::generate();
    recordTrace(makeTrace(id: $runningTraceId, status: TraceStatus::Running, startedAt: $cutoff->modify('-1 day')));
    recordSpan(makeSpan($runningTraceId, 'span-d'));

    $pruner = $driver === 'database'
        ? app(DatabaseTracePruner::class)
        : app(InMemoryTracePruner::class);

    $result = $pruner->prune(new PruneCriteria($cutoff));

    expect($result->tracesMatched)->toBe(1)
        ->and($result->spansMatched)->toBe(2)
        ->and($result->chunksProcessed)->toBe(1)
        ->and($result->dryRun)->toBeFalse();
})->with('drivers');

it('reports identical dry-run counts across drivers without mutating storage', function (string $driver): void {
    useStorageDriver($driver);

    $cutoff = new DateTimeImmutable('2026-06-01 00:00:00.000000');

    $traceId = TraceId::generate();
    recordTrace(makeTrace(id: $traceId, status: TraceStatus::Completed, startedAt: $cutoff->modify('-1 day')));
    recordSpan(makeSpan($traceId, 'span'));

    $pruner = $driver === 'database'
        ? app(DatabaseTracePruner::class)
        : app(InMemoryTracePruner::class);

    $result = $pruner->prune(new PruneCriteria($cutoff, dryRun: true));

    expect($result->tracesMatched)->toBe(1)
        ->and($result->spansMatched)->toBe(1)
        ->and($result->dryRun)->toBeTrue();
})->with('drivers');

it('matches identical running-trace eligibility across drivers, dry run and real run alike', function (string $driver): void {
    useStorageDriver($driver);

    $cutoff = new DateTimeImmutable('2026-06-01 00:00:00.000000');
    $runningCutoff = $cutoff->modify('-1 day');

    // Eligible: abandoned running trace, with one span.
    $abandonedId = TraceId::generate();
    recordTrace(makeTrace(id: $abandonedId, status: TraceStatus::Running, startedAt: $runningCutoff->modify('-1 microsecond')));
    recordSpan(makeSpan($abandonedId, 'span-a'));

    // Eligible: completed, older than cutoff, with one span.
    $completedId = TraceId::generate();
    recordTrace(makeTrace(id: $completedId, status: TraceStatus::Completed, startedAt: $cutoff->modify('-1 microsecond')));
    recordSpan(makeSpan($completedId, 'span-b'));

    // Retained: running, exactly at the running cutoff.
    $boundaryId = TraceId::generate();
    recordTrace(makeTrace(id: $boundaryId, status: TraceStatus::Running, startedAt: $runningCutoff));
    recordSpan(makeSpan($boundaryId, 'span-c'));

    // Retained: running, older than the retention cutoff but inside the grace period.
    recordTrace(makeTrace(status: TraceStatus::Running, startedAt: $runningCutoff->modify('+1 hour')));

    $pruner = $driver === 'database'
        ? app(DatabaseTracePruner::class)
        : app(InMemoryTracePruner::class);

    // A dry run never deletes, so a keyset cursor that fails to advance
    // would loop forever; fail instead of hanging.
    $selects = 0;
    DB::listen(function ($query) use (&$selects): void {
        if (str_starts_with(strtolower($query->sql), 'select') && ++$selects > 50) {
            throw new RuntimeException('Pruner did not terminate within the expected number of chunks.');
        }
    });

    $dryRun = $pruner->prune(new PruneCriteria($cutoff, dryRun: true, runningCutoff: $runningCutoff));
    $realRun = $pruner->prune(new PruneCriteria($cutoff, runningCutoff: $runningCutoff));
    $afterwards = $pruner->prune(new PruneCriteria($cutoff, dryRun: true, runningCutoff: $runningCutoff));

    expect([$dryRun->tracesMatched, $dryRun->spansMatched, $dryRun->chunksProcessed])->toBe([2, 2, 1])
        ->and([$realRun->tracesMatched, $realRun->spansMatched, $realRun->chunksProcessed])->toBe([2, 2, 1])
        ->and($afterwards->tracesMatched)->toBe(0);
})->with('drivers');

it('agrees across drivers on offset-bearing cutoffs for unambiguous timestamps', function (string $driver): void {
    useStorageDriver($driver);

    // Recorded in the UTC application timezone. Cutoffs: 00:00Z written as
    // +05:00, running cutoff 22:00Z written as -04:00.
    $cutoff = new DateTimeImmutable('2026-06-01T05:00:00+05:00');
    $runningCutoff = new DateTimeImmutable('2026-05-31T18:00:00-04:00');

    recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: new DateTimeImmutable('2026-05-31 23:00:00')));
    recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: new DateTimeImmutable('2026-06-01 02:00:00')));
    recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: new DateTimeImmutable('2026-06-01 04:00:00')));
    recordTrace(makeTrace(status: TraceStatus::Running, startedAt: new DateTimeImmutable('2026-05-31 21:00:00')));
    recordTrace(makeTrace(status: TraceStatus::Running, startedAt: new DateTimeImmutable('2026-05-31 23:00:00')));

    $pruner = $driver === 'database'
        ? app(DatabaseTracePruner::class)
        : app(InMemoryTracePruner::class);

    $dryRun = $pruner->prune(new PruneCriteria($cutoff, dryRun: true, runningCutoff: $runningCutoff));
    $realRun = $pruner->prune(new PruneCriteria($cutoff, runningCutoff: $runningCutoff));

    expect($dryRun->tracesMatched)->toBe(2)
        ->and($realRun->tracesMatched)->toBe(2);
})->with('drivers');
