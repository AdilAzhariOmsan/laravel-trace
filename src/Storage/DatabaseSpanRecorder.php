<?php

declare(strict_types=1);

namespace AdilAzhari\LaravelTrace\Storage;

use AdilAzhari\LaravelTrace\Config\ConfigBoolean;
use AdilAzhari\LaravelTrace\Contracts\SpanRecorder;
use AdilAzhari\LaravelTrace\Models\SpanRecord;
use AdilAzhari\LaravelTrace\Models\TraceRecord;
use AdilAzhari\LaravelTrace\Span\Span;
use AdilAzhari\LaravelTrace\Trace\Trace;
use AdilAzhari\LaravelTrace\Trace\TraceStatus;
use AdilAzhari\LaravelTrace\Tracing\Tracer;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Persists spans to the database, keyed by span ID so a duplicate record for
 * the same span replaces rather than duplicates it.
 *
 * `laravel_trace_spans.trace_id` has a foreign key to `laravel_traces.id`.
 * A span belonging to a trace that owns no local {@see Trace}
 * object — a request or queue job continuing a trace propagated from
 * upstream — would otherwise violate that constraint, since nothing ever
 * calls {@see Tracer::start()} for it. This
 * recorder ensures a placeholder trace row exists before inserting the span
 * in that case; it stays `running` since only the owning service ever
 * completes it.
 *
 * Never lets a storage failure escape into the host application unless
 * swallowing is disabled: see {@see DatabaseTraceRecorder} for the same
 * failure-isolation and cooldown behaviour. This recorder owns its own
 * {@see WriteCooldown}, so a failed span write never suppresses trace
 * writes, and vice versa.
 */
final class DatabaseSpanRecorder implements SpanRecorder
{
    public function __construct(
        private readonly ConfigRepository $config,
        private readonly LoggerInterface $logger,
        private readonly SpanRecordMapper $mapper,
        private readonly WriteCooldown $cooldown = new WriteCooldown,
    ) {}

    public function record(Span $span): void
    {
        $swallowExceptions = $this->swallowsExceptions();

        if ($swallowExceptions && ! $this->cooldown->allows()) {
            return;
        }

        try {
            RecordsWithoutTracing::run(function () use ($span): void {
                $this->ensureTraceExists($span);

                SpanRecord::on($this->connection())
                    ->updateOrCreate(
                        ['id' => $span->id->value],
                        $this->mapper->toAttributes($span),
                    );
            });
        } catch (Throwable $exception) {
            if (! $swallowExceptions) {
                throw $exception;
            }

            // Tripped before logging, so anything the log handler records
            // through this recorder is suppressed rather than attempted.
            $this->cooldown->trip();

            $this->warn('laravel-trace: failed to persist a span to the database.', $exception);
        }
    }

    private function ensureTraceExists(Span $span): void
    {
        TraceRecord::on($this->connection())->firstOrCreate(
            ['id' => $span->traceId->value],
            [
                'name' => 'unknown',
                'status' => TraceStatus::Running->value,
                'started_at' => $span->startedAt,
            ],
        );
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
