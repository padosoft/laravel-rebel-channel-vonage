<?php

declare(strict_types=1);

namespace Padosoft\Rebel\Channel\Vonage\Verification;

use Padosoft\Rebel\Channel\Vonage\Contracts\VonageGateway;
use Padosoft\Rebel\Channels\Contracts\MessageDeliveryChannel;
use Padosoft\Rebel\Channels\Contracts\VerificationProvider;
use Padosoft\Rebel\Channels\Enums\Channel;
use Padosoft\Rebel\Channels\Results\DeliveryResult;
use Padosoft\Rebel\Channels\Results\VerificationResult;
use Padosoft\Rebel\Core\Context\SecurityContext;
use Padosoft\Rebel\Core\Identifiers\PhoneIdentifier;

/**
 * Vonage implementation of the Rebel Channels {@see VerificationProvider} (Verify
 * API) and {@see MessageDeliveryChannel} (plain SMS via the SMS API).
 *
 * It maps Vonage status codes explicitly and never throws out: any
 * SDK/transport error becomes a generic `provider_error` failure so the router
 * can fall back to another provider. Secrets and raw phone numbers are never
 * logged.
 */
final class VonageVerifyProvider implements MessageDeliveryChannel, VerificationProvider
{
    /**
     * @param  list<string>  $supported  Rebel channel values this provider may handle
     */
    public function __construct(
        private readonly VonageGateway $gateway,
        private readonly string $brand = 'Verify',
        private readonly array $supported = ['sms', 'voice'],
        private readonly string $smsFrom = '',
    ) {}

    public function key(): string
    {
        return 'vonage';
    }

    public function supports(Channel $channel): bool
    {
        return in_array($channel->value, $this->supported, true);
    }

    public function start(PhoneIdentifier $phone, Channel $channel, SecurityContext $context): VerificationResult
    {
        try {
            $result = $this->gateway->startVerification($phone->normalized(), $this->brand);
        } catch (\Throwable) {
            return VerificationResult::fail('provider_error', 'vonage');
        }

        // Map Vonage status codes explicitly: only '0' (success) opens a live
        // challenge with a real request_id. Anything else (e.g. '10' concurrent
        // request, '15' unroutable, throttling, …) is a failure, not a bogus
        // "started" carrying an empty reference.
        return match ($result['status']) {
            '0' => $result['request_id'] !== ''
                ? VerificationResult::started('vonage', $result['request_id'])
                : VerificationResult::fail('provider_status', 'vonage'),
            default => VerificationResult::fail('provider_status', 'vonage'),
        };
    }

    public function check(PhoneIdentifier $phone, string $code, ?string $reference, SecurityContext $context): VerificationResult
    {
        // Vonage checks a code against the request_id returned by start(); without
        // it we cannot verify, so fail closed rather than guess.
        if ($reference === null || $reference === '') {
            return VerificationResult::deny('vonage', 'missing_reference');
        }

        try {
            $status = $this->gateway->checkVerification($reference, $code);
        } catch (\Throwable) {
            return VerificationResult::fail('provider_error', 'vonage');
        }

        return $status === '0'
            ? VerificationResult::approve('vonage')
            : VerificationResult::deny('vonage', 'not_approved');
    }

    public function send(PhoneIdentifier $phone, string $message, Channel $channel, SecurityContext $context): DeliveryResult
    {
        try {
            $result = $this->gateway->sendSms($phone->normalized(), $this->smsFrom, $message);
        } catch (\Throwable) {
            return DeliveryResult::fail($channel, 'provider_error', 'vonage');
        }

        // SMS API status '0' means the message was accepted for delivery; the real
        // delivered/failed outcome arrives later on the DLR webhook.
        return $result['status'] === '0'
            ? DeliveryResult::sent($channel, 'vonage', $result['message_id'] !== '' ? $result['message_id'] : null)
            : DeliveryResult::fail($channel, 'provider_status', 'vonage');
    }
}
