<?php

declare(strict_types=1);

namespace Padosoft\Rebel\Channel\Vonage;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Route;
use Padosoft\Rebel\Channel\Vonage\Contracts\VonageGateway;
use Padosoft\Rebel\Channel\Vonage\Gateway\RestVonageGateway;
use Padosoft\Rebel\Channel\Vonage\Http\Controllers\VonageStatusController;
use Padosoft\Rebel\Channel\Vonage\Verification\VonageVerifyProvider;
use Padosoft\Rebel\Channels\Routing\ProviderRegistry;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

/**
 * Registers the Vonage provider into the Rebel Channels registry (when
 * credentials are configured) and binds the Vonage gateway.
 *
 * Credentials are read lazily: the package installs cleanly with no Vonage
 * config, and the provider simply does not register until you set the
 * VONAGE_API_KEY / VONAGE_API_SECRET values.
 */
final class RebelVonageServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('laravel-rebel-channel-vonage')
            ->hasConfigFile('rebel-channel-vonage');
    }

    public function packageBooted(): void
    {
        $config = $this->app->make(Repository::class);

        // The delivery-status webhook is independent of the Verify provider: it only
        // needs the signature secret (to validate signed callbacks), not registered
        // credentials, so we register the route before the credentials gate below.
        $this->registerWebhookRoute($config);

        // No credentials → nothing Vonage-backed is wired.
        if (! $this->hasCredentials($config)) {
            return;
        }

        // Bind the real gateway only when not already bound (so a test can bind a fake first).
        if (! $this->app->bound(VonageGateway::class)) {
            $this->app->singleton(VonageGateway::class, function () use ($config): RestVonageGateway {
                return new RestVonageGateway(
                    $this->app->make(HttpFactory::class),
                    $this->stringConfig($config, 'api_key'),
                    $this->stringConfig($config, 'api_secret'),
                );
            });
        }

        if ($config->get('rebel-channel-vonage.register_provider', true) === true && class_exists(ProviderRegistry::class)) {
            $this->app->make(ProviderRegistry::class)->register(
                new VonageVerifyProvider(
                    $this->app->make(VonageGateway::class),
                    $this->brand($config),
                    $this->channels($config),
                    $this->stringConfig($config, 'sms_from'),
                ),
            );
        }
    }

    /**
     * Register the POST DLR-callback route when the webhook is enabled. No auth
     * middleware: Vonage posts server-to-server and the controller verifies the
     * `sig` parameter itself.
     */
    private function registerWebhookRoute(Repository $config): void
    {
        if ($config->get('rebel-channel-vonage.webhook.enabled', true) !== true) {
            return;
        }

        $path = $this->stringConfig($config, 'webhook.path');

        Route::post(
            $path !== '' ? $path : 'rebel/vonage/status',
            VonageStatusController::class,
        )->name('rebel-vonage.status');
    }

    private function hasCredentials(Repository $config): bool
    {
        return $this->stringConfig($config, 'api_key') !== ''
            && $this->stringConfig($config, 'api_secret') !== '';
    }

    private function brand(Repository $config): string
    {
        $brand = $this->stringConfig($config, 'brand');

        return $brand !== '' ? $brand : 'Verify';
    }

    /**
     * @return list<string>
     */
    private function channels(Repository $config): array
    {
        $default = ['sms', 'voice'];
        $value = $config->get('rebel-channel-vonage.channels');

        if (! is_array($value)) {
            return $default;
        }

        $out = [];
        foreach ($value as $item) {
            if (is_string($item) && $item !== '') {
                $out[] = $item;
            }
        }

        // A misconfigured (all-empty) list would register a provider that supports
        // nothing; fall back to the defaults so the provider stays useful.
        return $out === [] ? $default : $out;
    }

    private function stringConfig(Repository $config, string $key): string
    {
        $value = $config->get("rebel-channel-vonage.{$key}");

        return is_string($value) ? $value : '';
    }
}
