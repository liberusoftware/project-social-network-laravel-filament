<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Liberu\SocialNetwork\Profiles\Actions\GetProfile;
use Liberu\SocialNetwork\Publishing\Actions\CreatePublication;
use Liberu\SocialNetwork\Publishing\Actions\DeletePublication;
use Liberu\SocialNetwork\Publishing\Actions\ListPublications;
use Liberu\SocialNetwork\Publishing\Actions\PublishPublication;
use Liberu\SocialNetwork\Publishing\Actions\UpdatePublication;
use Liberu\SocialNetwork\Publishing\Events\PublicationPublished;
use Liberu\SocialNetwork\Publishing\Events\PublicationUpdated;
use Liberu\SocialNetwork\Publishing\Models\Publication;

it('creates, updates, publishes, lists, and deletes publications with validation', function (): void {
    Event::fake([PublicationPublished::class, PublicationUpdated::class]);

    $authorUser = User::factory()->create();
    $viewerUser = User::factory()->create();
    $author = app(GetProfile::class)->forUser($authorUser->getKey());
    $viewer = app(GetProfile::class)->forUser($viewerUser->getKey());

    $this->actingAs($authorUser);

    expect(fn () => app(CreatePublication::class)->handle($author, ['kind' => 'unknown', 'body' => 'Hi']))
        ->toThrow(InvalidArgumentException::class, 'not supported');

    expect(fn () => app(CreatePublication::class)->handle($author, ['kind' => 'post', 'audience' => 'public']))
        ->toThrow(InvalidArgumentException::class, 'requires a title or body');

    config()->set('social-network-publishing.maximum_metadata', 1);
    expect(fn () => app(CreatePublication::class)->handle($author, ['body' => 'Hi', 'metadata' => ['a' => 1, 'b' => 2]]))
        ->toThrow(InvalidArgumentException::class, 'exceeds the configured limit');
    config()->set('social-network-publishing.maximum_metadata', 64);

    $draft = app(CreatePublication::class)->handle($author, [
        'kind' => 'post',
        'audience' => 'private',
        'title' => 'Draft Title',
        'body' => 'Draft body content',
        'metadata' => ['source' => 'web'],
    ]);

    expect($draft)->toBeInstanceOf(Publication::class)
        ->and($draft->state)->toBe('draft');

    expect(fn () => app(UpdatePublication::class)->handle($author, $draft, ['kind' => 'invalid']))
        ->toThrow(InvalidArgumentException::class, 'kind is not supported');

    expect(fn () => app(UpdatePublication::class)->handle($author, $draft, ['audience' => 'invalid']))
        ->toThrow(InvalidArgumentException::class, 'audience is not supported');

    expect(fn () => app(UpdatePublication::class)->handle($author, $draft, ['scheduled_at' => 'not-a-valid-date-xyz']))
        ->toThrow(InvalidArgumentException::class, 'valid date');

    $updated = app(UpdatePublication::class)->handle($author, $draft, [
        'audience' => 'public',
        'body' => 'Updated body content',
    ]);

    expect($updated->audience)->toBe('public')
        ->and($updated->body)->toBe('Updated body content')
        ->and(DB::table('social_publication_edits')->where('publication_id', $draft->getKey())->exists())->toBeTrue();

    Event::assertDispatched(PublicationUpdated::class);

    $published = app(PublishPublication::class)->handle($author, $updated);
    expect($published->state)->toBe('published')
        ->and($published->published_at)->not->toBeNull();

    Event::assertDispatched(PublicationPublished::class);

    expect(fn () => app(UpdatePublication::class)->handle($author, $published, ['body' => 'Too late']))
        ->toThrow(InvalidArgumentException::class, 'cannot be edited');

    $privateDraft = app(CreatePublication::class)->handle($author, [
        'kind' => 'article',
        'audience' => 'private',
        'title' => 'Private Note',
    ]);

    expect(app(ListPublications::class)->handle($viewer)->pluck('id')->all())
        ->toContain($published->getKey())
        ->not->toContain($privateDraft->getKey());

    expect(app(ListPublications::class)->handle($author)->pluck('id')->all())
        ->toContain($published->getKey(), $privateDraft->getKey());

    app(DeletePublication::class)->handle($author, $privateDraft);
    expect(Publication::query()->find($privateDraft->getKey()))->toBeNull();
});
