<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Event;
use Liberu\SocialNetwork\Profiles\Actions\GetProfile;
use Liberu\SocialNetwork\SocialGraph\Actions\AcceptFriendship;
use Liberu\SocialNetwork\SocialGraph\Actions\AddProfileToList;
use Liberu\SocialNetwork\SocialGraph\Actions\BlockProfile;
use Liberu\SocialNetwork\SocialGraph\Actions\CancelFriendship;
use Liberu\SocialNetwork\SocialGraph\Actions\CreateList;
use Liberu\SocialNetwork\SocialGraph\Actions\CreateRelationship;
use Liberu\SocialNetwork\SocialGraph\Actions\RejectFriendship;
use Liberu\SocialNetwork\SocialGraph\Actions\RemoveProfileFromList;
use Liberu\SocialNetwork\SocialGraph\Actions\SuggestProfiles;
use Liberu\SocialNetwork\SocialGraph\Actions\UnblockProfile;
use Liberu\SocialNetwork\SocialGraph\Actions\UpdateRelationshipVisibility;
use Liberu\SocialNetwork\SocialGraph\Events\RelationshipCreated;
use Liberu\SocialNetwork\SocialGraph\Models\Block;
use Liberu\SocialNetwork\SocialGraph\Models\GraphList;
use Liberu\SocialNetwork\SocialGraph\Models\Relationship;

it('manages follow, friend lifecycle, visibility, and suggestions', function (): void {
    Event::fake([RelationshipCreated::class]);

    $aliceUser = User::factory()->create();
    $bobUser = User::factory()->create();
    $carolUser = User::factory()->create();
    $daveUser = User::factory()->create();

    $alice = app(GetProfile::class)->forUser($aliceUser->getKey());
    $bob = app(GetProfile::class)->forUser($bobUser->getKey());
    $carol = app(GetProfile::class)->forUser($carolUser->getKey());
    $dave = app(GetProfile::class)->forUser($daveUser->getKey());

    $this->actingAs($aliceUser);

    $follow = app(CreateRelationship::class)->follow($alice, $bob);
    $sameFollow = app(CreateRelationship::class)->follow($alice, $bob);

    expect($follow)->toBeInstanceOf(Relationship::class)
        ->and($follow->relationship_type)->toBe('follow')
        ->and($follow->status)->toBe('accepted')
        ->and($sameFollow->getKey())->toBe($follow->getKey());

    $updatedFollow = app(UpdateRelationshipVisibility::class)->handle($alice, $follow, 'public');
    expect($updatedFollow->visibility)->toBe('public');

    $friendRequest = app(CreateRelationship::class)->friend($alice, $carol);
    expect($friendRequest->status)->toBe('pending');

    $cancelledRequest = app(CreateRelationship::class)->friend($alice, $dave);
    $cancelled = app(CancelFriendship::class)->handle($alice, $cancelledRequest);
    expect($cancelled->status)->toBe('cancelled');

    $this->actingAs($carolUser);
    $accepted = app(AcceptFriendship::class)->handle($carol, $friendRequest);
    expect($accepted->status)->toBe('accepted');

    $bobRequest = app(CreateRelationship::class)->friend($carol, $bob);
    $this->actingAs($bobUser);
    $rejected = app(RejectFriendship::class)->handle($bob, $bobRequest);
    expect($rejected->status)->toBe('rejected');

    $visibleToCarol = Relationship::query()->visibleTo($carol->getKey())->pluck('id')->all();
    expect($visibleToCarol)->toContain($updatedFollow->getKey());

    $suggestions = app(SuggestProfiles::class)->for($alice, 10);
    expect($suggestions->pluck('id')->all())->toContain($dave->getKey())
        ->and($suggestions->pluck('id')->all())->not->toContain($bob->getKey(), $carol->getKey());
});

it('manages profile blocks and custom graph lists', function (): void {
    $aliceUser = User::factory()->create();
    $bobUser = User::factory()->create();

    $alice = app(GetProfile::class)->forUser($aliceUser->getKey());
    $bob = app(GetProfile::class)->forUser($bobUser->getKey());

    $this->actingAs($aliceUser);

    app(CreateRelationship::class)->follow($alice, $bob);
    $block = app(BlockProfile::class)->handle($alice, $bob);

    expect($block)->toBeInstanceOf(Block::class)
        ->and(Relationship::query()->where('source_profile_id', $alice->getKey())->where('target_profile_id', $bob->getKey())->exists())->toBeFalse()
        ->and(app(UnblockProfile::class)->handle($alice, $bob))->toBeTrue()
        ->and(app(UnblockProfile::class)->handle($alice, $bob))->toBeFalse();

    expect(fn () => app(CreateList::class)->handle($alice, ['name' => '']))
        ->toThrow(InvalidArgumentException::class, 'between 1 and 80 characters');

    expect(fn () => app(CreateList::class)->handle($alice, ['name' => 'Close Friends', 'visibility' => 'hidden']))
        ->toThrow(InvalidArgumentException::class, 'visibility is not supported');

    $list = app(CreateList::class)->handle($alice, ['name' => 'Close Friends', 'visibility' => 'private']);
    expect($list)->toBeInstanceOf(GraphList::class)
        ->and($list->name)->toBe('Close Friends');

    $withMember = app(AddProfileToList::class)->handle($alice, $list, $bob);
    expect($withMember->profiles->pluck('id')->all())->toBe([$bob->getKey()]);

    $afterRemoval = app(RemoveProfileFromList::class)->handle($alice, $list, $bob);
    expect($afterRemoval->profiles)->toBeEmpty();
});
