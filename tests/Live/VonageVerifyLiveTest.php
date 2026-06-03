<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory as HttpFactory;
use Padosoft\Rebel\Channel\Vonage\Gateway\RestVonageGateway;

/**
 * LIVE tests: they hit the real Vonage Verify API and SEND A REAL MESSAGE.
 *
 * They run ONLY when you explicitly opt in with REBEL_VONAGE_LIVE=1 AND all credentials
 * (VONAGE_API_KEY, VONAGE_API_SECRET, VONAGE_TEST_PHONE) are present — otherwise they
 * self-skip, so the offline suite and external PRs never trigger a send. In CI, provide
 * the values as secrets and set REBEL_VONAGE_LIVE=1.
 */
function liveEnv(string $key): string
{
    $value = getenv($key);

    return is_string($value) ? $value : '';
}

beforeEach(function (): void {
    if (liveEnv('REBEL_VONAGE_LIVE') !== '1') {
        test()->markTestSkipped('Live Vonage tests are opt-in (set REBEL_VONAGE_LIVE=1).');
    }

    foreach (['VONAGE_API_KEY', 'VONAGE_API_SECRET', 'VONAGE_TEST_PHONE'] as $key) {
        if (liveEnv($key) === '') {
            test()->markTestSkipped("Live Vonage credentials absent ({$key}).");
        }
    }
});

it('starts a real verification via Vonage Verify', function (): void {
    $gateway = new RestVonageGateway(
        app(HttpFactory::class),
        liveEnv('VONAGE_API_KEY'),
        liveEnv('VONAGE_API_SECRET'),
    );

    $result = $gateway->startVerification(liveEnv('VONAGE_TEST_PHONE'), liveEnv('VONAGE_BRAND') !== '' ? liveEnv('VONAGE_BRAND') : 'RebelLive');

    expect($result['status'])->toBe('0')
        ->and($result['request_id'])->not->toBe('');
})->group('live');
