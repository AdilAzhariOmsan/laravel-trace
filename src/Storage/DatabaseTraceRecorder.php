<?php

declare(strict_types=1);

namespace AdilAzhari\LaravelTrace\Storage;

use AdilAzhari\LaravelTrace\Config\ConfigBoolean;
use AdilAzhari\LaravelTrace\Contracts\TraceRecorder;
use AdilAzhari\LaravelTrace\Models\TraceRecord;
use AdilAzhari\LaravelTrace\Trace\Trace;
use AdilAzhari\LaravelTrace\Tracing\Tracer;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Persists traces to the database, keyed by trace ID so a trace recorded
 * `Running` at {@see Tracer::start()} and
 * again with its terminal status is one row, not two.
 *
 * Never lets a storage failure escape into the host application: every write
 * is caught, logged, and swallowed (unless
 * `laravel-trace.storage.database.swallow_exceptions` is disabled, in which
 * case every failure is rethrown as-is). A swallowed failure starts a
 * {@see WriteCooldown}: writes are skipped - and lost - until it expires,
 * then the next write is attempted again. That bounds an outage to one
 * failed attempt per window for this recorder instead of one per write,
 * and lets a long-lived worker recover without a restart. Throw mode
 * ignores the cooldown entirely and never starts one.
 */
final class DatabaseTraceRecorder implements TraceRecorder
{
    public function __construct(
        private readonly ConfigRepository $config,
        private readonly LoggerInterface $logger,
        private readonly TraceRecordMapper $mapper,
        private readonly WriteCooldown $cooldown = new WriteCooldown,
    ) {}

    public function record(Trace $trace): void
    {
        $swallowExceptions = $this->swallowsExceptions();

        if ($swallowExceptions && ! $this->cooldown->allows()) {
            return;
        }

        try {
            RecordsWithoutTracing::run(
                fn () => TraceRecord::on($this->connection())
                    ->updateOrCreate(
                        ['id' => $trace->id->value],
                        $this->mapper->toAttributes($trace),
                    ),
            );
        } catch (Throwable $exception) {
            if (! $swallowExceptions) {
                throw $exception;
            }

            // Tripped before logging, so anything the log handler records
            // through this recorder is suppressed rather than attempted.
            $this->cooldown->trip();

            $this->warn('laravel-trace: failed to persist a trace to the database.', $exception);
        }
    }

    private function swallowsExceptions(): bool
    {
        return ConfigBoolean::resolve($this->config->get(
            'laravel-trace.storage.database.swallow_exceptions',
            true,
        ), true);
    }

    /**
     * Logged inside {@see RecordsWithoutTracing} so a database-backed log
     * handler's own queries are not traced. A logger that throws is
     * swallowed too: the write failure is already being swallowed, and
     * there is nowhere left to report the logger's own.
     */
    private function warn(string $message, Throwable $exception): void
    {
        try {
            RecordsWithoutTracing::run(function () use ($message, $exception): void {
                $this->logger->warning($message, ['exception' => $exception]);
            });
        } catch (Throwable) {
            // Tracing must never break the host application.
        }
    }

    private function connection(): ?string
    {
        /** @var string|null $connection */
        $connection = $this->config->get(
            'laravel-trace.storage.database.connection',
        );

        return $connection;
    }
}
