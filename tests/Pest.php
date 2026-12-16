<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in(
        'Feature',
        '../modules/activity-comments/tests/Feature',
        '../modules/analytics-google/tests/Feature',
        '../modules/analytics-meta/tests/Feature',
        '../modules/api-access/tests/Feature',
        '../modules/application/tests/Feature',
        '../modules/audit/tests/Feature',
        '../modules/currency-context/tests/Feature',
        '../modules/developer-experience/tests/Feature',
        '../modules/feature-flags/tests/Feature',
        '../modules/files-media/tests/Feature',
        '../modules/import-export/tests/Feature',
        '../modules/jetstream-bridge/tests/Feature',
        '../modules/localization-mymemory/tests/Feature',
        '../modules/notifications/tests/Feature',
        '../modules/observability/tests/Feature',
        '../modules/sessions-devices/tests/Feature',
        '../modules/two-factor-authentication/tests/Feature',
        '../modules/users-roles/tests/Feature',
        '../modules/webhooks/tests/Feature',
    );

pest()->extend(TestCase::class)->in(
    'Unit',
    '../modules/activity-comments/tests/Unit',
    '../modules/analytics-core/tests/Unit',
    '../modules/analytics-google/tests/Unit',
    '../modules/analytics-meta/tests/Unit',
    '../modules/api-access/tests/Unit',
    '../modules/application/tests/Unit',
    '../modules/currency-context/tests/Unit',
    '../modules/feature-flags/tests/Unit',
    '../modules/localization-core/tests/Unit',
    '../modules/localization-mymemory/tests/Unit',
    '../modules/observability/tests/Unit',
    '../modules/sessions-devices/tests/Unit',
    '../modules/two-factor-authentication/tests/Unit',
);

// The runtime-selection rule reads config('modules.*'), which needs a booted container.
pest()->extend(TestCase::class)->in('Architecture');
