# gCore-Contract — Integration Contract

Composer package `geodineum/gcore-contract` (PSR-4 `gCore\Contracts\` → `src/`, `php >= 7.4`): the PHP interfaces premium gCore managers implement, plus a small event store (`Events\`) that modules share to keep documents, their event history, leases, indexes and lookup maps in ValKey, and to seal personal data before it leaves the process.

---

## 1. PROVIDES

### 1.1 Interfaces

| Symbol | Notes | Source |
|---|---|---|
| `Shared\ModuleInterface` | Base of every manager (1.2) | `src/Shared/ModuleInterface.php` |
| `Premium\AnalyticsManagerInterface` | Visit tracking and reads; `trackVisit(): void` takes no argument, `recordJourneyStep(string $visitorHash, string $uri, int $timestamp)` records a page | `src/Premium/` |
| `Premium\CommsManagerInterface` | Per-site COMMS settings, recent messages, stats, channel test, daemon status (admin and inspection; sends nothing) | `src/Premium/` |
| `Premium\InferenceManagerInterface` | Text generation, chat, embeddings, model management, audit log | `src/Premium/` |
| `Premium\ManifestManagerInterface` | Web app manifest, service worker script, install-prompt stats | `src/Premium/` |
| `Premium\MetricsManagerInterface` | `trackMetric(string $metricType, int $value = 1, ?array $extra = null): bool`, `recordMetric(string $metricType, array $data = []): bool`, reads | `src/Premium/` |
| `Premium\MollieManagerInterface` | Mollie payments (1.4) | `src/Premium/` |
| `Premium\OptimizationManagerInterface` | Asset, header, query and output optimisation hooks | `src/Premium/` |
| `Premium\PlanningManagerInterface` | `handle(string $siteId, string $action, array $input, array $actor): array`, `tick(string $siteId): array`, `actions(): array` | `src/Premium/` |
| `Premium\SEOManagerInterface` | Meta tags, schema, sitemap, robots, canonical, GEO/AI metadata | `src/Premium/` |
| `Premium\StateManagerInterface` | `extends ModuleInterface, \ArrayAccess`: state, subscriptions, transactions, history, validators, middleware | `src/Premium/` |
| `Premium\TemplateManagerInterface` | Template store and render, form security (CSRF, honeypot, spam score) | `src/Premium/` |
| `Premium\TopologyManagerInterface` | Service discovery on the one topology: `discoverServices(array $requirements, int $limit = 10, string $layer = '3')`, `findServices`, `getServiceDetails`, `getLoadSequence`, dimensions, registration | `src/Premium/` |
| `Shared\PaymentGatewayInterface` | Provider-neutral payments (1.3); does not extend `ModuleInterface` | `src/Shared/` |
| `Shared\PaymentLedgerInterface` | Optional, beside a gateway (1.3) | `src/Shared/` |

Method lists are exact in each interface's docblocks; they are not copied here. Every `Premium\*` interface extends `ModuleInterface`.

### 1.2 `ModuleInterface`

| Method | Signature |
|---|---|
| `getInstance` | `static getInstance(): ModuleInterface` |
| `initialize` | `initialize(array $config = []): void` |
| `shutdown` | `shutdown(): void` |
| `isInitialized` | `isInitialized(): bool` |
| `getStatus` | `getStatus(): array` (minimum keys `initialized`, `stub_mode`) |
| `getConfig` | `getConfig(): array` |
| `updateConfig` | `updateConfig(array $config): void` |
| `getCapabilityVector` | `getCapabilityVector(): array` (service-discovery capabilities on the one topology) |

### 1.3 Payments

`PaymentGatewayInterface`: const `STATUSES = ['open','pending','authorized','paid','canceled','expired','failed']` (only `paid` means money arrived).

| Method | Contract |
|---|---|
| `gatewayId(): string` | short stable name |
| `readiness(string $siteId): array` | `{ready: bool, mode: 'test'\|'live'\|'unconfigured', reason: ?string}` |
| `startPayment(string $siteId, array $request): array` | request: `amount {currency, value}` (exact decimal string), `description` (max 255), `return_url`, `idempotency_key` (required; a start without one is refused), optional `metadata`, `lines`, `method`, `locale`, `billing_address`, `shipping_address`; returns `{ok, id, status, checkout_url, error}`; `checkout_url` is only on the provider's own https host |
| `paymentStatus(string $siteId, string $paymentId): ?string` | one of `STATUSES`, null if unknown |
| `refund(string $siteId, string $paymentId, ?array $amount, string $description, string $idempotencyKey): array` | `{ok, error}`; null amount refunds the rest; empty key refused; same key never refunds twice |

A consumer names the gateway class in its site config key `payment_gateway` and checks `instanceof PaymentGatewayInterface`. Start is idempotent on the caller's key; status is the provider's fresh read, never a redirect or webhook body.

`PaymentLedgerInterface::paymentMoney(string $siteId, string $paymentId): ?array` returns `{status, currency, amount, refunded, charged_back}` (exact decimal strings, `"0.00"` when none), null when the payment is unknown.

### 1.4 `MollieManagerInterface`

Methods: `setApiKey(siteId, mode, apiKey)`, `getMode(siteId)`, `setMode(siteId, mode)`, `getCredentialStatus(siteId)`, `verifyCredential(siteId)`, `listMethods(siteId, options)`, `createPayment(siteId, request)`, `getPayment(siteId, paymentId, embed)`, `capturePayment(siteId, paymentId, ?amount)`, `refundPayment(siteId, paymentId, ?amount, description)`, `handleWebhook(siteId, post, headers, rawBody)`, `splitAmount(amount, weights)`, `getWebhookUrl(siteId)`, `getPaymentRecord(siteId, paymentId)`, `listPaymentRecords(siteId, filter)`, `listChargebacks(siteId, filter)`.

| Rule | Detail |
|---|---|
| Credential | stored per site and mode in the site's SECRETS keyspace; never returned or logged; keys are the site's own (a key also held under `{default}` is not used) |
| Live | `setApiKey(..., 'live', ...)` and `setMode('live')` refused on any DTAP tier but production (the host's `environment`, else its gNode client's; never stored config); `setMode('live')` also refused with no live key or no payee pin |
| Payee | pinned by the host's code (initialize config `payee_profile`), never stored config; a payment whose `profileId` differs is cancelled at creation and never applied; live without a pin takes no payment |
| `getCredentialStatus` | redacted: modes holding a key, active mode, per-key fingerprint, `payee_profile` (pfl_… or null), `environment`, `default_keys` |
| `createPayment` | amount `{currency, value}` or `{currency, minor}`, float refused; requires `description`, `redirectUrl`; a local record is written before the checkout URL is returned; idempotency key generated unless `idempotencyKey` is given |
| `handleWebhook` | body is a hint, the payment is re-fetched; a site with its own webhook secret requires `X-Mollie-Signature` (HMAC-SHA256 over the raw body), else 400; idempotent; returns `{ok, status, paymentId, applied, reason}` |

### 1.5 `Events\` — event store

`Events\EventStore(object $kv, object $clock, string $ns, ?callable $fail = null, ?Sealer $sealer = null)`

| Constructor input | Rule |
|---|---|
| `$ns` | `/\A[a-z][a-z0-9_]{0,31}\z/`, else `InvalidArgumentException` |
| `$kv` | must have `get, set, delete, hSet, hGetAll, xAdd, xRange, fcall`, else reason `unavailable`; `set` takes an optional TTL in seconds |
| `$clock` | `nowMs(): int` |
| `$fail` | `callable(string $reason, string $message): \Throwable`; default throws `RuntimeException("{reason}: {message}")` |

Keys (`{site}` literal braces = hash tag):

| Key | Type | Content |
|---|---|---|
| `{site}:<ns>:<type>:<id>` | string | one JSON document (`id`, `v`, `created_ms`, `updated_ms` set by `mutate`) |
| `{site}:<ns>:ix:<index>` | HASH | `id → "1"` member, `""` removed |
| `{site}:<ns>:map:<map>` | HASH | `field → value`, `""` removed |
| `{site}:<ns>:events` | STREAM | one entry per write |

Event fields (`XADD ... *`): `pz`=`1` (kept by Geodineum-STORE), `t`=`<ns>.<type>.<verb>` (`<ns>.<type>.deleted` on removal), `id`, `v` (document version), `by` (`kind` or `kind:id` of the actor), `ts` (ms), `p` (JSON state; personal fields removed when sealed). When `sensitive` fields are present: `sx` (their names, comma-joined), `sj` (subject id: the document's `subject`, `customer` or `agent` when a string, else its `id`), `eh` (sha256 of `email` when the document has one), `sc` (sealed JSON of the personal fields; only when sealing is on).

| Method | Contract |
|---|---|
| `keyFor(ns, site, ...parts)` (static) | `{site}:<ns>:<parts joined by ':'>` |
| `load(site, type, id): ?array`, `loadAll(site, type, index): array` | read documents |
| `mutate(site, type, id, verb, actor, fn, sensitive = [])` | under a lease; event written before the state; `fn` returns the new document or null (unchanged; `notFound` if none exists) |
| `remove(site, type, id, actor, sensitive = ['email','name','rules']): bool` | event `deleted` carries the last state, then deletes |
| `index`, `members`, `mapPut`, `mapGet` | index and map hashes (the adapter has no HDEL) |
| `put(key, value, ?ttl)`, `get(key)`, `drop(key)` | plain values, not entities or events |
| `withLease(site, resource, fn)`, `tryLease(site, resource, token, ttlSeconds): bool`, `releaseLease(site, resource, token): bool` | leases |
| `events(site, from = '-', to = '+', ?count)` | stream read, oldest first, each with `_id` |
| `event(site, kind, id, version, actor, state, sensitive)`, `actorTag(actor)` | event write and actor tag |
| `ns()`, `sealing()` | accessors |

Lease: `FCALL GNODE_LOCK_ACQUIRE 1 <resource> <site> <token> <ttl>` returns 1 when taken; `FCALL GNODE_LOCK_RELEASE 1 <resource> <site> <token>` returns 1 when released. TTL 5 s; up to 40 tries 25 ms apart. Reasons passed to `$fail`: `unavailable` (adapter lacks a method, the lock call errors or answers a non-integer, or sealing fails), `notFound`, `conflict` (lease busy after the last try).

`Events\Replay::rebuild(object $kv, string $ns, string $site, array $events, callable $indexOf, array $emailMaps = []): array{applied:int, skipped:int}` rebuilds documents, indexes and maps from events (`t`, `id`, `v`, `p`, `eh`); `$kv` needs `set, delete, hSet`. Sealed fields are not in `p`; a rebuild from the stream restores documents without them, and the email maps come back through `eh`.

`Events\Ids::new(string $prefix): string` returns `<prefix>_<16 hex>`; `Ids::valid(string $id): bool`.

### 1.6 `Events\Sealer`

`Sealer::fromEnvironment(): ?Sealer` returns null (sealing off) when the public key file is not readable; `new Sealer(string $bin, string $pub, int $owner = 0)`; `Sealer::context(stream, kind, id, version)` = `gs1|{stream}|{kind}|{id}|{version}`; `Sealer::untrusted(file, dir, owner = 0): ?string`; `trustedBin(): string`; `seal(string $plain, string $context): string`.

| Item | Value |
|---|---|
| Public key | `Sealer::PUB` = `/etc/geodineum/store-seal.pub`; override env `GEODINEUM_SEAL_PUB` |
| Tool | `Sealer::BIN` = `/usr/local/lib/geodineum/geodineum-seal`; override env `GEODINEUM_SEAL_BIN` |
| Run | `<bin> seal --pub <pubkey> --aad <context>`; plaintext on stdin; output must start `gs1:` and exit 0, else `RuntimeException` |
| Trust check | the tool is a regular, executable file owned by root, not writable by group or others, in a directory owned by root and not writable by group or others; else `RuntimeException`, no run |
| Failure | a failed seal makes `EventStore` refuse the write (`unavailable`); personal data never falls back to clear |

---

## 2. CONSUMES / REQUIRES

| Needs | By |
|---|---|
| ValKey with FCALL functions `GNODE_LOCK_ACQUIRE`, `GNODE_LOCK_RELEASE` (gNode daemon) | `EventStore` |
| A storage adapter object with the 8 methods in 1.5 | `EventStore` |
| `geodineum-seal` tool and STORE's public key on the node | `Sealer` (optional: no key, no sealing) |
| PHP `proc_open` | `Sealer::seal` |

Nothing is required from the interfaces' side beyond PHP.

## 3. WHO USES THIS PACKAGE

Premium manager packages (not in this repository) `require` it and implement the `Premium\*` interfaces and `Shared\PaymentGatewayInterface`; planning and shop modules run on `Events\EventStore`. The public gCore does not depend on this package: its free-tier stubs implement gCore's own interface set in `gCore\Modules\Core\Interfaces\Extensions`, kept by hand to match these signatures, and gCore's extension resolver loads a registered class by name without checking an interface. Third parties may implement these interfaces; nothing in this package enforces that a loaded class does.

## 4. ADHERENCE

`php tests/SealerTest.php` covers `Sealer` (trust check and failure paths). The interfaces carry no executable code.
