# Changelog

## 0.1.0-beta.1

- The webhook types `moderation.paused` (the account's moderation was paused: the Free plan's
  monthly limit, or a sign-up under review) and `moderation.resumed` are known event types
  (`EVENT_TYPES`), and the README lists their payloads.

## 0.1.0-beta.0

First preview release.

- `AccessToken` mints EdDSA connection tokens locally (same bytes as the purpleUMe server and the
  other server SDKs), with `Grants`, `maxResolution` and `moderationMode`; `decodeToken`,
  `derivePublicKey` and the format checks.
- `PurpleumeClient` covers the REST API: tokens, regions, rooms (including messages),
  participants, usage, webhooks, events and moderation, with retries, `Retry-After`, and paging
  through Generators. HTTP runs on ext-curl behind a small `Transport` interface.
- `Webhook::verify` and `Webhook::verifyRequest` check `Purpleume-Signature` deliveries and return
  a `WebhookEvent`; `Webhook::sign` produces headers for tests.
