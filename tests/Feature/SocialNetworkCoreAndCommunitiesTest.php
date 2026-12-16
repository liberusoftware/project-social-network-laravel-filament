<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\SocialNetwork\Communities\Actions\CreateCommunity;
use Liberu\SocialNetwork\Communities\Actions\JoinCommunity;
use Liberu\SocialNetwork\Communities\Actions\LeaveCommunity;
use Liberu\SocialNetwork\Communities\Actions\ListCommunities;
use Liberu\SocialNetwork\Communities\Events\CommunityCreated;
use Liberu\SocialNetwork\Communities\Models\Community;
use Liberu\SocialNetwork\Profiles\Actions\GetProfile;
use Liberu\SocialNetwork\SocialCore\Actions\GetSocialNetworkSettings;
use Liberu\SocialNetwork\SocialCore\Actions\UpdateSocialNetworkSettings;
use Liberu\SocialNetwork\SocialCore\Events\SocialNetworkSettingsUpdated;
use Liberu\SocialNetwork\SocialCore\Models\SocialNetworkSettings;

it('retrieves, updates, and validates team social network settings', function (): void {
    Event::fake([SocialNetworkSettingsUpdated::class]);

    $owner = User::factory()->create();
    $team = Team::factory()->create(['user_id' => $owner->getKey()]);
    $this->actingAs($owner);

    $initial = app(GetSocialNetworkSettings::class)->handle($team->getKey());

    expect($initial)->toBeInstanceOf(SocialNetworkSettings::class)
        ->and($initial->deployment_mode)->toBe('hosted');

    $updated = app(UpdateSocialNetworkSettings::class)->handle(
        $team->getKey(),
        [
            'deployment_mode' => 'federated',
            'network_settings' => ['allow_invites' => true],
            'terminology' => ['post' => 'update'],
            'feature_policy' => ['events' => true],
            'shared_ids' => ['network' => 'alpha'],
        ],
        $owner->getKey(),
    );

    expect($updated->deployment_mode)->toBe('federated')
        ->and($updated->network_settings)->toBe(['allow_invites' => true])
        ->and($updated->terminology)->toBe(['post' => 'update']);

    Event::assertDispatched(SocialNetworkSettingsUpdated::class, function (SocialNetworkSettingsUpdated $event) use ($owner): bool {
        return $event->actorId === $owner->getKey()
            && $event->before['deployment_mode'] === 'hosted'
            && $event->after['deployment_mode'] === 'federated';
    });

    config()->set('social-network-social-core.team_model', Team::class);
    expect($updated->team())->toBeInstanceOf(BelongsTo::class);

    config()->set('social-network-social-core.team_model', null);
    expect(fn () => $updated->team())->toThrow(LogicException::class, 'team model is not configured');

    expect(fn () => app(UpdateSocialNetworkSettings::class)->handle($team->getKey(), ['unknown_key' => true]))
        ->toThrow(InvalidArgumentException::class, 'Unsupported Social Core setting');

    expect(fn () => app(UpdateSocialNetworkSettings::class)->handle($team->getKey(), ['deployment_mode' => 'invalid']))
        ->toThrow(InvalidArgumentException::class, 'deployment mode is not supported');

    expect(fn () => app(UpdateSocialNetworkSettings::class)->handle($team->getKey(), ['terminology' => 'not-an-array']))
        ->toThrow(InvalidArgumentException::class, 'must be an array');

    config()->set('social-network-social-core.maximum_payload_keys', 1);
    expect(fn () => app(UpdateSocialNetworkSettings::class)->handle($team->getKey(), ['terminology' => ['a' => 1, 'b' => 2]]))
        ->toThrow(InvalidArgumentException::class, 'too many entries');

    config()->set('social-network-social-core.maximum_payload_keys', 64);
    config()->set('social-network-social-core.maximum_payload_depth', 2);
    expect(fn () => app(UpdateSocialNetworkSettings::class)->handle($team->getKey(), [
        'network_settings' => ['level1' => ['level2' => ['level3' => true]]],
    ]))->toThrow(InvalidArgumentException::class, 'maximum nesting depth');
});

it('creates, joins, lists, and leaves communities while protecting owners', function (): void {
    Event::fake([CommunityCreated::class]);

    $ownerUser = User::factory()->create();
    $memberUser = User::factory()->create();
    $owner = app(GetProfile::class)->forUser($ownerUser->getKey());
    $member = app(GetProfile::class)->forUser($memberUser->getKey());

    $this->actingAs($ownerUser);

    expect(fn () => app(CreateCommunity::class)->handle($owner, ['name' => '   ']))
        ->toThrow(InvalidArgumentException::class, 'Community names are required');

    $publicCommunity = app(CreateCommunity::class)->handle($owner, [
        'name' => 'Laravel Builders',
        'description' => 'Community for Laravel developers.',
        'visibility' => 'public',
        'rules' => ['Be respectful'],
    ]);

    $privateCommunity = app(CreateCommunity::class)->handle($owner, [
        'name' => 'Core Maintainers',
        'visibility' => 'private',
    ]);

    expect($publicCommunity)->toBeInstanceOf(Community::class)
        ->and($publicCommunity->name)->toBe('Laravel Builders')
        ->and($publicCommunity->rules)->toBe(['Be respectful']);

    Event::assertDispatched(CommunityCreated::class, 2);

    $this->actingAs($memberUser);

    $publicMembership = app(JoinCommunity::class)->handle($member, $publicCommunity);
    $privateMembership = app(JoinCommunity::class)->handle($member, $privateCommunity);

    expect($publicMembership->status)->toBe('active')
        ->and($publicMembership->role)->toBe('member')
        ->and($privateMembership->status)->toBe('pending');

    $memberVisible = app(ListCommunities::class)->handle($member);
    $ownerVisible = app(ListCommunities::class)->handle($owner);

    expect($memberVisible->pluck('id')->all())->toContain($publicCommunity->getKey())
        ->and($memberVisible->pluck('id')->all())->not->toContain($privateCommunity->getKey())
        ->and($ownerVisible->pluck('id')->all())->toContain($privateCommunity->getKey());

    app(LeaveCommunity::class)->handle($member, $publicCommunity);
    app(LeaveCommunity::class)->handle($owner, $publicCommunity);

    expect(DB::table('social_community_memberships')
        ->where('community_id', $publicCommunity->getKey())
        ->where('profile_id', $member->getKey())
        ->exists())->toBeFalse()
        ->and(DB::table('social_community_memberships')
            ->where('community_id', $publicCommunity->getKey())
            ->where('profile_id', $owner->getKey())
            ->exists())->toBeTrue();
});
