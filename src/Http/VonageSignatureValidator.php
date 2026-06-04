<?php

declare(strict_types=1);

namespace Padosoft\Rebel\Channel\Vonage\Http;

use Illuminate\Http\Request;

/**
 * Validates the `sig` parameter that Vonage attaches to signed webhooks
 * (delivery receipts, inbound messages) when you enable request signing on the
 * account.
 *
 * Vonage signs each request as follows:
 *   1. drop the `sig` parameter;
 *   2. sort the remaining parameters by key;
 *   3. in each value, replace every `&` and `=` with `_`;
 *   4. concatenate as `&key1=value1&key2=value2…` (note the leading `&`);
 *   5. derive the signature with your chosen method, keyed by the signature
 *      secret, and hex-encode it.
 *
 * Supported methods: `md5hash` (default — MD5 of the string with the secret
 * appended) and the HMAC variants `md5` / `sha1` / `sha256` / `sha512`. Without
 * the signature secret the `sig` cannot be forged, so a matching value proves
 * the callback really came from Vonage.
 */
final class VonageSignatureValidator
{
    private const SUPPORTED = ['md5hash', 'md5', 'sha1', 'sha256', 'sha512'];

    public function __construct(
        private readonly string $signatureSecret,
        private readonly string $method = 'md5hash',
    ) {}

    /**
     * @return bool true when the request carries a valid Vonage signature
     */
    public function isValid(Request $request): bool
    {
        if ($this->signatureSecret === '') {
            return false;
        }

        $method = in_array($this->method, self::SUPPORTED, true) ? $this->method : 'md5hash';

        $params = $this->params($request);

        $provided = $params['sig'] ?? null;
        if (! is_string($provided) || $provided === '') {
            return false;
        }

        unset($params['sig']);

        $expected = $this->sign($params, $method);

        return hash_equals($expected, strtolower($provided));
    }

    /**
     * Build the canonical string and derive the signature for the given method.
     *
     * @param  array<string, string>  $params
     */
    private function sign(array $params, string $method): string
    {
        ksort($params);

        $canonical = '';
        foreach ($params as $key => $value) {
            $sanitized = str_replace(['&', '='], ['_', '_'], $value);
            $canonical .= '&'.$key.'='.$sanitized;
        }

        return match ($method) {
            'md5hash' => md5($canonical.$this->signatureSecret),
            default => hash_hmac($method, $canonical, $this->signatureSecret),
        };
    }

    /**
     * The signed parameter set: string keys and string-cast scalar values from
     * the request (query + post), excluding nothing — Vonage signs them all.
     *
     * @return array<string, string>
     */
    private function params(Request $request): array
    {
        $params = [];

        /** @var mixed $value */
        foreach ($request->all() as $key => $value) {
            if (is_string($key) && is_scalar($value)) {
                $params[$key] = (string) $value;
            }
        }

        return $params;
    }
}
