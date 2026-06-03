<?php

declare(strict_types=1);

namespace Padosoft\Rebel\Channel\Vonage\Testing;

use Padosoft\Rebel\Channel\Vonage\Contracts\VonageGateway;
use RuntimeException;

/**
 * Deterministic {@see VonageGateway} for tests: records started verifications and
 * sent messages, approves a fixed expected code, and can simulate an API outage.
 *
 * Status codes mirror Vonage: '0' is success, anything else is an error. An
 * in-flight verification is keyed by its `request_id` so a check for an unknown
 * id behaves like Vonage's "no matching request" (status '6').
 */
final class FakeVonageGateway implements VonageGateway
{
    /** @var list<array{to: string, brand: string, request_id: string}> */
    public array $started = [];

    /** @var list<array{to: string, from: string, text: string}> */
    public array $sent = [];

    public function __construct(
        private readonly string $expectedCode = '1234',
        private readonly bool $healthy = true,
    ) {}

    public function startVerification(string $to, string $brand): array
    {
        if (! $this->healthy) {
            throw new RuntimeException('vonage unavailable');
        }

        $requestId = str_pad((string) (count($this->started) + 1), 32, '0', STR_PAD_LEFT);
        $this->started[] = ['to' => $to, 'brand' => $brand, 'request_id' => $requestId];

        return ['request_id' => $requestId, 'status' => '0'];
    }

    public function checkVerification(string $requestId, string $code): string
    {
        if (! $this->healthy) {
            throw new RuntimeException('vonage unavailable');
        }

        // Scope the check to a request that was actually started, mirroring Vonage:
        // an unknown request_id yields status '6' (no matching verification request).
        $known = array_filter($this->started, fn (array $v): bool => $v['request_id'] === $requestId);
        if ($known === []) {
            return '6';
        }

        // '16' is Vonage's "the code provided does not match the expected value".
        return hash_equals($this->expectedCode, $code) ? '0' : '16';
    }

    public function sendSms(string $to, string $from, string $text): array
    {
        if (! $this->healthy) {
            throw new RuntimeException('vonage unavailable');
        }

        $this->sent[] = ['to' => $to, 'from' => $from, 'text' => $text];

        return ['status' => '0', 'message_id' => str_pad((string) count($this->sent), 16, '0', STR_PAD_LEFT)];
    }
}
