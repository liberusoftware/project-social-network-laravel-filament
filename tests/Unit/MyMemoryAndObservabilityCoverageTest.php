<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Liberu\Foundation\Localization\MyMemory\TranslationService;
use Liberu\Foundation\Observability\Http\Middleware\CorrelationId;

it('translates single and nested batch strings with MyMemory and falls back safely', function (): void {
    Cache::flush();

    $service = new TranslationService();

    expect($service->name())->toBe('mymemory')
        ->and($service->getSupportedLanguages())->toHaveKeys(['en', 'es', 'fr', 'de'])
        ->and($service->supportedLanguages())->toBe($service->getSupportedLanguages())
        ->and($service->isLanguageSupported('fr'))->toBeTrue()
        ->and($service->isLanguageSupported('zz'))->toBeFalse()
        ->and($service->translate('Hello', 'en', 'en'))->toBe('Hello');

    Http::fake([
        'https://api.mymemory.translated.net/get*' => Http::sequence()
            ->push(['responseData' => ['translatedText' => 'Hola']], 200)
            ->push(['responseData' => ['translatedText' => '']], 500)
            ->whenEmpty(fn () => throw new RuntimeException('network error')),
    ]);

    expect($service->translate('Hello', 'es', 'en'))->toBe('Hola')
        ->and($service->translate('Hello', 'es', 'en'))->toBe('Hola')
        ->and($service->translate('Unreachable', 'es', 'en'))->toBe('Unreachable')
        ->and($service->translate('Exploding', 'es', 'en'))->toBe('Exploding');

    $batch = $service->translateBatch([
        'greeting' => 'Hello',
        'nested' => ['count' => 3, 'same' => 'Hello'],
    ], 'es', 'en');

    expect($batch)->toBe([
        'greeting' => 'Hola',
        'nested' => ['count' => 3, 'same' => 'Hola'],
    ]);
});

it('propagates valid correlation IDs and generates UUIDs for missing or invalid headers', function (): void {
    $middleware = new CorrelationId();

    $validUuid = (string) Str::uuid();
    $requestWithValid = Request::create('/health', 'GET', [], [], [], ['HTTP_X_CORRELATION_ID' => $validUuid]);
    $responseValid = $middleware->handle($requestWithValid, static fn (): Response => new Response('ok', 200));

    expect($responseValid->headers->get('X-Correlation-ID'))->toBe($validUuid)
        ->and($requestWithValid->attributes->get('correlation_id'))->toBe($validUuid);

    $requestWithInvalid = Request::create('/health', 'GET', [], [], [], ['HTTP_X_CORRELATION_ID' => 'not-a-uuid']);
    $responseGenerated = $middleware->handle($requestWithInvalid, static fn (): Response => new Response('ok', 200));
    $generated = (string) $responseGenerated->headers->get('X-Correlation-ID');

    expect(Str::isUuid($generated))->toBeTrue()
        ->and($requestWithInvalid->attributes->get('correlation_id'))->toBe($generated);
});
