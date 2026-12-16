<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Event;
use Liberu\SocialNetwork\Analytics\Actions\BuildSnapshot;
use Liberu\SocialNetwork\Analytics\Actions\GetMetrics;
use Liberu\SocialNetwork\Analytics\Actions\RecordMetric;
use Liberu\SocialNetwork\Analytics\Events\MetricRecorded;
use Liberu\SocialNetwork\Analytics\Events\MetricSnapshotCreated;
use Liberu\SocialNetwork\Analytics\Models\AnalyticsEvent;
use Liberu\SocialNetwork\Analytics\Models\MetricSnapshot;
use Liberu\SocialNetwork\Profiles\Actions\GetProfile;
use Symfony\Component\HttpKernel\Exception\HttpException;

it('records metrics with nested private-field redaction and validates inputs', function (): void {
    Event::fake([MetricRecorded::class]);

    $admin = User::factory()->create(['email' => 'analytics-admin@example.test']);
    config()->set('app.admin_emails', ['analytics-admin@example.test']);
    $this->actingAs($admin);
    $actor = app(GetProfile::class)->forUser($admin->getKey());

    expect(fn () => app(RecordMetric::class)->handle($actor, 'INVALID METRIC!'))
        ->toThrow(InvalidArgumentException::class, 'lowercase letters');

    config()->set('social-network-analytics.maximum_dimensions', 1);
    expect(fn () => app(RecordMetric::class)->handle($actor, 'posts.created', ['a' => 1, 'b' => 2]))
        ->toThrow(InvalidArgumentException::class, 'exceed the configured limit');

    config()->set('social-network-analytics.maximum_dimensions', 32);

    $event = app(RecordMetric::class)->handle($actor, 'posts.created', [
        'surface' => 'feed',
        'email' => 'secret@example.test',
        'nested' => ['user_id' => 99, 'channel' => 'web'],
    ], 5);

    expect($event)->toBeInstanceOf(AnalyticsEvent::class)
        ->and($event->name)->toBe('posts.created')
        ->and($event->value)->toBe(5)
        ->and($event->dimensions)->toBe(['surface' => 'feed', 'nested' => ['channel' => 'web']]);

    Event::assertDispatched(MetricRecorded::class);
});

it('builds, updates, filters, and validates metric snapshots', function (): void {
    Event::fake([MetricSnapshotCreated::class]);

    $admin = User::factory()->create(['email' => 'snapshot-admin@example.test']);
    config()->set('app.admin_emails', ['snapshot-admin@example.test']);
    $this->actingAs($admin);
    $actor = app(GetProfile::class)->forUser($admin->getKey());

    expect(fn () => app(BuildSnapshot::class)->handle($actor, 'Bad Metric', '2026-01-01', '2026-01-07', 20, 10.0))
        ->toThrow(InvalidArgumentException::class, 'Metric names are invalid');

    expect(fn () => app(BuildSnapshot::class)->handle($actor, 'dau', '2026-01-10', '2026-01-01', 20, 10.0))
        ->toThrow(InvalidArgumentException::class, 'metric period is invalid');

    expect(fn () => app(BuildSnapshot::class)->handle($actor, 'dau', '2026-01-01', '2026-01-07', 2, 10.0))
        ->toThrow(HttpException::class);

    $snapshot = app(BuildSnapshot::class)->handle(
        $actor,
        'dau',
        '2026-01-01',
        '2026-01-07',
        25,
        42.5,
        ['region' => 'eu', 'email' => 'private@example.test'],
    );

    expect($snapshot)->toBeInstanceOf(MetricSnapshot::class)
        ->and($snapshot->metric)->toBe('dau')
        ->and($snapshot->cohort_size)->toBe(25)
        ->and($snapshot->dimensions)->toBe(['region' => 'eu']);

    Event::assertDispatched(MetricSnapshotCreated::class);

    $metrics = app(GetMetrics::class)->handle($actor, 'dau', 10);
    expect($metrics)->toHaveCount(1)
        ->and($metrics->first()->getKey())->toBe($snapshot->getKey());
});
