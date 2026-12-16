<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Liberu\Foundation\Integrations\Enums\SocialPlatform;
use Liberu\Foundation\Integrations\Models\Webhook;
use Liberu\Foundation\Integrations\Models\WebhookDelivery;
use Liberu\Foundation\Integrations\Services\WebhookService;
use Liberu\Foundation\Integrations\Support\SsrfGuard;
use Liberu\Foundation\Organizations\Models\Team;

it('registers, updates, signs, dispatches, and auto-disables webhooks', function (): void {
    $user = User::factory()->create();
    $team = Team::factory()->create(['user_id' => $user->getKey()]);
    $service = new WebhookService();

    $webhook = $service->register([
        'name' => 'CRM Events',
        'url' => 'https://hooks.example.test/events',
        'events' => ['contact.created'],
        'secret' => 'initial-secret',
        'team_id' => $team->getKey(),
        'user_id' => $user->getKey(),
    ]);

    expect($webhook)->toBeInstanceOf(Webhook::class)
        ->and($webhook->is_active)->toBeTrue()
        ->and($webhook->failure_count)->toBe(0);

    $updated = $service->update($webhook, [
        'name' => 'CRM Events Updated',
        'events' => ['contact.created', 'contact.updated'],
    ]);

    expect($updated->name)->toBe('CRM Events Updated')
        ->and($updated->events)->toBe(['contact.created', 'contact.updated']);

    $newSecret = $service->regenerateSecret($updated);
    $body = '{"event":"contact.created"}';
    $expectedSig = 'sha256='.hash_hmac('sha256', $body, $newSecret);

    expect($service->verifySignature($body, $expectedSig, $newSecret))->toBeTrue()
        ->and($service->verifySignature($body, 'sha256=invalid', $newSecret))->toBeFalse();

    Http::fake([
        'https://hooks.example.test/events' => Http::sequence()
            ->push(['ok' => true], 200)
            ->push(['error' => 'upstream'], 500)
            ->push(['error' => 'upstream'], 500)
            ->whenEmpty(fn () => throw new ConnectionException('Connection refused')),
    ]);

    $service->dispatch('contact.created', ['id' => 1]);
    $updated->refresh();

    expect($updated->last_triggered_at)->not->toBeNull()
        ->and($updated->failure_count)->toBe(0)
        ->and($updated->deliveries()->count())->toBe(1);

    $firstDelivery = $updated->deliveries()->first();
    expect($firstDelivery)->toBeInstanceOf(WebhookDelivery::class)
        ->and($firstDelivery->success)->toBeTrue()
        ->and($firstDelivery->status_code)->toBe(200)
        ->and($firstDelivery->webhook->getKey())->toBe($updated->getKey());

    expect($service->send($updated, 'contact.created', ['id' => 2]))->toBeFalse();
    $updated->refresh();
    expect($updated->failure_count)->toBe(1)
        ->and($updated->is_active)->toBeTrue();

    $updated->update(['failure_count' => 9]);
    expect($service->send($updated, 'contact.created', ['id' => 3]))->toBeFalse();
    $updated->refresh();
    expect($updated->failure_count)->toBe(10)
        ->and($updated->is_active)->toBeFalse();

    expect($service->send($updated, 'contact.created', ['id' => 4]))->toBeFalse();
    expect(WebhookDelivery::query()->where('webhook_id', $updated->getKey())->whereNull('status_code')->exists())->toBeTrue();
});

it('exposes all social platform labels, options, and values', function (): void {
    $options = SocialPlatform::options();
    $values = SocialPlatform::values();

    expect($options)->toHaveCount(count(SocialPlatform::cases()))
        ->and($values)->toHaveCount(count(SocialPlatform::cases()))
        ->and(SocialPlatform::Twitter->label())->toBe('Twitter/X')
        ->and(SocialPlatform::GoogleBusiness->label())->toBe('Google Business')
        ->and($options['facebook'])->toBe('Facebook')
        ->and($values)->toContain('bluesky', 'threads', 'slack');
});

it('guards outbound identity provider URLs against SSRF', function (): void {
    SsrfGuard::assertPublicHttps('https://93.184.216.34/.well-known/openid-configuration');

    expect(fn () => SsrfGuard::assertPublicHttps('http://93.184.216.34/oidc'))
        ->toThrow(InvalidArgumentException::class, 'valid https URL');

    foreach ([
        'https://localhost/oidc',
        'https://auth.localhost/oidc',
        'https://127.0.0.1/oidc',
        'https://10.0.0.1/oidc',
        'https://169.254.169.254/latest/meta-data',
    ] as $blockedUrl) {
        expect(fn () => SsrfGuard::assertPublicHttps($blockedUrl))
            ->toThrow(InvalidArgumentException::class, 'non-public address');
    }
});
