<?php

declare(strict_types=1);

namespace Padosoft\Rebel\Channel\Vonage\Http\Controllers;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Padosoft\Rebel\Channel\Vonage\Http\VonageSignatureValidator;
use Padosoft\Rebel\Core\Audit\AuditEvent;
use Padosoft\Rebel\Core\Contracts\AuditLogger;
use Padosoft\Rebel\Core\Contracts\KeyedHasher;

/**
 * Receives Vonage delivery-receipt (DLR) callbacks and records a Rebel audit
 * event so the admin panel's Channel Performance can show real delivered /
 * failed rates and spend per channel.
 *
 * Vonage posts server-to-server, so there is no user session to authenticate.
 * Instead we (optionally) verify the `sig` parameter Vonage attaches when
 * request signing is enabled. The endpoint is deliberately defensive: a
 * malformed or empty callback is acknowledged with a 204 and records nothing —
 * Vonage retries on non-2xx, and we never want a bad payload to 500 (which would
 * trigger pointless retries / alerting).
 *
 * It accepts both the classic SMS-API DLR shape (`msisdn`, `messageId`,
 * `err-code`, `price`) and the newer Messages-API status shape (`to`,
 * `message_uuid`, `usage.price`), normalising them to one audit event.
 */
final class VonageStatusController
{
    /** Vonage statuses that mean the message reached the handset. */
    private const DELIVERED = ['delivered'];

    /** Vonage statuses that mean delivery failed. */
    private const UNDELIVERED = ['failed', 'rejected', 'expired', 'undeliverable'];

    public function __invoke(
        Request $request,
        Repository $config,
        AuditLogger $audit,
        KeyedHasher $hasher,
    ): Response {
        if ($this->signatureRequired($config) && ! $this->signatureValid($request, $config)) {
            // 403 (not 204): a forged/unsigned callback is a security signal, and we
            // do NOT want Vonage to treat it as accepted.
            return new Response('', Response::HTTP_FORBIDDEN);
        }

        $status = $this->status($request);
        $recipient = $this->recipient($request);

        // Nothing we can attribute → acknowledge and drop (never 500 on junk).
        if ($status === '' || $recipient === '') {
            return new Response('', Response::HTTP_NO_CONTENT);
        }

        $hash = $hasher->hash($recipient);

        $audit->record(new AuditEvent(
            type: $this->eventType($status),
            identifierHmac: $hash->hash,
            keyVersion: $hash->keyVersion,
            channel: 'sms',
            provider: 'vonage',
            metadata: [
                'message_status' => $status,
                'price' => $this->price($request),
                'price_unit' => $this->priceUnit($request),
                'message_sid' => $this->messageSid($request),
                'error_code' => $this->errorCode($request),
            ],
        ));

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    private function eventType(string $status): string
    {
        if (in_array($status, self::DELIVERED, true)) {
            return 'channel.verification.delivered';
        }

        if (in_array($status, self::UNDELIVERED, true)) {
            return 'channel.verification.undelivered';
        }

        // accepted / buffered / unknown / … — an in-flight dispatch.
        return 'channel.verification.dispatched';
    }

    /** Both DLR shapes use a `status` field; normalise to lower-case. */
    private function status(Request $request): string
    {
        return strtolower($this->stringField($request, 'status'));
    }

    /**
     * The recipient handset: SMS-API DLRs put it in `msisdn`; Messages-API status
     * callbacks put it in `to`.
     */
    private function recipient(Request $request): string
    {
        $msisdn = $this->stringField($request, 'msisdn');

        return $msisdn !== '' ? $msisdn : $this->stringField($request, 'to');
    }

    /** SMS-API sends `messageId`; Messages-API sends `message_uuid`. */
    private function messageSid(Request $request): ?string
    {
        return $this->nullableField($request, 'messageId')
            ?? $this->nullableField($request, 'message_uuid');
    }

    /**
     * The cost of the message. SMS-API DLRs send a `price` string; Messages-API
     * status callbacks nest it under `usage.price`. We store the absolute value so
     * the admin can sum spend directly. Null/empty price stays null.
     */
    private function price(Request $request): ?float
    {
        $raw = $this->nullableField($request, 'price');

        if ($raw === null) {
            $usage = $request->input('usage');
            if (is_array($usage)) {
                $nested = $usage['price'] ?? null;
                $raw = is_scalar($nested) ? trim((string) $nested) : null;
                $raw = $raw === '' ? null : $raw;
            }
        }

        if ($raw === null || ! is_numeric($raw)) {
            return null;
        }

        return abs((float) $raw);
    }

    /**
     * The currency. SMS-API DLRs don't send one (Vonage bills in EUR by default);
     * Messages-API nests it under `usage.currency`.
     */
    private function priceUnit(Request $request): ?string
    {
        $unit = $this->nullableField($request, 'price_unit');
        if ($unit !== null) {
            return $unit;
        }

        $usage = $request->input('usage');
        if (is_array($usage)) {
            $currency = $usage['currency'] ?? null;
            $value = is_scalar($currency) ? trim((string) $currency) : '';

            return $value === '' ? null : $value;
        }

        return null;
    }

    /** SMS-API sends `err-code`; keep whatever non-empty value is present. */
    private function errorCode(Request $request): ?string
    {
        return $this->nullableField($request, 'err-code')
            ?? $this->nullableField($request, 'error-code');
    }

    private function signatureRequired(Repository $config): bool
    {
        return $config->get('rebel-channel-vonage.webhook.validate_signature', false) === true;
    }

    private function signatureValid(Request $request, Repository $config): bool
    {
        $secret = $config->get('rebel-channel-vonage.webhook.signature_secret');
        $method = $config->get('rebel-channel-vonage.webhook.signature_method');

        return (new VonageSignatureValidator(
            is_string($secret) ? $secret : '',
            is_string($method) && $method !== '' ? $method : 'md5hash',
        ))->isValid($request);
    }

    private function stringField(Request $request, string $key): string
    {
        $value = $request->input($key);

        return is_scalar($value) ? trim((string) $value) : '';
    }

    private function nullableField(Request $request, string $key): ?string
    {
        $value = $this->stringField($request, $key);

        return $value === '' ? null : $value;
    }
}
