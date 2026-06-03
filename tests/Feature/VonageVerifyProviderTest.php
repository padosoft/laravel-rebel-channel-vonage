<?php

declare(strict_types=1);

use Padosoft\Rebel\Channel\Vonage\Contracts\VonageGateway;
use Padosoft\Rebel\Channel\Vonage\Testing\FakeVonageGateway;
use Padosoft\Rebel\Channel\Vonage\Verification\VonageVerifyProvider;
use Padosoft\Rebel\Channels\Enums\Channel;
use Padosoft\Rebel\Core\Context\SecurityContext;
use Padosoft\Rebel\Core\Identifiers\PhoneIdentifier;

function ctx(): SecurityContext
{
    return new SecurityContext('req-1');
}

it('starts a verification and approves the correct code', function (): void {
    $provider = new VonageVerifyProvider(new FakeVonageGateway('1234'));
    $phone = PhoneIdentifier::from('+393331234567');

    $start = $provider->start($phone, Channel::Sms, ctx());
    expect($start->pending())->toBeTrue()
        ->and($start->provider)->toBe('vonage')
        ->and($start->reference)->not->toBeNull();

    // Vonage checks against the request_id returned by start().
    expect($provider->check($phone, '1234', $start->reference, ctx())->approved())->toBeTrue()
        ->and($provider->check($phone, '0000', $start->reference, ctx())->failed())->toBeTrue();
});

it('supports sms and voice by default', function (): void {
    $provider = new VonageVerifyProvider(new FakeVonageGateway);

    expect($provider->supports(Channel::Sms))->toBeTrue()
        ->and($provider->supports(Channel::Voice))->toBeTrue()
        ->and($provider->supports(Channel::WhatsApp))->toBeFalse();
});

it('only advertises the configured channels', function (): void {
    $provider = new VonageVerifyProvider(new FakeVonageGateway, 'Brand', ['sms']);

    expect($provider->supports(Channel::Sms))->toBeTrue()
        ->and($provider->supports(Channel::Voice))->toBeFalse();
});

it('denies a check when no reference is supplied', function (): void {
    $provider = new VonageVerifyProvider(new FakeVonageGateway('1234'));
    $provider->start(PhoneIdentifier::from('+393331111111'), Channel::Sms, ctx());

    $result = $provider->check(PhoneIdentifier::from('+393331111111'), '1234', null, ctx());

    expect($result->approved())->toBeFalse()
        ->and($result->reason)->toBe('missing_reference');
});

it('denies a check against an unknown request id', function (): void {
    $provider = new VonageVerifyProvider(new FakeVonageGateway('1234'));

    // Correct code, but a request_id that was never started → must not approve.
    expect($provider->check(PhoneIdentifier::from('+393332222222'), '1234', 'does-not-exist', ctx())->approved())
        ->toBeFalse();
});

it('treats an unexpected start status as a failure (not a bogus pending)', function (): void {
    $gateway = new class implements VonageGateway
    {
        public function startVerification(string $to, string $brand): array
        {
            // '10' = concurrent verification to the same number.
            return ['request_id' => '', 'status' => '10'];
        }

        public function checkVerification(string $requestId, string $code): string
        {
            return '6';
        }

        public function sendSms(string $to, string $from, string $text): array
        {
            return ['status' => '0', 'message_id' => 'm1'];
        }
    };

    $result = (new VonageVerifyProvider($gateway))->start(PhoneIdentifier::from('+393331234567'), Channel::Sms, ctx());

    expect($result->failed())->toBeTrue()
        ->and($result->reason)->toBe('provider_status');
});

it('returns a provider_error (not an exception) when Vonage is down', function (): void {
    $provider = new VonageVerifyProvider(new FakeVonageGateway('1234', healthy: false));
    $phone = PhoneIdentifier::from('+393331234567');

    expect($provider->start($phone, Channel::Sms, ctx())->reason)->toBe('provider_error')
        ->and($provider->check($phone, '1234', 'req-x', ctx())->reason)->toBe('provider_error');
});

it('sends a plain SMS and reports it as sent', function (): void {
    $gateway = new FakeVonageGateway;
    $provider = new VonageVerifyProvider($gateway, 'Brand', ['sms'], 'RebelApp');

    $result = $provider->send(PhoneIdentifier::from('+393331234567'), 'Hello there', Channel::Sms, ctx());

    expect($result->accepted())->toBeTrue()
        ->and($result->provider)->toBe('vonage')
        ->and($result->reference)->not->toBeNull()
        ->and($gateway->sent)->toHaveCount(1)
        ->and($gateway->sent[0]['from'])->toBe('RebelApp')
        ->and($gateway->sent[0]['text'])->toBe('Hello there');
});

it('returns a graceful failure when an SMS send errors', function (): void {
    $provider = new VonageVerifyProvider(new FakeVonageGateway('1234', healthy: false));

    $result = $provider->send(PhoneIdentifier::from('+393331234567'), 'Hi', Channel::Sms, ctx());

    expect($result->failed())->toBeTrue()
        ->and($result->reason)->toBe('provider_error');
});
