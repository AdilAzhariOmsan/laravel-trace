<?php

declare(strict_types=1);

use AdilAzhari\LaravelTrace\Console\Commands\PruneTracesCommand;
use AdilAzhari\LaravelTrace\Models\TraceRecord;
use AdilAzhari\LaravelTrace\Trace\TraceStatus;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;

beforeEach(function (): void {
    config()->set('laravel-trace.storage.driver', 'database');
    config()->set('laravel-trace.storage.retention.enabled', false);
});

it('no-ops when retention is disabled and no override is given', function (): void {
    recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: new DateTimeImmutable('-30 days')));

    $this->artisan('laravel-trace:prune')
        ->assertExitCode(Command::SUCCESS);

    expect(TraceRecord::query()->count())->toBe(1);
});

it('treats a string "false" the same as boolean false for retention.enabled', function (): void {
    // `(bool) 'false'` is `true` in plain PHP - a value that could come
    // from `.env` via `LARAVEL_TRACE_RETENTION_ENABLED` must still leave
    // retention disabled when read as the literal string "false".
    recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: new DateTimeImmutable('-30 days')));

    config()->set('laravel-trace.storage.retention.enabled', 'false');

    $this->artisan('laravel-trace:prune')
        ->assertExitCode(Command::SUCCESS);

    expect(TraceRecord::query()->count())->toBe(1);
});

it('overrides disabled retention with an explicit --days', function (): void {
    recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: new DateTimeImmutable('-30 days')));

    $this->artisan('laravel-trace:prune', ['--days' => 7, '--force' => true])
        ->assertExitCode(Command::SUCCESS);

    expect(TraceRecord::query()->count())->toBe(0);
});

it('overrides disabled retention with an explicit --before', function (): void {
    recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: new DateTimeImmutable('-30 days')));

    $this->artisan('laravel-trace:prune', [
        '--before' => (new DateTimeImmutable('-1 day'))->format('Y-m-d H:i:s'),
        '--force' => true,
    ])->assertExitCode(Command::SUCCESS);

    expect(TraceRecord::query()->count())->toBe(0);
});

it('rejects --days combined with --before', function (): void {
    $this->artisan('laravel-trace:prune', [
        '--days' => 7,
        '--before' => '2026-01-01',
        '--force' => true,
    ])->assertExitCode(Command::INVALID);
});

it('rejects a non-positive --days', function (): void {
    $this->artisan('laravel-trace:prune', ['--days' => 0, '--force' => true])
        ->assertExitCode(Command::INVALID);

    $this->artisan('laravel-trace:prune', ['--days' => -3, '--force' => true])
        ->assertExitCode(Command::INVALID);

    $this->artisan('laravel-trace:prune', ['--days' => 'nope', '--force' => true])
        ->assertExitCode(Command::INVALID);
});

it('rejects a non-positive --chunk', function (): void {
    $this->artisan('laravel-trace:prune', ['--days' => 7, '--chunk' => 0, '--force' => true])
        ->assertExitCode(Command::INVALID);
});

it('rejects a --before value in the future', function (): void {
    $this->artisan('laravel-trace:prune', [
        '--before' => (new DateTimeImmutable('+1 day'))->format('Y-m-d H:i:s'),
        '--force' => true,
    ])->assertExitCode(Command::INVALID);
});

it('rejects an unparseable --before value', function (): void {
    $this->artisan('laravel-trace:prune', ['--before' => 'not-a-date', '--force' => true])
        ->assertExitCode(Command::INVALID);
});

it('performs no deletion and shows no confirmation prompt in dry-run mode', function (): void {
    recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: new DateTimeImmutable('-30 days')));

    $this->artisan('laravel-trace:prune', ['--days' => 7, '--dry-run' => true])
        ->assertExitCode(Command::SUCCESS);

    expect(TraceRecord::query()->count())->toBe(1);
});

it('skips the confirmation prompt with --force', function (): void {
    recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: new DateTimeImmutable('-30 days')));

    // No expectsConfirmation() set up: if the command tried to prompt in a
    // non-interactive test run without --force, this would fail/hang.
    $this->artisan('laravel-trace:prune', ['--days' => 7, '--force' => true])
        ->assertExitCode(Command::SUCCESS);

    expect(TraceRecord::query()->count())->toBe(0);
});

it('aborts without deleting when the confirmation is declined', function (): void {
    // --before gives a fixed, deterministic cutoff so the confirmation
    // text (which embeds it) can be matched exactly without any risk of a
    // clock tick between building the expectation and the command running.
    recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: new DateTimeImmutable('2020-01-01 00:00:00')));

    $this->artisan('laravel-trace:prune', ['--before' => '2025-01-01 00:00:00'])
        ->expectsConfirmation(
            'This will permanently delete completed/failed traces (and their spans) started before '.
            '2025-01-01 00:00:00, using the "database" storage driver. Continue?',
            'no',
        )
        ->assertExitCode(Command::FAILURE);

    expect(TraceRecord::query()->count())->toBe(1);
});

it('explains itself and succeeds when the memory driver has nothing to prune', function (): void {
    config()->set('laravel-trace.storage.driver', 'memory');

    $this->artisan('laravel-trace:prune', ['--days' => 7, '--force' => true])
        ->expectsOutputToContain('memory driver')
        ->assertExitCode(Command::SUCCESS);
});

// `expectsOutputToContain()` intercepts writeln()/write() calls on a mocked
// OutputStyle; the "Illuminate\Console\View\Components" factory that
// twoColumnDetail() belongs to renders through a different path that mock
// does not capture. Asserting on that summary content therefore goes
// through Artisan::call() + Artisan::output(), which reflects exactly what
// a real invocation prints.

it('prints a summary with the driver, cutoff, mode and matched counts', function (): void {
    recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: new DateTimeImmutable('-30 days')));

    $exitCode = Artisan::call('laravel-trace:prune', ['--days' => 7, '--dry-run' => true]);
    $output = Artisan::output();

    expect($exitCode)->toBe(Command::SUCCESS)
        ->and($output)->toContain('Driver')
        ->and($output)->toContain('database')
        ->and($output)->toContain('Mode')
        ->and($output)->toContain('Dry run')
        ->and($output)->toContain('Cutoff')
        ->and($output)->toContain('Would delete traces')
        ->and($output)->toContain('Would delete spans');
});

it('phrases a real run as deleted rather than would-delete', function (): void {
    recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: new DateTimeImmutable('-30 days')));

    $exitCode = Artisan::call('laravel-trace:prune', ['--days' => 7, '--force' => true]);
    $output = Artisan::output();

    expect($exitCode)->toBe(Command::SUCCESS)
        ->and($output)->toContain('Deleted traces')
        ->and($output)->toContain('Deleted spans');
});

// --- Running trace grace period ------------------------------------------------

it('never prunes a running trace and prints no running cutoff while the grace period is unset', function (): void {
    expect(config('laravel-trace.storage.retention.running_grace_hours'))->toBeNull();

    recordTrace(makeTrace(status: TraceStatus::Running, startedAt: new DateTimeImmutable('-30 days')));

    $exitCode = Artisan::call('laravel-trace:prune', ['--days' => 7, '--force' => true]);

    expect($exitCode)->toBe(Command::SUCCESS)
        ->and(Artisan::output())->not->toContain('Running cutoff')
        ->and(TraceRecord::query()->count())->toBe(1);
});

it('names the effective running cutoff in the confirmation prompt when a grace period is set', function (): void {
    // A one-hour grace period ends long after the fixed --before cutoff,
    // so the effective running cutoff is clamped to --before itself.
    config()->set('laravel-trace.storage.retention.running_grace_hours', 1);

    recordTrace(makeTrace(status: TraceStatus::Running, startedAt: new DateTimeImmutable('2020-01-01 00:00:00')));

    $this->artisan('laravel-trace:prune', ['--before' => '2025-01-01 00:00:00'])
        ->expectsConfirmation(
            'This will permanently delete completed/failed traces (and their spans) started before '.
            '2025-01-01 00:00:00, and running traces (and their spans) started before '.
            '2025-01-01 00:00:00, using the "database" storage driver. Continue?',
            'no',
        )
        ->assertExitCode(Command::FAILURE);

    expect(TraceRecord::query()->count())->toBe(1);
});

it('prints the effective running cutoff in the summary when a grace period is set', function (): void {
    // 720 hours of grace against a 7-day retention cutoff: the grace
    // cutoff is the earlier one, so it is what the summary must show.
    config()->set('laravel-trace.storage.retention.running_grace_hours', 720);

    $earliest = new DateTimeImmutable('-720 hours');
    $exitCode = Artisan::call('laravel-trace:prune', ['--days' => 7, '--dry-run' => true]);
    $latest = new DateTimeImmutable('-720 hours');

    $output = Artisan::output();
    $matched = preg_match('/Running cutoff\W+(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6})/', $output, $matches);

    expect($exitCode)->toBe(Command::SUCCESS)
        ->and($matched)->toBe(1);

    $printed = new DateTimeImmutable($matches[1]);

    expect($printed >= $earliest)->toBeTrue()
        ->and($printed <= $latest)->toBeTrue();
});

it('protects running traces inside the grace period from an aggressive cutoff', function (string $path): void {
    config()->set('laravel-trace.storage.retention.running_grace_hours', 48);

    $recentRunning = recordTrace(makeTrace(status: TraceStatus::Running, startedAt: new DateTimeImmutable('-30 hours')));
    recordTrace(makeTrace(status: TraceStatus::Running, startedAt: new DateTimeImmutable('-50 hours')));
    recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: new DateTimeImmutable('-30 hours')));

    if ($path === 'configured days') {
        config()->set('laravel-trace.storage.retention.enabled', true);
        config()->set('laravel-trace.storage.retention.days', 1);
    }

    $arguments = match ($path) {
        'configured days' => [],
        '--days' => ['--days' => 1],
        '--before' => ['--before' => (new DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s')],
    };

    $this->artisan('laravel-trace:prune', [...$arguments, '--force' => true])
        ->assertExitCode(Command::SUCCESS);

    expect(TraceRecord::query()->pluck('id')->all())->toBe([$recentRunning->id->value]);
})->with(['configured days', '--days', '--before']);

it('reports the same running-trace matches in a dry run as in the real run', function (): void {
    config()->set('laravel-trace.storage.retention.running_grace_hours', 24);

    recordTrace(makeTrace(status: TraceStatus::Running, startedAt: new DateTimeImmutable('-30 days')));
    recordTrace(makeTrace(status: TraceStatus::Running, startedAt: new DateTimeImmutable('-1 hour')));

    Artisan::call('laravel-trace:prune', ['--days' => 7, '--dry-run' => true]);
    $dryOutput = Artisan::output();

    expect(TraceRecord::query()->count())->toBe(2);

    Artisan::call('laravel-trace:prune', ['--days' => 7, '--force' => true]);
    $realOutput = Artisan::output();

    expect($dryOutput)->toMatch('/Would delete traces\W+1\b/')
        ->and($realOutput)->toMatch('/Deleted traces\W+1\b/')
        ->and(TraceRecord::query()->count())->toBe(1);
});

it('accepts whole-hour grace periods given as integers or environment strings', function (mixed $hours): void {
    config()->set('laravel-trace.storage.retention.running_grace_hours', $hours);

    $this->artisan('laravel-trace:prune', ['--days' => 7, '--dry-run' => true])
        ->assertExitCode(Command::SUCCESS);
})->with([
    'int 1' => 1,
    'string 1' => '1',
    'string 24' => '24',
    'int maximum' => 876_000,
    'string maximum' => '876000',
]);

it('rejects a malformed grace period without pruning anything', function (mixed $hours): void {
    config()->set('laravel-trace.storage.retention.running_grace_hours', $hours);

    recordTrace(makeTrace(status: TraceStatus::Completed, startedAt: new DateTimeImmutable('-30 days')));
    recordTrace(makeTrace(status: TraceStatus::Running, startedAt: new DateTimeImmutable('-30 days')));

    $this->artisan('laravel-trace:prune', ['--days' => 7, '--force' => true])
        ->expectsOutputToContain('Invalid running grace hours')
        ->assertExitCode(Command::INVALID);

    expect(TraceRecord::query()->count())->toBe(2);
})->with([
    'zero' => 0,
    'negative' => -1,
    'string zero' => '0',
    'string negative' => '-1',
    'fraction' => 1.5,
    'whole float' => 2.0,
    'string fraction' => '1.5',
    'string whole float' => '2.0',
    'exponent' => '1e2',
    'leading zero' => '01',
    'leading space' => ' 1',
    'trailing space' => '1 ',
    'plus sign' => '+1',
    'empty string' => '',
    'word' => 'abc',
    'true' => true,
    'false' => false,
    'array' => [[24]],
]);

it('rejects a grace period too large for safe date arithmetic', function (mixed $hours): void {
    config()->set('laravel-trace.storage.retention.running_grace_hours', $hours);

    $this->artisan('laravel-trace:prune', ['--days' => 7, '--force' => true])
        ->expectsOutputToContain('Invalid running grace hours')
        ->assertExitCode(Command::INVALID);
})->with([
    'one past the maximum' => 876_001,
    'string one past the maximum' => '876001',
    'PHP_INT_MAX' => PHP_INT_MAX,
    'beyond PHP_INT_MAX' => '99999999999999999999999',
]);

it('keeps running traces inside the grace period when --before carries a timezone offset', function (): void {
    // --before three hours ago, written in +05:00, reads as two hours *ahead*
    // of UTC wall-clock time. It is earlier than the grace cutoff, so it is
    // also the effective running cutoff; comparing it as wall-clock time
    // would delete a running trace only 30 minutes old.
    config()->set('laravel-trace.storage.retention.running_grace_hours', 1);

    $recentRunning = recordTrace(makeTrace(status: TraceStatus::Running, startedAt: new DateTimeImmutable('-30 minutes')));
    recordTrace(makeTrace(status: TraceStatus::Running, startedAt: new DateTimeImmutable('-4 hours')));

    $before = (new DateTimeImmutable('-3 hours'))->setTimezone(new DateTimeZone('+05:00'))->format('Y-m-d\TH:i:sP');

    $this->artisan('laravel-trace:prune', ['--before' => $before, '--force' => true])
        ->assertExitCode(Command::SUCCESS);

    expect(TraceRecord::query()->pluck('id')->all())->toBe([$recentRunning->id->value]);
});

// --- Grace period arithmetic --------------------------------------------------------
//
// The grace period is elapsed time. Elapsed durations are asserted on Unix
// timestamps (plus microseconds), not on formatted local times.

function elapsedMicroseconds(DateTimeImmutable $from, DateTimeImmutable $to): int
{
    return ($to->getTimestamp() - $from->getTimestamp()) * 1_000_000
        + ((int) $to->format('u') - (int) $from->format('u'));
}

it('subtracts the grace period as elapsed hours', function (string $now, string $timezone, int $hours): void {
    $reference = new DateTimeImmutable($now, new DateTimeZone($timezone));

    $cutoff = PruneTracesCommand::runningGraceCutoff($reference, $hours);

    expect(elapsedMicroseconds($cutoff, $reference))->toBe($hours * 3_600 * 1_000_000)
        ->and($cutoff->format('u'))->toBe($reference->format('u'))
        ->and($cutoff->getTimezone()->getName())->toBe($timezone);
})->with([
    // 02:00 EST jumps to 03:00 EDT on 8 March 2026; wall-clock subtraction
    // of one hour from 03:30 EDT would land on 03:30 again (zero elapsed).
    'spring forward, 1 hour across the gap' => ['2026-03-08 03:30:00.500000', 'America/New_York', 1],
    'spring forward, 24 hours across the gap' => ['2026-03-08 12:00:00.250000', 'America/New_York', 24],
    // 02:00 EDT falls back to 01:00 EST on 1 November 2026.
    'fall back, 24 hours across the overlap' => ['2026-11-01 12:00:00.125000', 'America/New_York', 24],
    'ordinary UTC' => ['2026-06-15 12:00:00.123456', 'UTC', 5],
]);

it('subtracts one elapsed hour from the second pass of a fall-back hour', function (): void {
    // 06:30Z is 01:30 EST, the *second* 01:30 in New York that day.
    $reference = (new DateTimeImmutable('2026-11-01 06:30:00.750000', new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone('America/New_York'));

    $cutoff = PruneTracesCommand::runningGraceCutoff($reference, 1);

    expect(elapsedMicroseconds($cutoff, $reference))->toBe(3_600 * 1_000_000)
        ->and($cutoff->getTimestamp())->toBe((new DateTimeImmutable('2026-11-01 05:30:00', new DateTimeZone('UTC')))->getTimestamp())
        ->and($cutoff->format('u'))->toBe('750000');
});

it('subtracts the maximum accepted grace period exactly', function (): void {
    $reference = new DateTimeImmutable('2026-11-30 12:00:00.654321', new DateTimeZone('UTC'));

    $cutoff = PruneTracesCommand::runningGraceCutoff($reference, PruneTracesCommand::MAX_RUNNING_GRACE_HOURS);

    expect(elapsedMicroseconds($cutoff, $reference))->toBe(PruneTracesCommand::MAX_RUNNING_GRACE_HOURS * 3_600 * 1_000_000)
        ->and($cutoff->format('Y-m-d H:i:s.u'))->toBe('1926-12-25 12:00:00.654321');
});

it('ignores a malformed grace period while retention is disabled and nothing overrides it', function (): void {
    config()->set('laravel-trace.storage.retention.running_grace_hours', 'not-a-number');

    recordTrace(makeTrace(status: TraceStatus::Running, startedAt: new DateTimeImmutable('-30 days')));

    $this->artisan('laravel-trace:prune')
        ->assertExitCode(Command::SUCCESS);

    expect(TraceRecord::query()->count())->toBe(1);
});
