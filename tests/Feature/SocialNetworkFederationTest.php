<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Liberu\SocialNetwork\Federation\Actions\PublishActivity;
use Liberu\SocialNetwork\Federation\Actions\QueueDelivery;
use Liberu\SocialNetwork\Federation\Actions\ReceiveActivity;
use Liberu\SocialNetwork\Federation\Actions\ReconcileMapping;
use Liberu\SocialNetwork\Federation\Actions\VerifyActivitySignature;
use Liberu\SocialNetwork\Federation\Models\FederationActor;
use Liberu\SocialNetwork\Federation\Models\FederationDelivery;
use Liberu\SocialNetwork\Federation\Models\FederationMapping;
use Liberu\SocialNetwork\Federation\Models\FederationMessage;
use Symfony\Component\HttpKernel\Exception\HttpException;

it('publishes outbound federation activities and queues idempotent deliveries', function (): void {
    $remoteId = 'https://remote.example.test/activities/'.Str::uuid();

    $message = app(PublishActivity::class)->handle('Create', [
        'id' => $remoteId,
        'type' => 'Create',
        'object' => ['content' => 'Hello federated world'],
    ]);

    expect($message)->toBeInstanceOf(FederationMessage::class)
        ->and($message->direction)->toBe('outbound')
        ->and($message->activity_type)->toBe('Create')
        ->and($message->remote_id)->toBe($remoteId)
        ->and($message->state)->toBe('queued');

    $inbox = 'https://remote.example.test/inbox';
    $first = app(QueueDelivery::class)->handle($message, $inbox);
    $second = app(QueueDelivery::class)->handle($message, $inbox);

    expect($first)->toBeInstanceOf(FederationDelivery::class)
        ->and($first->inbox_url)->toBe($inbox)
        ->and($first->state)->toBe('queued')
        ->and($first->attempts)->toBe(0)
        ->and($second->inbox_url)->toBe($inbox)
        ->and(DB::table('social_federation_deliveries')->where('message_id', $message->getKey())->count())->toBe(1);
});

it('receives inbound activities idempotently and rejects invalid or oversized payloads', function (): void {
    $remoteId = 'https://remote.example.test/notes/'.Str::uuid();
    $payload = [
        'id' => $remoteId,
        'type' => 'Note',
        'content' => 'Inbound note',
    ];

    $first = app(ReceiveActivity::class)->handle($payload, 'sig-header');
    $duplicate = app(ReceiveActivity::class)->handle($payload, 'sig-header');

    expect($first->direction)->toBe('inbound')
        ->and($first->activity_type)->toBe('Note')
        ->and($first->remote_id)->toBe($remoteId)
        ->and($first->signature)->toBe('sig-header')
        ->and($first->received_at)->not->toBeNull()
        ->and($duplicate->getKey())->toBe($first->getKey());

    expect(fn () => app(ReceiveActivity::class)->handle(['type' => '']))
        ->toThrow(InvalidArgumentException::class, 'activity type is invalid');

    config()->set('social-network-federation.max_payload_bytes', 24);

    expect(fn () => app(ReceiveActivity::class)->handle([
        'type' => 'Create',
        'body' => str_repeat('x', 100),
    ]))->toThrow(HttpException::class);
});

it('reconciles remote-to-local federation mappings and exposes actor profile relation', function (): void {
    $localId = (string) Str::uuid();
    $updatedLocalId = (string) Str::uuid();

    $created = app(ReconcileMapping::class)->handle(
        'Note',
        'https://remote.example.test/notes/42',
        'publication',
        $localId,
        ['source' => 'initial'],
    );

    expect($created)->toBeInstanceOf(FederationMapping::class)
        ->and($created->remote_type)->toBe('Note')
        ->and($created->local_id)->toBe($localId)
        ->and($created->state)->toBe('active')
        ->and($created->metadata)->toBe(['source' => 'initial'])
        ->and($created->last_reconciled_at)->not->toBeNull();

    $updated = app(ReconcileMapping::class)->handle(
        'Note',
        'https://remote.example.test/notes/42',
        'publication',
        $updatedLocalId,
        ['source' => 'updated'],
    );

    expect($updated->local_id)->toBe($updatedLocalId)
        ->and($updated->metadata)->toBe(['source' => 'updated'])
        ->and(DB::table('social_federation_mappings')->count())->toBe(1)
        ->and((new FederationActor())->profile())->toBeInstanceOf(BelongsTo::class);
});

it('verifies federation activity signatures and rejects malformed inputs', function (): void {
    $verifier = app(VerifyActivitySignature::class);

    expect(fn () => $verifier->handle('payload', 'not*valid*base64!', 'public-key'))
        ->toThrow(InvalidArgumentException::class, 'signature is invalid');

    expect(fn () => $verifier->handle('payload', base64_encode('sig'), ''))
        ->toThrow(InvalidArgumentException::class, 'signature is invalid');

    $resource = openssl_pkey_new([
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);
    $details = openssl_pkey_get_details($resource);
    $publicKey = (string) $details['key'];

    $payload = '{"type":"Create","id":"https://remote.example.test/1"}';
    openssl_sign($payload, $rawSignature, $resource, OPENSSL_ALGO_SHA256);
    $signature = base64_encode($rawSignature);

    expect($verifier->handle($payload, $signature, $publicKey))->toBeTrue()
        ->and($verifier->handle($payload.'-tampered', $signature, $publicKey))->toBeFalse();
});
