<?php

declare(strict_types=1);

use AdilAzhari\LaravelTrace\Contracts\Tracer;
use AdilAzhari\LaravelTrace\Http\Middleware\TraceRequest;
use AdilAzhari\LaravelTrace\Models\SpanRecord;
use AdilAzhari\LaravelTrace\Models\TraceRecord;
use AdilAzhari\LaravelTrace\Span\Span;
use AdilAzhari\LaravelTrace\Span\SpanType;
use AdilAzhari\LaravelTrace\Storage\DatabaseSpanRecorder;
use AdilAzhari\LaravelTrace\Storage\DatabaseTraceRecorder;
use AdilAzhari\LaravelTrace\Storage\RecordsWithoutTracing;
use AdilAzhari\LaravelTrace\Storage\SpanRecordMapper;
use AdilAzhari\LaravelTrace\Storage\TraceRecordMapper;
use AdilAzhari\LaravelTrace\Storage\WriteCooldown;
use AdilAzhari\LaravelTrace\Trace\Trace;
use AdilAzhari\LaravelTrace\Trace\TraceId;
use AdilAzhari\LaravelTrace\Trace\TraceStatus;
use AdilAzhari\LaravelTrace\Tracing\InMemorySpanRecorder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Psr\Log\AbstractLogger;

/*
 * Every cooldown test drives time through a hand-advanced clock: nothing
 * here sleeps or relies on how long the test takes to run.
 */

function storageClock(): object
{
    return new class
    {
        public ?float $now = 0.0;
    };
}

function cooldownOn(object $clock): WriteCooldown
{
    return new WriteCooldown(fn (): ?float => $clock->now);
}

/**
 * Makes the container build every WriteCooldown on the given clock, and
 * drops any recorder singleton already resolved so the next resolution
 * picks that up.
 */
function bindCooldownClock(object $clock): void
{
    app()->bind(WriteCooldown::class, fn (): WriteCooldown => cooldownOn($clock));
    app()->forgetInstance(DatabaseSpanRecorder::class);
    app()->forgetInstance(DatabaseTraceRecorder::class);
}

/**
 * A failure injected through a model's `saving` event, so the tables stay
 * intact and every write that actually reaches persistence is counted.
 */
function failingSaves(string $model): object
{
    $switch = new class
    {
        public bool $failing = true;

        public int $attempts = 0;

        public RuntimeException $exception;
    };

    $switch->exception = new RuntimeException('injected persistence failure');

    $model::saving(function () use ($switch): void {
        $switch->attempts++;

        if ($switch->failing) {
            throw $switch->exception;
        }
    });

    return $switch;
}

/**
 * Records every warning *attempt* before running `$onLog`; only an attempt
 * whose callback did not throw counts as an emitted record.
 */
function spyLogger(?Closure $onLog = null): AbstractLogger
{
    return new class($onLog) extends AbstractLogger
    {
        /** @var list<array<mixed>> */
        public array $attempts = [];

        /** @var list<array<mixed>> */
        public array $emitted = [];

        public function __construct(private readonly ?Closure $onLog) {}

        /**
         * @param  array<mixed>  $context
         */
        public function log(mixed $level, string|Stringable $message, array $context = []): void
        {
            $this->attempts[] = $context;

            if ($this->onLog !== null) {
                ($this->onLog)($context);
            }

            $this->emitted[] = $context;
        }
    };
}

function spanRecorderWith(WriteCooldown $cooldown, ?AbstractLogger $logger = null): DatabaseSpanRecorder
{
    return new DatabaseSpanRecorder(config(), $logger ?? spyLogger(), app(SpanRecordMapper::class), $cooldown);
}

function traceRecorderWith(WriteCooldown $cooldown, ?AbstractLogger $logger = null): DatabaseTraceRecorder
{
    return new DatabaseTraceRecorder(config(), $logger ?? spyLogger(), app(TraceRecordMapper::class), $cooldown);
}

function anySpan(?TraceId $traceId = null): Span
{
    return Span::start($traceId ?? TraceId::generate(), 'ReserveInventory', SpanType::Action);
}

function readCooldownOf(object $recorder): WriteCooldown
{
    return (fn (): WriteCooldown => $this->cooldown)->call($recorder);
}

it('keeps a traced http request working when the trace table is missing', function (): void {
    config()->set('laravel-trace.storage.driver', 'database');

    Log::shouldReceive('warning')->atLeast()->once();

    // Drop the tables the database recorder writes to, simulating a
    // misconfigured or not-yet-migrated storage setup.
    Schema::dropIfExists('laravel_trace_spans');
    Schema::dropIfExists('laravel_traces');

    Route::middleware(TraceRequest::class)
        ->get('/trace-storage-failure-test', fn () => response()->json(['ok' => true]));

    $this->get('/trace-storage-failure-test')->assertSuccessful();
});

it('rethrows storage exceptions when swallow_exceptions is disabled', function (): void {
    config()->set('laravel-trace.storage.driver', 'database');
    config()->set('laravel-trace.storage.database.swallow_exceptions', false);

    Schema::dropIfExists('laravel_trace_spans');
    Schema::dropIfExists('laravel_traces');

    $recorder = app(DatabaseTraceRecorder::class);

    expect(fn () => $recorder->record(Trace::start('CreateOrder')))
        ->toThrow(QueryException::class);
});

it('treats a string "false" the same as boolean false for swallow_exceptions', function (): void {
    // `(bool) 'false'` is `true` in plain PHP - a value that could come from
    // `.env` via `LARAVEL_TRACE_STORAGE_DATABASE_SWALLOW_EXCEPTIONS` must
    // still disable swallowing when read as the literal string "false".
    config()->set('laravel-trace.storage.driver', 'database');
    config()->set('laravel-trace.storage.database.swallow_exceptions', 'false');

    Schema::dropIfExists('laravel_trace_spans');
    Schema::dropIfExists('laravel_traces');

    $recorder = app(DatabaseTraceRecorder::class);

    expect(fn () => $recorder->record(Trace::start('CreateOrder')))
        ->toThrow(QueryException::class);
});

describe('cooldown suppression', function (): void {
    it('issues no query for the rest of the window after a swallowed failure', function (): void {
        $failure = failingSaves(SpanRecord::class);
        $logger = spyLogger();
        $recorder = spanRecorderWith(cooldownOn(storageClock()), $logger);

        DB::enableQueryLog();

        $recorder->record(anySpan());

        $queriesAfterFailure = count(DB::getQueryLog());
        $traceId = TraceId::generate();

        // Neither the same trace nor an unrelated one gets a query in.
        $recorder->record(anySpan($traceId));
        $recorder->record(anySpan($traceId));
        $recorder->record(anySpan());

        expect(count(DB::getQueryLog()))->toBe($queriesAfterFailure)
            ->and($failure->attempts)->toBe(1)
            ->and($logger->attempts)->toHaveCount(1);
    });

    it('makes one failed attempt per window however trace ids interleave', function (): void {
        $failure = failingSaves(SpanRecord::class);
        $logger = spyLogger();
        $recorder = spanRecorderWith(cooldownOn(storageClock()), $logger);

        $traceA = TraceId::generate();
        $traceB = TraceId::generate();

        foreach ([$traceA, $traceB, $traceA, $traceB] as $traceId) {
            $recorder->record(anySpan($traceId));
        }

        expect($failure->attempts)->toBe(1)
            ->and($logger->attempts)->toHaveCount(1);
    });

    it('lets the same trace persist again once the window expires', function (): void {
        $failure = failingSaves(SpanRecord::class);
        $clock = storageClock();
        $recorder = spanRecorderWith(cooldownOn($clock));
        $traceId = TraceId::generate();

        $recorder->record(anySpan($traceId));

        $failure->failing = false;
        $clock->now = WriteCooldown::DURATION_SECONDS;

        $span = anySpan($traceId);
        $recorder->record($span);

        expect(SpanRecord::query()->find($span->id->value))->not->toBeNull();
    });

    it('recovers trace writes after the storage connection is fixed', function (): void {
        $clock = storageClock();
        $logger = spyLogger();
        $recorder = traceRecorderWith(cooldownOn($clock), $logger);

        config()->set('laravel-trace.storage.database.connection', 'missing');
        $recorder->record(Trace::start('Broken'));

        config()->set('laravel-trace.storage.database.connection', null);

        // Fixed, but still inside the window: suppressed and lost.
        $lost = Trace::start('DuringCooldown');
        $recorder->record($lost);

        $clock->now = WriteCooldown::DURATION_SECONDS;

        $recovered = Trace::start('AfterCooldown');
        $recorder->record($recovered);

        expect($logger->attempts)->toHaveCount(1)
            ->and($logger->attempts[0]['exception'])->toBeInstanceOf(InvalidArgumentException::class)
            ->and(TraceRecord::query()->find($lost->id->value))->toBeNull()
            ->and(TraceRecord::query()->find($recovered->id->value))->not->toBeNull();
    });

    it('recovers span writes after missing tables are migrated', function (): void {
        $clock = storageClock();
        $recorder = spanRecorderWith(cooldownOn($clock));

        Schema::dropIfExists('laravel_trace_spans');
        Schema::dropIfExists('laravel_traces');

        $recorder->record(anySpan());

        (require __DIR__.'/../../../database/migrations/2026_01_01_000000_create_laravel_trace_tables.php')->up();

        $clock->now = WriteCooldown::DURATION_SECONDS;

        $span = anySpan();
        $recorder->record($span);

        expect(SpanRecord::query()->find($span->id->value))->not->toBeNull();
    });

    it('suppresses unrelated spans after a record-level failure, then recovers', function (): void {
        // The default test connection cannot enforce foreign keys inside
        // RefreshDatabase's open transaction (see MigrationSchemaTest), so
        // this runs against a dedicated connection that does.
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

            // Simulates the pruner deleting the trace between the recorder
            // ensuring it exists and inserting the span: a foreign-key
            // violation that is specific to this one record.
            $deleted = false;

            SpanRecord::creating(function (SpanRecord $record) use (&$deleted): void {
                if (! $deleted) {
                    $deleted = true;
                    TraceRecord::on($record->getConnectionName())->whereKey($record->trace_id)->delete();
                }
            });

            $clock = storageClock();
            $logger = spyLogger();
            $recorder = spanRecorderWith(cooldownOn($clock), $logger);

            $recorder->record(anySpan());

            // The database is healthy, but the window still costs this span.
            $collateral = anySpan();
            $recorder->record($collateral);

            $clock->now = WriteCooldown::DURATION_SECONDS;

            $recovered = anySpan();
            $recorder->record($recovered);

            expect($logger->attempts)->toHaveCount(1)
                ->and($logger->attempts[0]['exception'])->toBeInstanceOf(QueryException::class)
                ->and($logger->attempts[0]['exception']->getMessage())->toContain('FOREIGN KEY constraint failed')
                ->and(SpanRecord::on('trace_fk')->find($collateral->id->value))->toBeNull()
                ->and(SpanRecord::on('trace_fk')->find($recovered->id->value))->not->toBeNull();
        } finally {
            DB::purge('trace_fk');
            config()->set('database.connections.trace_fk', $previousConnectionConfig);
            config()->set('laravel-trace.storage.database.connection', $previousStorageConnection);
        }
    });

    it('starts a new window when the first write after expiry fails again', function (): void {
        $failure = failingSaves(SpanRecord::class);
        $clock = storageClock();
        $recorder = spanRecorderWith(cooldownOn($clock));

        $recorder->record(anySpan());

        $clock->now = WriteCooldown::DURATION_SECONDS;
        $recorder->record(anySpan());

        $clock->now = 2 * WriteCooldown::DURATION_SECONDS - 0.001;
        $recorder->record(anySpan());

        expect($failure->attempts)->toBe(2);

        $clock->now = 2 * WriteCooldown::DURATION_SECONDS;
        $recorder->record(anySpan());

        expect($failure->attempts)->toBe(3);
    });

    it('starts the window when the failure is handled, not when the write begins', function (): void {
        $clock = storageClock();
        $attempts = 0;

        // The write starts at t=0 but takes 5 seconds to fail.
        SpanRecord::saving(function () use ($clock, &$attempts): void {
            $attempts++;
            $clock->now = 5.0;

            throw new RuntimeException('injected persistence failure');
        });

        $recorder = spanRecorderWith(cooldownOn($clock));
        $recorder->record(anySpan());

        $clock->now = 5.0 + WriteCooldown::DURATION_SECONDS - 0.001;
        $recorder->record(anySpan());

        expect($attempts)->toBe(1);

        $clock->now = 5.0 + WriteCooldown::DURATION_SECONDS;
        $recorder->record(anySpan());

        expect($attempts)->toBe(2);
    });

    it('does not extend the deadline for writes it suppresses', function (): void {
        $failure = failingSaves(SpanRecord::class);
        $clock = storageClock();
        $recorder = spanRecorderWith(cooldownOn($clock));

        $recorder->record(anySpan());

        $clock->now = WriteCooldown::DURATION_SECONDS - 0.001;
        $recorder->record(anySpan());

        $failure->failing = false;
        $clock->now = WriteCooldown::DURATION_SECONDS;

        $span = anySpan();
        $recorder->record($span);

        expect($failure->attempts)->toBe(2)
            ->and(SpanRecord::query()->find($span->id->value))->not->toBeNull();
    });
});

describe('unavailable clock', function (): void {
    it('attempts every write while the clock is down, then resumes the window', function (): void {
        $failure = failingSaves(SpanRecord::class);
        $logger = spyLogger();
        $clock = storageClock();
        $throws = false;
        $recorder = spanRecorderWith(new WriteCooldown(function () use ($clock, &$throws): ?float {
            if ($throws) {
                throw new RuntimeException('clock is down');
            }

            return $clock->now;
        }), $logger);

        // Trips a window at t=0.
        $recorder->record(anySpan());

        // Down mid-window: fails open, and neither the clock failure nor
        // the write failures escape.
        $clock->now = null;
        $recorder->record(anySpan());
        $throws = true;
        $recorder->record(anySpan());

        expect($failure->attempts)->toBe(3)
            ->and($logger->attempts)->toHaveCount(3);

        // Back inside the original window: suppressed again.
        $throws = false;
        $clock->now = WriteCooldown::DURATION_SECONDS - 0.001;
        $recorder->record(anySpan());

        expect($failure->attempts)->toBe(3);

        $failure->failing = false;
        $clock->now = WriteCooldown::DURATION_SECONDS;

        $span = anySpan();
        $recorder->record($span);

        expect(SpanRecord::query()->find($span->id->value))->not->toBeNull();
    });
});

describe('cooldown ownership', function (): void {
    it('builds one cooldown per recorder through the container and keeps it across resolutions', function (): void {
        $span = app(DatabaseSpanRecorder::class);
        $trace = app(DatabaseTraceRecorder::class);

        expect(app(DatabaseSpanRecorder::class))->toBe($span)
            ->and(app(DatabaseTraceRecorder::class))->toBe($trace)
            ->and(readCooldownOf(app(DatabaseSpanRecorder::class)))->toBe(readCooldownOf($span))
            ->and(readCooldownOf($span))->not->toBe(readCooldownOf($trace))
            ->and(readCooldownOf($span)->allows())->toBeTrue();
    });

    it('keeps suppression state on the recorder singleton', function (): void {
        bindCooldownClock(storageClock());
        $failure = failingSaves(SpanRecord::class);

        app(DatabaseSpanRecorder::class)->record(anySpan());
        app(DatabaseSpanRecorder::class)->record(anySpan());

        expect($failure->attempts)->toBe(1);
    });

    it('keeps separate recorder instances independent', function (): void {
        $failure = failingSaves(SpanRecord::class);
        $clock = storageClock();
        $first = spanRecorderWith(cooldownOn($clock));
        $second = spanRecorderWith(cooldownOn($clock));

        $first->record(anySpan());
        $failure->failing = false;

        $span = anySpan();
        $second->record($span);

        expect(SpanRecord::query()->find($span->id->value))->not->toBeNull();
    });

    it('does not let a span failure suppress trace writes', function (): void {
        bindCooldownClock(storageClock());
        $failure = failingSaves(SpanRecord::class);

        app(DatabaseSpanRecorder::class)->record(anySpan());

        $trace = Trace::start('CreateOrder');
        app(DatabaseTraceRecorder::class)->record($trace);

        expect($failure->attempts)->toBe(1)
            ->and(TraceRecord::query()->find($trace->id->value))->not->toBeNull();
    });

    it('does not let a trace failure suppress span writes', function (): void {
        bindCooldownClock(storageClock());
        $failure = failingSaves(TraceRecord::class);

        app(DatabaseTraceRecorder::class)->record(Trace::start('CreateOrder'));

        $failure->failing = false;

        $span = anySpan();
        app(DatabaseSpanRecorder::class)->record($span);

        expect(SpanRecord::query()->find($span->id->value))->not->toBeNull();
    });

    it('replaces the placeholder with the real trace once its terminal write gets through', function (): void {
        config()->set('laravel-trace.storage.driver', 'database');
        $clock = storageClock();
        bindCooldownClock($clock);

        // Only the trace's initial `Running` write fails.
        $calls = 0;
        TraceRecord::saving(function () use (&$calls): void {
            if ($calls++ === 0) {
                throw new RuntimeException('injected persistence failure');
            }
        });

        $tracer = app(Tracer::class);
        $trace = $tracer->start('CreateOrder');
        $tracer->span('ReserveInventory', SpanType::Action)->close();

        expect(TraceRecord::query()->find($trace->id->value))
            ->name->toBe('unknown')
            ->status->toBe(TraceStatus::Running->value);

        $clock->now = WriteCooldown::DURATION_SECONDS;
        $tracer->completeTrace($trace);
        $tracer->clearContext();

        expect(TraceRecord::query()->find($trace->id->value))
            ->name->toBe('CreateOrder')
            ->status->toBe(TraceStatus::Completed->value);
    });
});

describe('throw mode', function (): void {
    it('rethrows every failure as the original exception object', function (): void {
        config()->set('laravel-trace.storage.database.swallow_exceptions', false);
        $failure = failingSaves(TraceRecord::class);
        $recorder = traceRecorderWith(cooldownOn(storageClock()));

        foreach ([1, 2] as $attempt) {
            try {
                $recorder->record(Trace::start('CreateOrder'));
                $this->fail('Expected the persistence failure to propagate.');
            } catch (RuntimeException $exception) {
                expect($exception)->toBe($failure->exception);
            }
        }

        expect($failure->attempts)->toBe(2);
    });

    it('rethrows every span failure as the original exception object', function (): void {
        config()->set('laravel-trace.storage.database.swallow_exceptions', false);
        $failure = failingSaves(SpanRecord::class);
        $recorder = spanRecorderWith(cooldownOn(storageClock()));

        foreach ([1, 2] as $attempt) {
            try {
                $recorder->record(anySpan());
                $this->fail('Expected the persistence failure to propagate.');
            } catch (RuntimeException $exception) {
                expect($exception)->toBe($failure->exception);
            }
        }

        // Same instant, back to swallowing: a window started by either
        // throw-mode failure would suppress this write.
        config()->set('laravel-trace.storage.database.swallow_exceptions', true);
        $failure->failing = false;

        $span = anySpan();
        $recorder->record($span);

        expect($failure->attempts)->toBe(3)
            ->and(SpanRecord::query()->find($span->id->value))->not->toBeNull();
    });

    it('bypasses an existing cooldown and never starts one', function (): void {
        $failure = failingSaves(SpanRecord::class);
        $clock = storageClock();
        $recorder = spanRecorderWith(cooldownOn($clock));

        // Trips the window at t=0 while swallowing.
        $recorder->record(anySpan());

        $clock->now = WriteCooldown::DURATION_SECONDS / 2;
        config()->set('laravel-trace.storage.database.swallow_exceptions', false);

        expect(fn () => $recorder->record(anySpan()))->toThrow(RuntimeException::class)
            ->and($failure->attempts)->toBe(2);

        // Had the throw-mode failure tripped a window, it would still be
        // running here.
        config()->set('laravel-trace.storage.database.swallow_exceptions', true);
        $failure->failing = false;
        $clock->now = WriteCooldown::DURATION_SECONDS;

        $span = anySpan();
        $recorder->record($span);

        expect(SpanRecord::query()->find($span->id->value))->not->toBeNull();
    });

    it('leaves an existing cooldown in place after a successful write', function (): void {
        $failure = failingSaves(SpanRecord::class);
        $clock = storageClock();
        $recorder = spanRecorderWith(cooldownOn($clock));

        $recorder->record(anySpan());

        config()->set('laravel-trace.storage.database.swallow_exceptions', false);
        $failure->failing = false;

        $thrownModeSpan = anySpan();
        $recorder->record($thrownModeSpan);

        // Back to swallowing before expiry: the unexpired window applies.
        config()->set('laravel-trace.storage.database.swallow_exceptions', true);
        $clock->now = WriteCooldown::DURATION_SECONDS - 0.001;

        $suppressed = anySpan();
        $recorder->record($suppressed);

        $clock->now = WriteCooldown::DURATION_SECONDS;

        $recovered = anySpan();
        $recorder->record($recovered);

        expect(SpanRecord::query()->find($thrownModeSpan->id->value))->not->toBeNull()
            ->and(SpanRecord::query()->find($suppressed->id->value))->toBeNull()
            ->and(SpanRecord::query()->find($recovered->id->value))->not->toBeNull();
    });
});

describe('logging', function (): void {
    it('logs inside the recursion guard', function (): void {
        failingSaves(SpanRecord::class);

        $guardActive = null;
        $logger = spyLogger(function () use (&$guardActive): void {
            $guardActive = RecordsWithoutTracing::active();
        });

        spanRecorderWith(cooldownOn(storageClock()), $logger)->record(anySpan());

        expect($guardActive)->toBeTrue()
            ->and(RecordsWithoutTracing::active())->toBeFalse();
    });

    it('suppresses a write the log handler makes through the same recorder', function (): void {
        $failure = failingSaves(SpanRecord::class);

        $recorder = null;
        $logger = spyLogger(function () use (&$recorder): void {
            $recorder->record(anySpan());
        });

        $recorder = spanRecorderWith(cooldownOn(storageClock()), $logger);
        $recorder->record(anySpan());

        expect($failure->attempts)->toBe(1)
            ->and($logger->attempts)->toHaveCount(1);
    });

    it('swallows a failing logger, still trips the window, and restores the guard', function (): void {
        $failure = failingSaves(TraceRecord::class);
        $logger = spyLogger(function (): void {
            throw new RuntimeException('log handler is down');
        });
        $recorder = traceRecorderWith(cooldownOn(storageClock()), $logger);

        $recorder->record(Trace::start('CreateOrder'));
        $recorder->record(Trace::start('CreateOrder'));

        expect($logger->attempts)->toHaveCount(1)
            ->and($logger->attempts[0]['exception'])->toBe($failure->exception)
            ->and($logger->emitted)->toBeEmpty()
            ->and($failure->attempts)->toBe(1)
            ->and(RecordsWithoutTracing::active())->toBeFalse();
    });

    it('swallows a failing logger on the span recorder too, still trips the window, and restores the guard', function (): void {
        $failure = failingSaves(SpanRecord::class);
        $logger = spyLogger(function (): void {
            throw new RuntimeException('log handler is down');
        });
        $recorder = spanRecorderWith(cooldownOn(storageClock()), $logger);

        $recorder->record(anySpan());
        $recorder->record(anySpan());

        expect($logger->attempts)->toHaveCount(1)
            ->and($logger->attempts[0]['exception'])->toBe($failure->exception)
            ->and($logger->emitted)->toBeEmpty()
            ->and($failure->attempts)->toBe(1)
            ->and(RecordsWithoutTracing::active())->toBeFalse();

        // Called from inside an outer guard, the previous `true` survives.
        $guardAfter = RecordsWithoutTracing::run(function () use ($recorder): bool {
            $recorder->record(anySpan());

            return RecordsWithoutTracing::active();
        });

        expect($guardAfter)->toBeTrue()
            ->and(RecordsWithoutTracing::active())->toBeFalse();
    });

    it('does not trace database queries a log handler makes while reporting a failure', function (): void {
        failingSaves(SpanRecord::class);

        $logger = spyLogger(function (): void {
            DB::select("select 'from the log handler'");
        });

        // Spans go to the in-memory driver, so the database recorder under
        // test is the only thing failing.
        app(Tracer::class)->start('CreateOrder');

        spanRecorderWith(cooldownOn(storageClock()), $logger)->record(anySpan());

        // Control: the same query outside the guard is traced.
        DB::select("select 'outside the guard'");

        $traced = collect(app(InMemorySpanRecorder::class)->all())
            ->where('name', 'database.query')
            ->map(fn (Span $span): mixed => $span->attributes['db.sql'])
            ->values()
            ->all();

        expect($logger->emitted)->toHaveCount(1)
            ->and($traced)->toBe(["select 'outside the guard'"]);
    });
});
