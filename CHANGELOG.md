# Changelog

All notable changes to `padosoft/laravel-rebel-channel-vonage` are documented here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and
[Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.1.0] - 2026-06-04

### Added
- **`VonageVerifyProvider`**: a Rebel Channels `VerificationProvider` **and**
  `MessageDeliveryChannel` backed by Vonage Verify (SMS / voice) + the Vonage SMS API.
  Maps Vonage status codes explicitly (only `0` opens a live challenge; the code is
  checked against the `request_id` from `start()`), and converts any SDK/transport error
  into a clean `provider_error` so the router can fall back.
- **Gateway seam** (`VonageGateway` + `RestVonageGateway` over the Laravel HTTP client:
  Verify `/verify/json` + `/verify/check/json`, SMS `/sms/json`), with a
  `FakeVonageGateway` for offline tests.
- **Delivery-receipt webhook**: a `POST` endpoint (`rebel/vonage/status`, named
  `rebel-vonage.status`) that receives Vonage DLR callbacks (classic SMS-API and newer
  Messages-API shapes) and records a Rebel audit event so the admin panel's Channel
  Performance can show real delivered / failed / cost. Maps statuses to
  `channel.verification.delivered` / `.undelivered` / `.dispatched`, stores the recipient as
  a keyed HMAC (never in clear), and the absolute message price + `price_unit` /
  `message_sid` / `error_code` in metadata.
- **`VonageStatusController`** (`__invoke`) + **`VonageSignatureValidator`** (Vonage's
  `sig` scheme: `md5hash` default plus HMAC `md5`/`sha1`/`sha256`/`sha512`): validates the
  signature when `webhook.validate_signature` is on (403 on bad/missing signature), and is
  defensive (malformed/empty payload → 204, never 500).
- **Auto-registration** into the Channels registry when the `VONAGE_API_KEY` /
  `VONAGE_API_SECRET` credentials are present (nothing Vonage-backed is wired otherwise).
- **Live test suite** (`tests/Live`, opt-in via `REBEL_VONAGE_LIVE=1`) that hits the real
  Vonage Verify API; self-skips when credentials are absent.
- Config file, CI matrix (PHP 8.3/8.4/8.5 × Laravel 12/13), Pest suite, PHPStan level max, Pint.

[Unreleased]: https://github.com/padosoft/laravel-rebel-channel-vonage/compare/v0.1.0...HEAD
[0.1.0]: https://github.com/padosoft/laravel-rebel-channel-vonage/releases/tag/v0.1.0
