<?php

declare(strict_types=1);

use App\Models\User;
use Liberu\Foundation\Integrations\Models\Webhook;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\Foundation\Organizations\Services\TeamManagementService;
use Liberu\Foundation\Organizations\Support\AccessContext;
use Liberu\Foundation\Organizations\Support\MembershipRolePolicy;
use Liberu\Foundation\Organizations\Support\NullTeamAuditLogger;
use Liberu\Foundation\Organizations\Support\NullTeamJobNotifier;
use Liberu\Foundation\Organizations\Support\PortalCustomer;
use Liberu\Foundation\Organizations\Support\SchemaGraph;
use Liberu\Foundation\Organizations\Support\TenantModels;
use Liberu\Foundation\RolesPermissions\Enums\Role;

afterEach(function (): void {
    AccessContext::clear();
});

it('covers organizations support helpers, role policies, schema graph, and tenant model discovery', function (): void {
    expect(AccessContext::restrictToOwnerId())->toBeNull()
        ->and(AccessContext::restrictedTerritoryIds())->toBeNull()
        ->and(AccessContext::shouldMaskFields())->toBeFalse();

    AccessContext::restrictTo(55);
    expect(AccessContext::restrictToOwnerId())->toBe(55);

    AccessContext::clear();
    expect(AccessContext::restrictToOwnerId())->toBeNull();

    $policy = new MembershipRolePolicy();
    expect($policy->normalize('  Manager  '))->toBe('manager')
        ->and($policy->normalize('   '))->toBeNull()
        ->and($policy->allows('manager'))->toBeTrue()
        ->and($policy->allows('super_admin'))->toBeFalse()
        ->and($policy->allows('customer'))->toBeFalse()
        ->and($policy->allows('nonexistent'))->toBeFalse();

    $user = User::factory()->create();
    (new NullTeamAuditLogger())->record('team.test', 'Testing null logger', $user);
    (new NullTeamJobNotifier())->notify($user, 'Title', 'Body', true);

    expect(PortalCustomer::existsForEmail(null))->toBeFalse()
        ->and(PortalCustomer::forEmail('unknown@example.test'))->toBeNull();

    $edges = SchemaGraph::edges(['webhooks', 'non_existent_table_xyz']);
    expect($edges)->toHaveKey('webhooks')
        ->and($edges['webhooks']['team_id'])->toBe('teams')
        ->and(TenantModels::all())->toContain(Webhook::class);
});

it('manages team creation, membership assignment, role provisioning, and removal', function (): void {
    $service = new TeamManagementService(new NullTeamAuditLogger());
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $stranger = User::factory()->create();

    expect($service->defaultMemberRole())->toBe(Role::SalesRep);

    $team = $service->createPersonalTeamForUser($owner);
    expect($team)->toBeInstanceOf(Team::class)
        ->and($team->personal_team)->toBeTrue();

    $service->assignUserToTeam($member, $team);
    expect($member->fresh()->belongsToTeam($team))->toBeTrue();

    expect(fn () => $service->switchTeam($stranger, $team))
        ->toThrow(Exception::class, 'does not belong');

    $service->provisionTeamRole($member, $team, Role::Manager);

    expect(fn () => $service->provisionTeamRole($stranger, $team, Role::Manager))
        ->toThrow(InvalidArgumentException::class, 'not a member');
    expect(fn () => $service->provisionTeamRole($member, $team, Role::SuperAdmin))
        ->toThrow(InvalidArgumentException::class, 'not assignable');
    $team->users()->syncWithoutDetaching([$owner->getKey()]);

    expect(fn () => $service->provisionTeamRole($owner, $team, Role::Manager))
        ->toThrow(InvalidArgumentException::class, "owner's role cannot be changed");

    $this->actingAs($owner);

    expect(fn () => $service->createTeamMember($team, 'Bad Role', 'badrole@example.test', 'StrongPass123!', Role::SuperAdmin))
        ->toThrow(InvalidArgumentException::class, 'cannot be assigned');
    expect(fn () => $service->createTeamMember($team, 'Dup Email', $member->email, 'StrongPass123!', Role::SalesRep))
        ->toThrow(InvalidArgumentException::class, 'already registered');
    expect(fn () => $service->createTeamMember($team, 'Short Pass', 'short@example.test', 'short', Role::SalesRep))
        ->toThrow(InvalidArgumentException::class, 'at least 12 characters');

    $created = $service->createTeamMember($team, 'New Member', 'newmember@example.test', 'StrongPass123!', Role::SalesRep);
    expect($created->email)->toBe('newmember@example.test')
        ->and($created->belongsToTeam($team))->toBeTrue();

    $service->changeTeamRole($created, $team, Role::Manager);
    $service->removeTeamMember($created, $team);

    expect($created->fresh()->belongsToTeam($team))->toBeFalse();
});
