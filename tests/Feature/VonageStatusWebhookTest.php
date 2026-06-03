<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Padosoft\Rebel\Channel\Vonage\Http\VonageSignatureValidator;
use Padosoft\Rebel\Core\Audit\AuditEvent;
use Padosoft\Rebel\Core\Contracts\AuditLogger;

/**
 * In-memory AuditLogger so we can assert exactly what the webhook records
 * without depending on the DB layer.
 */
function fakeAudit(): AuditLogger
{
    $logger = new class implements AuditLogger
    {
        /** @var list<AuditEvent> */
        public array $events = [];

        public function record(AuditEvent $event): void
        {
            $this->events[] = $event;
        }
    };

    app()->instance(AuditLogger::class, $logger);

    return $logger;
}

/**
 * Compute a valid Vonage `sig` (default md5hash method) for a parameter set.
 *
 * @param  array<string, string>  $params
 */
function vonageSig(array $params, string $secret): string
{
    ksort($params);
    $canonical = '';
    foreach ($params as $key => $value) {
        $canonical .= '&'.$key.'='.str_replace(['&', '='], ['_', '_'], $value);
    }

    return md5($canonical.$secret);
}

beforeEach(function (): void {
    // Default: signature validation off (Vonage only signs when you enable it).
    config()->set('rebel-channel-vonage.webhook.validate_signature', false);
});

it('registers the status route named rebel-vonage.status at the configured path', function (): void {
    expect(Route::has('rebel-vonage.status'))->toBeTrue();

    $route = Route::getRoutes()->getByName('rebel-vonage.status');
    expect($route)->not->toBeNull()
        ->and($route?->uri())->toBe('rebel/vonage/status')
        ->and($route?->methods())->toContain('POST');
});

it('records channel.verification.delivered with the absolute price in metadata', function (): void {
    $audit = fakeAudit();

    $response = $this->post('rebel/vonage/status', [
        'msisdn' => '393331234567',
        'to' => 'RebelApp',
        'messageId' => '0A00000123ABCD01',
        'status' => 'delivered',
        'price' => '0.0333',
        'err-code' => '0',
    ]);

    $response->assertNoContent();

    expect($audit->events)->toHaveCount(1);
    $event = $audit->events[0];

    expect($event->type)->toBe('channel.verification.delivered')
        ->and($event->provider)->toBe('vonage')
        ->and($event->channel)->toBe('sms')
        ->and($event->identifierHmac)->not->toBeNull()
        ->and($event->identifierHmac)->not->toBe('393331234567')
        ->and($event->keyVersion)->toBe(1)
        ->and($event->metadata['message_status'])->toBe('delivered')
        ->and($event->metadata['price'])->toBe(0.0333)
        ->and($event->metadata['message_sid'])->toBe('0A00000123ABCD01')
        ->and($event->metadata['error_code'])->toBe('0');
});

it('records channel.verification.undelivered for a failed DLR with the error code', function (): void {
    $audit = fakeAudit();

    $response = $this->post('rebel/vonage/status', [
        'msisdn' => '393339999999',
        'messageId' => 'MSG999',
        'status' => 'failed',
        'err-code' => '6',
    ]);

    $response->assertNoContent();

    expect($audit->events)->toHaveCount(1)
        ->and($audit->events[0]->type)->toBe('channel.verification.undelivered')
        ->and($audit->events[0]->metadata['error_code'])->toBe('6')
        ->and($audit->events[0]->metadata['message_sid'])->toBe('MSG999')
        ->and($audit->events[0]->metadata['price'])->toBeNull();
});

it('treats rejected and expired as undelivered too', function (): void {
    $audit = fakeAudit();

    $this->post('rebel/vonage/status', ['msisdn' => '393331112222', 'status' => 'rejected'])->assertNoContent();
    $this->post('rebel/vonage/status', ['msisdn' => '393331112223', 'status' => 'expired'])->assertNoContent();

    expect($audit->events[0]->type)->toBe('channel.verification.undelivered')
        ->and($audit->events[1]->type)->toBe('channel.verification.undelivered');
});

it('records channel.verification.dispatched for accepted/buffered statuses', function (): void {
    $audit = fakeAudit();

    $this->post('rebel/vonage/status', ['msisdn' => '393334445555', 'status' => 'accepted'])->assertNoContent();

    expect($audit->events)->toHaveCount(1)
        ->and($audit->events[0]->type)->toBe('channel.verification.dispatched');
});

it('reads the Messages-API status shape (to + message_uuid + usage.price)', function (): void {
    $audit = fakeAudit();

    $this->postJson('rebel/vonage/status', [
        'message_uuid' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
        'to' => '393336667777',
        'status' => 'delivered',
        'usage' => ['price' => '0.0057', 'currency' => 'EUR'],
    ])->assertNoContent();

    expect($audit->events[0]->type)->toBe('channel.verification.delivered')
        ->and($audit->events[0]->metadata['message_sid'])->toBe('aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee')
        ->and($audit->events[0]->metadata['price'])->toBe(0.0057)
        ->and($audit->events[0]->metadata['price_unit'])->toBe('EUR');
});

it('acknowledges a malformed payload with 204 and records nothing', function (): void {
    $audit = fakeAudit();

    $this->post('rebel/vonage/status', ['foo' => 'bar'])->assertNoContent();
    $this->post('rebel/vonage/status', ['msisdn' => '393330000000'])->assertNoContent(); // no status
    $this->post('rebel/vonage/status', ['status' => 'delivered'])->assertNoContent(); // no recipient

    expect($audit->events)->toBeEmpty();
});

it('never stores the raw phone number (identifier is HMAC of msisdn)', function (): void {
    $audit = fakeAudit();

    $this->post('rebel/vonage/status', [
        'msisdn' => '393331234567',
        'status' => 'delivered',
    ])->assertNoContent();

    $hmac = $audit->events[0]->identifierHmac;
    expect($hmac)->not->toBeNull()
        ->and(str_contains((string) $hmac, '393331234567'))->toBeFalse();
});

it('rejects a bad signature with 403 when validation is enabled', function (): void {
    config()->set('rebel-channel-vonage.webhook.validate_signature', true);
    config()->set('rebel-channel-vonage.webhook.signature_secret', 'sig-secret');
    $audit = fakeAudit();

    $this->post('rebel/vonage/status', [
        'msisdn' => '393331234567',
        'status' => 'delivered',
        'sig' => 'totally-bogus',
    ])->assertForbidden();

    expect($audit->events)->toBeEmpty();
});

it('rejects a missing signature with 403 when validation is enabled', function (): void {
    config()->set('rebel-channel-vonage.webhook.validate_signature', true);
    config()->set('rebel-channel-vonage.webhook.signature_secret', 'sig-secret');
    $audit = fakeAudit();

    $this->post('rebel/vonage/status', [
        'msisdn' => '393331234567',
        'status' => 'delivered',
    ])->assertForbidden();

    expect($audit->events)->toBeEmpty();
});

it('accepts a valid signature when validation is enabled', function (): void {
    config()->set('rebel-channel-vonage.webhook.validate_signature', true);
    config()->set('rebel-channel-vonage.webhook.signature_secret', 'sig-secret');
    $audit = fakeAudit();

    $params = ['msisdn' => '393331234567', 'status' => 'delivered', 'messageId' => 'MSG1'];
    $params['sig'] = vonageSig($params, 'sig-secret');

    $this->post('rebel/vonage/status', $params)->assertNoContent();

    expect($audit->events)->toHaveCount(1)
        ->and($audit->events[0]->type)->toBe('channel.verification.delivered');
});

it('returns false from the signature validator when the secret is empty', function (): void {
    $validator = new VonageSignatureValidator('');
    $request = Request::create('https://example.test/rebel/vonage/status', 'POST', ['status' => 'delivered', 'sig' => 'x']);

    expect($validator->isValid($request))->toBeFalse();
});

it('validates an HMAC-sha256 signature when configured', function (): void {
    $secret = 'hmac-secret';
    $params = ['msisdn' => '393331234567', 'status' => 'delivered'];

    ksort($params);
    $canonical = '';
    foreach ($params as $key => $value) {
        $canonical .= '&'.$key.'='.$value;
    }
    $params['sig'] = hash_hmac('sha256', $canonical, $secret);

    $request = Request::create('https://example.test/rebel/vonage/status', 'POST', $params);

    expect((new VonageSignatureValidator($secret, 'sha256'))->isValid($request))->toBeTrue();
});
