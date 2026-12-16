<?php

declare(strict_types=1);

use Liberu\Foundation\ModuleManager\Exceptions\RequiredModuleFailed;
use Liberu\Foundation\ModuleManager\ModuleActivations;
use Liberu\Foundation\ModuleManager\ModuleRegistry;

it('covers module registry lookups, serialization guards, activations, and console commands', function (): void {
    $registry = app(ModuleRegistry::class);

    expect($registry->all())->not->toBeEmpty()
        ->and($registry->has('non-existent-module-xyz'))->toBeFalse()
        ->and($registry->get('non-existent-module-xyz'))->toBeNull()
        ->and($registry->searchFeatures(''))->toBeArray();

    $serialized = serialize($registry);
    $restored = unserialize($serialized);
    expect($restored)->toBeInstanceOf(ModuleRegistry::class)
        ->and(array_keys($restored->all()))->toBe(array_keys($registry->all()));

    $broken = new ModuleRegistry([]);
    expect(fn () => $broken->__unserialize(['modules' => ['bad' => 'not-a-manifest']]))
        ->toThrow(RuntimeException::class, 'module registry cache is invalid');

    $exception = RequiredModuleFailed::because('core', 'missing provider.');
    expect($exception->getMessage())->toContain('Required module [core] cannot load');

    [$enabled, $disabled] = ModuleActivations::apply(['a'], ['b'], ['c' => true, 'd' => false]);
    expect($enabled)->toBe(['a', 'c'])
        ->and($disabled)->toBe(['b', 'd']);

    $activations = app(ModuleActivations::class);
    $activations->set('sample-module', true);
    expect($activations->all())->toHaveKey('sample-module', true);

    $this->artisan('module:list', ['--json' => true])->assertSuccessful();
    $this->artisan('module:features')->assertSuccessful();
    $this->artisan('module:status', ['name' => 'non-existent-module-xyz'])->assertFailed();
});
