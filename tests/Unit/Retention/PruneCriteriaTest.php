<?php

declare(strict_types=1);

use AdilAzhari\LaravelTrace\Retention\PruneCriteria;

it('holds the cutoff, chunk size and dry-run flag', function (): void {
    $cutoff = new DateTimeImmutable('2026-01-01 00:00:00.000000');

    $criteria = new PruneCriteria($cutoff, chunkSize: 250, dryRun: true);

    expect($criteria->cutoff)->toBe($cutoff)
        ->and($criteria->chunkSize)->toBe(250)
        ->and($criteria->dryRun)->toBeTrue();
});

it('defaults to a real (non-dry) run with a chunk size of 500', function (): void {
    $criteria = new PruneCriteria(new DateTimeImmutable);

    expect($criteria->chunkSize)->toBe(500)
        ->and($criteria->dryRun)->toBeFalse();
});

it('rejects a zero chunk size', function (): void {
    expect(fn () => new PruneCriteria(new DateTimeImmutable, chunkSize: 0))
        ->toThrow(InvalidArgumentException::class);
});

it('rejects a negative chunk size', function (): void {
    expect(fn () => new PruneCriteria(new DateTimeImmutable, chunkSize: -1))
        ->toThrow(InvalidArgumentException::class);
});

// --- Running cutoff ------------------------------------------------------

it('has no running cutoff by default', function (): void {
    expect((new PruneCriteria(new DateTimeImmutable))->runningCutoff)->toBeNull();
});

it('keeps existing positional and named constructor calls working', function (): void {
    $cutoff = new DateTimeImmutable('2026-01-01 00:00:00.000000');

    $positional = new PruneCriteria($cutoff, 250, true);
    $named = new PruneCriteria(dryRun: true, cutoff: $cutoff, chunkSize: 250);

    foreach ([$positional, $named] as $criteria) {
        expect($criteria->cutoff)->toBe($cutoff)
            ->and($criteria->chunkSize)->toBe(250)
            ->and($criteria->dryRun)->toBeTrue()
            ->and($criteria->runningCutoff)->toBeNull();
    }
});

it('keeps a running cutoff stricter than the retention cutoff', function (): void {
    $cutoff = new DateTimeImmutable('2026-01-01 00:00:00.000000');
    $runningCutoff = $cutoff->modify('-1 microsecond');

    $criteria = new PruneCriteria($cutoff, runningCutoff: $runningCutoff);

    expect($criteria->runningCutoff)->toBe($runningCutoff);
});

it('clamps a running cutoff more permissive than the retention cutoff to the retention cutoff', function (): void {
    $cutoff = new DateTimeImmutable('2026-01-01 00:00:00.000000');

    $criteria = new PruneCriteria($cutoff, runningCutoff: $cutoff->modify('+1 day'));

    expect($criteria->runningCutoff)->toBe($cutoff);
});

it('keeps a running cutoff equal to the retention cutoff', function (): void {
    $cutoff = new DateTimeImmutable('2026-01-01 00:00:00.000000');

    $criteria = new PruneCriteria($cutoff, runningCutoff: new DateTimeImmutable('2026-01-01 00:00:00.000000'));

    expect($criteria->runningCutoff == $cutoff)->toBeTrue();
});
