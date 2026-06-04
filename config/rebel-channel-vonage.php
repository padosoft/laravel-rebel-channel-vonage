<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Vonage credentials
    |--------------------------------------------------------------------------
    | From the Vonage API Dashboard (https://dashboard.nexmo.com). The API key and
    | secret are shown on the dashboard home page. Both are required for the
    | provider to register; without them the package installs cleanly and stays
    | dormant.
    */
    'api_key' => env('VONAGE_API_KEY'),
    'api_secret' => env('VONAGE_API_SECRET'),

    /*
    |--------------------------------------------------------------------------
    | Verify brand & SMS sender
    |--------------------------------------------------------------------------
    | `brand` is the sender name (max 18 alphanumeric chars) shown in the Verify
    | message body. `sms_from` is the sender ID (an alphanumeric name or a Vonage
    | virtual number) used for plain SMS sends via the Messages/SMS API.
    */
    'brand' => env('VONAGE_BRAND', 'Verify'),
    'sms_from' => env('VONAGE_SMS_FROM'),

    /*
    |--------------------------------------------------------------------------
    | Channels & registration
    |--------------------------------------------------------------------------
    | Which Rebel channels this provider may handle, and whether to auto-register
    | it into the Rebel Channels provider registry on boot (when credentials are
    | present).
    */
    'channels' => ['sms', 'voice'],
    'register_provider' => env('REBEL_VONAGE_REGISTER', true),

    /*
    |--------------------------------------------------------------------------
    | Delivery receipt (DLR) webhook
    |--------------------------------------------------------------------------
    | A POST endpoint that receives Vonage delivery receipts and records a Rebel
    | audit event (delivered / undelivered / dispatched + cost), so the admin
    | panel's Channel Performance shows real numbers.
    |
    | Point Vonage at it by setting the Delivery Receipts webhook URL in the
    | dashboard (Account → API settings → SMS settings, or per-application) to:
    |
    |     https://<your-host>/rebel/vonage/status
    |
    | The route carries NO auth middleware (Vonage posts server-to-server).
    | Vonage only signs callbacks when you enable request signing on the account;
    | when `validate_signature` is true the `sig` parameter is recomputed from the
    | sorted params + your signature secret before the callback is recorded.
    | Disable `enabled` to drop the route entirely.
    */
    'webhook' => [
        'enabled' => env('REBEL_VONAGE_WEBHOOK', true),
        'validate_signature' => env('REBEL_VONAGE_WEBHOOK_VALIDATE', false),
        'signature_secret' => env('VONAGE_SIGNATURE_SECRET'),
        'signature_method' => env('VONAGE_SIGNATURE_METHOD', 'md5hash'),
        'path' => env('REBEL_VONAGE_WEBHOOK_PATH', 'rebel/vonage/status'),
    ],

];
