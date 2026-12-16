<?php

declare(strict_types=1);

use App\Models\User;
use Filament\Events\TenantSet;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\Foundation\Tenancy\Http\Middleware\SetPermissionsTeamContext;
use Liberu\Foundation\Tenancy\Http\Middleware\SetTenantContext;
use Liberu\Foundation\Tenancy\Jobs\Concerns\TenantAware;
use Liberu\Foundation\Tenancy\Jobs\Middleware\RestoreTenantContext;
use Liberu\Foundation\Tenancy\Listeners\SwitchTeam;
use Liberu\Foundation\Tenancy\TenantContext;
use Spatie\Permission\PermissionRegistrar;

afterEach(function (): void {
    TenantContext::clear();
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
});

it('tracks and clears tenant context directly and from authenticated users', function (): void {
    expect(TenantContext::currentId())->toBeNull()
        ->and(TenantContext::forUser(null))->toBeNull();

    TenantContext::set(42);
    expect(TenantContext::currentId())->toBe(42);

    TenantContext::clear();
    expect(TenantContext::currentId())->toBeNull();

    $user = User::factory()->create();
    $team = Team::factory()->create(['user_id' => $user->getKey()]);
    $user->forceFill(['current_team_id' => $team->getKey()])->save();
    $user->refresh();

    expect(TenantContext::forUser($user))->toBe((int) $team->getKey());
});

it('sets and clears tenant and permissions team context through HTTP middleware', function (): void {
    $user = User::factory()->create();
    $team = Team::factory()->create(['user_id' => $user->getKey()]);
    $user->forceFill(['current_team_id' => $team->getKey()])->save();
    $user->refresh();

    $request = Request::create('/api/test', 'GET');
    $request->setUserResolver(static fn () => $user);

    $permissionsMiddleware = new SetPermissionsTeamContext();
    $capturedPermissionTeam = null;
    $response = $permissionsMiddleware->handle($request, function () use (&$capturedPermissionTeam): Response {
        $capturedPermissionTeam = getPermissionsTeamId();

        return new Response('ok', 200);
    });

    expect($capturedPermissionTeam)->toBe((int) $team->getKey());
    $permissionsMiddleware->terminate($request, $response);
    expect(getPermissionsTeamId())->toBeNull();

    $tenantMiddleware = new SetTenantContext();
    $tenantResponse = $tenantMiddleware->handle($request, static fn (): Response => new Response('ok', 200));
    expect($tenantResponse->getStatusCode())->toBe(200);

    TenantContext::set((int) $team->getKey());
    $tenantMiddleware->terminate($request, $tenantResponse);
    expect(TenantContext::currentId())->toBeNull();
});

it('updates permissions team id when handling Filament TenantSet events', function (): void {
    $user = User::factory()->create();
    $team = Team::factory()->create(['user_id' => $user->getKey()]);

    $listener = new SwitchTeam();
    $listener->handle(new stdClass());
    expect(getPermissionsTeamId())->toBeNull();

    $listener->handle(new TenantSet($team, $user));
    expect(getPermissionsTeamId())->toBe($team->getKey());
});

it('captures and restores tenant context across queued job execution', function (): void {
    $job = new class()
    {
        use TenantAware;

        public function capture(): void
        {
            $this->captureTenant();
        }
    };

    TenantContext::set(77);
    $job->capture();
    TenantContext::clear();

    expect($job->tenantId)->toBe(77)
        ->and($job->middleware())->toHaveCount(1)
        ->and($job->middleware()[0])->toBeInstanceOf(RestoreTenantContext::class);

    $middleware = new RestoreTenantContext();
    $observed = $middleware->handle($job, static fn (): ?int => TenantContext::currentId());

    expect($observed)->toBe(77)
        ->and(TenantContext::currentId())->toBeNull();

    expect(fn () => $middleware->handle($job, static function (): never {
        throw new RuntimeException('boom');
    }))->toThrow(RuntimeException::class, 'boom');

    expect(TenantContext::currentId())->toBeNull();
});
