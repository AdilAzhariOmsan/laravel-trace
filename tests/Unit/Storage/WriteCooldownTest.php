<?php

declare(strict_types=1);

use AdilAzhari\LaravelTrace\Storage\WriteCooldown;

/**
 * A hand-advanced clock: every test here controls time explicitly and
 * never sleeps. `null` stands for "no reading available"; setting `throws`
 * makes the clock fail outright.
 */
function unitCooldownClock(): object
{
    return new class
    {
        public ?float $now = 0.0;

        public bool $throws = false;
    };
}

function unitCooldownOn(object $clock): WriteCooldown
{
    return new WriteCooldown(function () use ($clock): ?float {
        if ($clock->throws) {
            throw new RuntimeException('clock is down');
        }

        return $clock->now;
    });
}

it('lasts ten seconds', function (): void {
    expect(WriteCooldown::DURATION_SECONDS)->toBe(10.0);
});

it('allows writes before it has ever been tripped', function (): void {
    expect(unitCooldownOn(unitCooldownClock())->allows())->toBeTrue();
});

it('suppresses writes until the deadline and allows them exactly at it', function (): void {
    $clock = unitCooldownClock();
    $clock->now = 5.0;
    $cooldown = unitCooldownOn($clock);

    $cooldown->trip();

    $clock->now = 5.0 + WriteCooldown::DURATION_SECONDS - 0.001;
    expect($cooldown->allows())->toBeFalse();

    $clock->now = 5.0 + WriteCooldown::DURATION_SECONDS;
    expect($cooldown->allows())->toBeTrue();
});

it('does not move the deadline when checked during the window', function (): void {
    $clock = unitCooldownClock();
    $cooldown = unitCooldownOn($clock);

    $cooldown->trip();

    foreach ([0.001, 1.0, WriteCooldown::DURATION_SECONDS - 0.001] as $now) {
        $clock->now = $now;
        expect($cooldown->allows())->toBeFalse();
    }

    $clock->now = WriteCooldown::DURATION_SECONDS;
    expect($cooldown->allows())->toBeTrue();
});

it('starts a fresh window from the moment it is tripped again after expiry', function (): void {
    $clock = unitCooldownClock();
    $cooldown = unitCooldownOn($clock);

    $cooldown->trip();

    $clock->now = WriteCooldown::DURATION_SECONDS;
    $cooldown->trip();

    $clock->now = 2 * WriteCooldown::DURATION_SECONDS - 0.001;
    expect($cooldown->allows())->toBeFalse();

    $clock->now = 2 * WriteCooldown::DURATION_SECONDS;
    expect($cooldown->allows())->toBeTrue();
});

it('stays allowed until tripped when using the default monotonic clock', function (): void {
    expect((new WriteCooldown)->allows())->toBeTrue();
});

it('suppresses for the full window when tripped on the default monotonic clock', function (): void {
    $cooldown = new WriteCooldown;

    $cooldown->trip();

    // The real clock cannot advance ten seconds within this test.
    expect($cooldown->allows())->toBeFalse();
});

describe('unavailable clock', function (): void {
    it('converts an hrtime reading to seconds, and false to no reading', function (): void {
        expect(WriteCooldown::secondsFromHrtime(false))->toBeNull()
            ->and(WriteCooldown::secondsFromHrtime(12_500_000_000))->toBe(12.5)
            ->and(WriteCooldown::secondsFromHrtime(12_500_000_000.0))->toBe(12.5);
    });

    it('starts no window when tripped without a reading', function (?float $reading, bool $throws): void {
        $clock = unitCooldownClock();
        $clock->now = $reading;
        $clock->throws = $throws;
        $cooldown = unitCooldownOn($clock);

        $cooldown->trip();

        // Readings return at the same instant: no deadline was stored.
        $clock->now = 0.0;
        $clock->throws = false;

        expect($cooldown->allows())->toBeTrue();
    })->with([
        'null reading' => [null, false],
        'NAN reading' => [NAN, false],
        'INF reading' => [INF, false],
        'throwing clock' => [0.0, true],
    ]);

    it('fails open during an existing window and resumes it when readings recover', function (): void {
        $clock = unitCooldownClock();
        $cooldown = unitCooldownOn($clock);

        $cooldown->trip();

        $clock->now = null;
        expect($cooldown->allows())->toBeTrue();

        $clock->now = 1.0;
        $clock->throws = true;
        expect($cooldown->allows())->toBeTrue();

        // Recovered inside the original window: it still applies.
        $clock->throws = false;
        $clock->now = WriteCooldown::DURATION_SECONDS - 0.001;
        expect($cooldown->allows())->toBeFalse();

        $clock->now = WriteCooldown::DURATION_SECONDS;
        expect($cooldown->allows())->toBeTrue();
    });

    it('keeps the existing deadline when tripped while the clock is unavailable', function (): void {
        $clock = unitCooldownClock();
        $cooldown = unitCooldownOn($clock);

        $cooldown->trip();

        $clock->now = 3.0;
        $clock->throws = true;
        $cooldown->trip();

        $clock->throws = false;
        $clock->now = WriteCooldown::DURATION_SECONDS;

        expect($cooldown->allows())->toBeTrue();
    });
});
