<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;
use Padosoft\Rebel\Channel\Vonage\Gateway\RestVonageGateway;

it('starts a verification against the Vonage Verify endpoint', function (): void {
    Http::fake([
        'api.nexmo.com/verify/json' => Http::response(['request_id' => 'abcdef0123456789', 'status' => '0']),
    ]);

    $gateway = new RestVonageGateway(app(HttpFactory::class), 'key', 'secret');
    $result = $gateway->startVerification('+393331234567', 'RebelApp');

    expect($result['request_id'])->toBe('abcdef0123456789')
        ->and($result['status'])->toBe('0');

    Http::assertSent(function ($request): bool {
        $data = $request->data();

        return $request->url() === 'https://api.nexmo.com/verify/json'
            && $data['api_key'] === 'key'
            && $data['api_secret'] === 'secret'
            && $data['number'] === '393331234567' // leading + stripped
            && $data['brand'] === 'RebelApp';
    });
});

it('checks a code against the Vonage Verify check endpoint', function (): void {
    Http::fake([
        'api.nexmo.com/verify/check/json' => Http::response(['request_id' => 'abc', 'status' => '0', 'price' => '0.05']),
    ]);

    $gateway = new RestVonageGateway(app(HttpFactory::class), 'key', 'secret');

    expect($gateway->checkVerification('abc', '1234'))->toBe('0');

    Http::assertSent(fn ($request): bool => $request->url() === 'https://api.nexmo.com/verify/check/json'
        && $request->data()['request_id'] === 'abc'
        && $request->data()['code'] === '1234');
});

it('sends an SMS and reads the first message status', function (): void {
    Http::fake([
        'rest.nexmo.com/sms/json' => Http::response([
            'message-count' => '1',
            'messages' => [
                ['status' => '0', 'message-id' => '0A00000123ABCD01'],
            ],
        ]),
    ]);

    $gateway = new RestVonageGateway(app(HttpFactory::class), 'key', 'secret');
    $result = $gateway->sendSms('+393331234567', 'RebelApp', 'Hello');

    expect($result['status'])->toBe('0')
        ->and($result['message_id'])->toBe('0A00000123ABCD01');
});

it('degrades gracefully when the Verify endpoint returns a non-array body', function (): void {
    Http::fake([
        'api.nexmo.com/verify/json' => Http::response('not json', 200, ['Content-Type' => 'text/plain']),
    ]);

    $gateway = new RestVonageGateway(app(HttpFactory::class), 'key', 'secret');
    $result = $gateway->startVerification('+393331234567', 'RebelApp');

    expect($result['request_id'])->toBe('')
        ->and($result['status'])->toBe('');
});
