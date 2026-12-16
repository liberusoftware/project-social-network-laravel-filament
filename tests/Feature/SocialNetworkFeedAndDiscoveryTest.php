<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Liberu\SocialNetwork\Discovery\Actions\IndexResource;
use Liberu\SocialNetwork\Discovery\Actions\ListTrends;
use Liberu\SocialNetwork\Discovery\Actions\SearchDiscovery;
use Liberu\SocialNetwork\Discovery\Events\DiscoveryIndexUpdated;
use Liberu\SocialNetwork\Discovery\Models\DiscoveryIndex;
use Liberu\SocialNetwork\Feed\Actions\AddFeedEntry;
use Liberu\SocialNetwork\Feed\Actions\GetFeed;
use Liberu\SocialNetwork\Feed\Actions\UpdateFeedControls;
use Liberu\SocialNetwork\Feed\Events\FeedEntryAdded;
use Liberu\SocialNetwork\Feed\Models\FeedEntry;
use Liberu\SocialNetwork\Profiles\Actions\GetProfile;

it('manages feed entries, controls, ranking, filtering, and validation', function (): void {
    Event::fake([FeedEntryAdded::class]);

    $user = User::factory()->create();
    $this->actingAs($user);
    $viewer = app(GetProfile::class)->forUser($user->getKey());

    expect(fn () => app(AddFeedEntry::class)->handle($viewer, '', 'not-a-uuid'))
        ->toThrow(InvalidArgumentException::class, 'valid item reference');

    expect(fn () => app(AddFeedEntry::class)->handle($viewer, 'publication', (string) Str::uuid(), 2_000_000))
        ->toThrow(InvalidArgumentException::class, 'outside the supported range');

    $firstItemId = (string) Str::uuid();
    $secondItemId = (string) Str::uuid();
    $hiddenItemId = (string) Str::uuid();

    $low = app(AddFeedEntry::class)->handle($viewer, 'publication', $firstItemId, 10.0);
    $high = app(AddFeedEntry::class)->handle($viewer, 'event', $secondItemId, 50.0);
    app(AddFeedEntry::class)->handle($viewer, 'publication', $hiddenItemId, 100.0);

    expect($low)->toBeInstanceOf(FeedEntry::class);
    Event::assertDispatched(FeedEntryAdded::class, 3);

    $ranked = app(GetFeed::class)->handle($viewer, 10);
    expect($ranked->first()->item_id)->toBe($hiddenItemId);

    $controls = app(UpdateFeedControls::class)->handle($viewer, [
        'mode' => 'chronological',
        'filters' => ['publication', 'publication', ''],
        'hidden_items' => [$hiddenItemId],
    ]);

    expect($controls)->toBe([
        'mode' => 'chronological',
        'filters' => ['publication'],
        'hidden_items' => [$hiddenItemId],
    ]);

    $filtered = app(GetFeed::class)->handle($viewer, 10);
    expect($filtered->pluck('item_id')->all())->toBe([$firstItemId]);

    $paginated = app(GetFeed::class)->handle($viewer, 10, $low->getKey());
    expect($paginated)->toBeEmpty();

    expect(fn () => app(UpdateFeedControls::class)->handle($viewer, ['mode' => 'unsupported']))
        ->toThrow(InvalidArgumentException::class, 'feed mode is not supported');

    expect(fn () => app(UpdateFeedControls::class)->handle($viewer, [
        'mode' => 'ranked',
        'filters' => array_map(static fn (int $i): string => "type-{$i}", range(1, 21)),
    ]))->toThrow(InvalidArgumentException::class, 'exceed the configured limits');

    expect($high->rank)->toBe(50.0);
});

it('indexes discovery resources, searches with visibility checks, and computes trends', function (): void {
    Event::fake([DiscoveryIndexUpdated::class]);

    $ownerUser = User::factory()->create();
    $viewerUser = User::factory()->create();
    $owner = app(GetProfile::class)->forUser($ownerUser->getKey());
    $viewer = app(GetProfile::class)->forUser($viewerUser->getKey());

    $this->actingAs($ownerUser);

    expect(fn () => app(IndexResource::class)->handle($owner, [
        'resource_type' => '',
        'resource_id' => 'invalid',
        'body' => '',
        'visibility' => 'invalid',
    ]))->toThrow(InvalidArgumentException::class, 'discovery index payload is invalid');

    $publicEntry = app(IndexResource::class)->handle($owner, [
        'resource_type' => 'publication',
        'resource_id' => (string) Str::uuid(),
        'body' => 'Launching modular Laravel social networking',
        'visibility' => 'public',
        'terms' => ['laravel', 'filament'],
        'engagement_score' => 42,
    ]);

    $privateEntry = app(IndexResource::class)->handle($owner, [
        'resource_type' => 'publication',
        'resource_id' => (string) Str::uuid(),
        'body' => 'Private modular roadmap',
        'visibility' => 'private',
        'terms' => ['secret'],
        'engagement_score' => 99,
    ]);

    expect($publicEntry)->toBeInstanceOf(DiscoveryIndex::class)
        ->and($publicEntry->engagement_score)->toBe(42);
    Event::assertDispatched(DiscoveryIndexUpdated::class, 2);

    $ownerResults = app(SearchDiscovery::class)->handle($owner, 'modular');
    expect($ownerResults->pluck('id')->all())->toContain($publicEntry->getKey(), $privateEntry->getKey());

    $emptyResults = app(SearchDiscovery::class)->handle($owner, '   ');
    expect($emptyResults)->toBeEmpty();

    $this->actingAs($viewerUser);

    $viewerResults = app(SearchDiscovery::class)->handle($viewer, 'modular');
    expect($viewerResults->pluck('id')->all())->toBe([$publicEntry->getKey()]);

    $trends = app(ListTrends::class)->handle($viewer, 10);
    expect($trends)->toHaveKey('laravel')
        ->and($trends)->toHaveKey('filament')
        ->and($trends)->not->toHaveKey('secret');
});
