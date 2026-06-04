<?php

declare(strict_types=1);

namespace Padosoft\Rebel\Channel\Vonage\Contracts;

/**
 * Thin seam over Vonage's HTTP APIs (Verify v1 + SMS) so the verification
 * provider stays fully unit-testable offline. The real implementation talks to
 * the Vonage REST endpoints; a fake ships for tests, and the opt-in live suite
 * uses the real one against the actual API.
 */
interface VonageGateway
{
    /**
     * Start a verification via the Vonage Verify API. Returns the request id and
     * the Vonage status code ('0' on success; any other value is an error).
     *
     * @return array{request_id: string, status: string}
     */
    public function startVerification(string $to, string $brand): array;

    /**
     * Check a code against an in-flight verification. Returns the Vonage status
     * code as a string ('0' means the code matched).
     */
    public function checkVerification(string $requestId, string $code): string;

    /**
     * Send a plain SMS via the Vonage SMS API. Returns the per-message status
     * code ('0' on success) and the message id (empty when none was returned).
     *
     * @return array{status: string, message_id: string}
     */
    public function sendSms(string $to, string $from, string $text): array;
}
