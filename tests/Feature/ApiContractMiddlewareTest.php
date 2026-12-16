<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Liberu\Foundation\ApiAccess\Http\Middleware\ApiContract;
use Liberu\Foundation\ApiAccess\Http\Middleware\Idempotency;
use Liberu\Foundation\ApiAccess\Http\Middleware\ReplayIdempotentRequest;
use Liberu\Foundation\ApiAccess\Support\IdempotencyStore;
use Symfony\Component\HttpKernel\Exception\HttpException;

it('enforces idempotency, ETag, If-None-Match, and If-Match in ApiContract middleware', function (): void {
    $store = new IdempotencyStore();
    $middleware = new ApiContract($store);

    $getRequest = Request::create('/api/items', 'GET');
    $getResponse = $middleware->handle($getRequest, static fn (): Response => new Response('{"items":[]}', 200, ['Content-Type' => 'application/json']));
    $etag = $getResponse->headers->get('ETag');

    expect($getResponse->getStatusCode())->toBe(200)
        ->and($etag)->not->toBeNull();

    $conditionalGet = Request::create('/api/items', 'GET', [], [], [], ['HTTP_IF_NONE_MATCH' => (string) $etag]);
    $notModified = $middleware->handle($conditionalGet, static fn (): Response => new Response('{"items":[]}', 200, ['Content-Type' => 'application/json']));
    expect($notModified->getStatusCode())->toBe(304);

    $badIfMatch = Request::create('/api/items/1', 'PATCH', [], [], [], ['HTTP_IF_MATCH' => '"stale"']);
    $preconditionFailed = $middleware->handle($badIfMatch, static fn (): Response => new Response('ok', 200));
    expect($preconditionFailed->getStatusCode())->toBe(412);

    $invalidKeyRequest = Request::create('/api/items', 'POST', [], [], [], ['HTTP_IDEMPOTENCY_KEY' => 'bad key with spaces!']);
    expect(fn () => $middleware->handle($invalidKeyRequest, static fn (): Response => new Response('ok', 201)))
        ->toThrow(HttpException::class);

    $postRequest = Request::create('/api/items', 'POST', [], [], [], ['HTTP_IDEMPOTENCY_KEY' => 'order-1'], '{"amount":100}');
    $first = $middleware->handle($postRequest, static fn (): Response => new Response('{"id":1}', 201, ['Content-Type' => 'application/json']));
    $replayed = $middleware->handle($postRequest, static fn (): Response => new Response('{"id":2}', 201, ['Content-Type' => 'application/json']));

    expect($first->getStatusCode())->toBe(201)
        ->and($replayed->getStatusCode())->toBe(201)
        ->and($replayed->getContent())->toBe('{"id":1}')
        ->and($replayed->headers->get('Idempotency-Replayed'))->toBe('true');

    $conflictingRequest = Request::create('/api/items', 'POST', [], [], [], ['HTTP_IDEMPOTENCY_KEY' => 'order-1'], '{"amount":999}');
    $conflict = $middleware->handle($conflictingRequest, static fn (): Response => new Response('ok', 201));
    expect($conflict->getStatusCode())->toBe(409);

    $failingRequest = Request::create('/api/items', 'POST', [], [], [], ['HTTP_IDEMPOTENCY_KEY' => 'order-fail'], '{"amount":50}');
    $serverError = $middleware->handle($failingRequest, static fn (): Response => new Response('err', 500));
    expect($serverError->getStatusCode())->toBe(500);
});

it('replays and cleans up requests in Idempotency and ReplayIdempotentRequest middlewares', function (): void {
    $store = new IdempotencyStore();

    $idempotency = new Idempotency($store);
    $getPass = $idempotency->handle(Request::create('/api/ping', 'GET'), static fn (): Response => new Response('pong', 200));
    expect($getPass->getContent())->toBe('pong');

    $postReq = Request::create('/api/orders', 'POST', [], [], [], ['HTTP_IDEMPOTENCY_KEY' => 'idem-key-1'], '{"sku":"A"}');
    $first = $idempotency->handle($postReq, static fn (): Response => new Response('{"created":true}', 201));
    $replay = $idempotency->handle($postReq, static fn (): Response => new Response('{"created":false}', 201));

    expect($first->headers->get('Idempotency-Key'))->toBe('idem-key-1')
        ->and($replay->headers->get('Idempotency-Replayed'))->toBe('true')
        ->and($replay->getContent())->toBe('{"created":true}');

    $replayMiddleware = new ReplayIdempotentRequest($store);
    $noKey = $replayMiddleware->handle(Request::create('/api/orders', 'POST'), static fn (): Response => new Response('direct', 200));
    expect($noKey->getContent())->toBe('direct');

    $replayReq = Request::create('/api/orders', 'POST', [], [], [], ['HTTP_IDEMPOTENCY_KEY' => 'replay-key-1'], '{"sku":"B"}');
    $firstReplay = $replayMiddleware->handle($replayReq, static fn (): Response => new Response('{"ok":1}', 200));
    $secondReplay = $replayMiddleware->handle($replayReq, static fn (): Response => new Response('{"ok":2}', 200));

    expect($firstReplay->getStatusCode())->toBe(200)
        ->and($secondReplay->headers->get('Idempotent-Replayed'))->toBe('true')
        ->and($secondReplay->getContent())->toBe('{"ok":1}');

    $errorReq = Request::create('/api/orders', 'POST', [], [], [], ['HTTP_IDEMPOTENCY_KEY' => 'replay-err-1'], '{"sku":"C"}');
    $errorResp = $replayMiddleware->handle($errorReq, static fn (): Response => new Response('bad', 422));
    expect($errorResp->getStatusCode())->toBe(422);
});
