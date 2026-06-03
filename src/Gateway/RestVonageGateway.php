<?php

declare(strict_types=1);

namespace Padosoft\Rebel\Channel\Vonage\Gateway;

use Illuminate\Http\Client\Factory as HttpFactory;
use Padosoft\Rebel\Channel\Vonage\Contracts\VonageGateway;

/**
 * Real {@see VonageGateway} backed by Vonage's REST APIs over the Laravel HTTP
 * client.
 *
 *  - Verify v1: POST https://api.nexmo.com/verify/json + /verify/check/json
 *  - SMS:       POST https://rest.nexmo.com/sms/json
 *
 * Both authenticate with the account `api_key` + `api_secret` (passed as form
 * fields, the form the JSON endpoints expect). Vonage replies with a JSON
 * `status` of "0" on success; every other code is an error that the provider
 * wraps into a clean `provider_error`.
 */
final class RestVonageGateway implements VonageGateway
{
    private const VERIFY_BASE = 'https://api.nexmo.com';

    private const SMS_BASE = 'https://rest.nexmo.com';

    public function __construct(
        private readonly HttpFactory $http,
        private readonly string $apiKey,
        private readonly string $apiSecret,
    ) {}

    public function startVerification(string $to, string $brand): array
    {
        $body = $this->http->asForm()
            ->acceptJson()
            ->post(self::VERIFY_BASE.'/verify/json', [
                'api_key' => $this->apiKey,
                'api_secret' => $this->apiSecret,
                'number' => ltrim($to, '+'),
                'brand' => $brand,
            ])
            ->json();

        $data = is_array($body) ? $body : [];

        return [
            'request_id' => $this->stringField($data, 'request_id'),
            'status' => $this->stringField($data, 'status'),
        ];
    }

    public function checkVerification(string $requestId, string $code): string
    {
        $body = $this->http->asForm()
            ->acceptJson()
            ->post(self::VERIFY_BASE.'/verify/check/json', [
                'api_key' => $this->apiKey,
                'api_secret' => $this->apiSecret,
                'request_id' => $requestId,
                'code' => $code,
            ])
            ->json();

        $data = is_array($body) ? $body : [];

        return $this->stringField($data, 'status');
    }

    public function sendSms(string $to, string $from, string $text): array
    {
        $body = $this->http->asForm()
            ->acceptJson()
            ->post(self::SMS_BASE.'/sms/json', [
                'api_key' => $this->apiKey,
                'api_secret' => $this->apiSecret,
                'to' => ltrim($to, '+'),
                'from' => $from,
                'text' => $text,
            ])
            ->json();

        $data = is_array($body) ? $body : [];

        // The SMS API returns a `messages` array (one entry per 160-char segment);
        // the first entry's status/id describes the whole send.
        $messages = $data['messages'] ?? null;
        $first = is_array($messages) && isset($messages[0]) && is_array($messages[0])
            ? $messages[0]
            : [];

        return [
            'status' => $this->stringField($first, 'status'),
            'message_id' => $this->stringField($first, 'message-id'),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private function stringField(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        return is_scalar($value) ? (string) $value : '';
    }
}
