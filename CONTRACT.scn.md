# gCore-Contract :: CONTRACT primer (SCN)

> one-line: SCN primer — TRUTH = code on disk, this file is a point-in-time compression. Companion: CONTRACT.md (authoritative).

## ::ROLE
Composer pkg `geodineum/gcore-contract` (PSR-4 `gCore\Contracts\`→`src/`, php>=7.4). PHP interfaces premium gCore managers implement + a shared ValKey event store (`Events\`) with a sealing wrapper. No daemon, no config, no network of its own.

## ::ANCHOR
- base: `Shared\ModuleInterface` — static getInstance · initialize(array) · shutdown · isInitialized · getStatus(min keys initialized, stub_mode) · getConfig · updateConfig(array) · getCapabilityVector
- premium (12, all extend ModuleInterface): Analytics · Comms · Inference · Manifest · Metrics · Mollie · Optimization · Planning · SEO · State(+ArrayAccess) · Template · Topology — `src/Premium/<Name>ManagerInterface.php`
- payments (Shared, NOT ModuleInterface): `PaymentGatewayInterface` · optional `PaymentLedgerInterface::paymentMoney`
- events: `Events\EventStore` · `Kept` (a storage that keeps what a site names: event first, sealed, erased when it ends, `compare`/`restore`) · `Replay::rebuild` · `Ids::new/valid` · `Sealer` — `src/Events/`
- exact sigs: `trackMetric(string $metricType, int $value=1, ?array $extra=null): bool` · `trackVisit(): void` (no arg) · `recordJourneyStep(string $visitorHash, string $uri, int $timestamp)` · `Planning: handle(siteId, action, input, actor) · tick(siteId) · actions()` · `Topology::discoverServices(array $requirements, int $limit=10, string $layer='3')`

## ::ARCHITECTURE
Interfaces only except `Events\`. Docblocks carry per-method truth. `PaymentGatewayInterface::STATUSES`=open,pending,authorized,paid,canceled,expired,failed (paid = money arrived). Gateway class named in site config key `payment_gateway`, checked `instanceof`. EventStore: doc→event(first)→state; event before state so a replay repairs a crash between the two.

## ::IO
Gateway: `readiness`→{ready,mode test|live|unconfigured,reason} · `startPayment` req {amount{currency,value}, description≤255, return_url, idempotency_key REQUIRED, [metadata,lines,method,locale,billing_address,shipping_address]} → {ok,id,status,checkout_url(provider https host only),error} · `paymentStatus`→?status · `refund(siteId,paymentId,?amount,description,idempotencyKey)`→{ok,error}. Ledger: {status,currency,amount,refunded,charged_back}|null.
Mollie: creds per site+mode in SECRETS keyspace; live key + `setMode('live')` production-only (host `environment`, else gNode client's) and need payee pin (host config `payee_profile`); `getCredentialStatus` → modes, active, fingerprints, payee_profile, environment, default_keys; `createPayment` writes local record BEFORE checkout url, float refused, `{currency,value}`|`{currency,minor}`; `handleWebhook` re-fetches, `X-Mollie-Signature` HMAC-SHA256 over raw body required when site has secret (else 400).
EventStore ctor `(kv, clock, ns, ?fail, ?Sealer)`; ns `[a-z][a-z0-9_]{0,31}`; kv needs get,set,delete,hSet,hGetAll,xAdd,xRange,fcall; clock `nowMs()`.
Keys: `{site}:<ns>:<type>:<id>` JSON doc (id,v,created_ms,updated_ms) · `{site}:<ns>:ix:<index>` HASH id→"1"|"" · `{site}:<ns>:map:<map>` HASH · `{site}:<ns>:events` STREAM.
Event fields: `pz=1,t=<ns>.<type>.<verb>,id,v,by,ts,p` + (sensitive) `sx,sj,eh(sha256 email),sc(sealed)`; removal verb `deleted`.
Lease: `FCALL GNODE_LOCK_ACQUIRE 1 <res> <site> <token> <ttl>` · `FCALL GNODE_LOCK_RELEASE 1 <res> <site> <token>`; ttl 5s, 40 tries × 25ms. fail reasons `unavailable|notFound|conflict`.
Sealer: pub `/etc/geodineum/store-seal.pub` (env `GEODINEUM_SEAL_PUB`); bin `/usr/local/lib/geodineum/geodineum-seal` (env `GEODINEUM_SEAL_BIN`); exec `<bin> seal --pub <pub> --aad gs1|{stream}|{kind}|{id}|{version}`, plain on stdin, output must start `gs1:`; run only if bin = regular exec file, root-owned, no g/o write, dir root-owned no g/o write.

## ::CONTRACT
PROVIDES → interface signatures above · event-store keys/fields/lease protocol · `gs1` sealing call.
CONSUMES ← ValKey FCALL `GNODE_LOCK_ACQUIRE/RELEASE` (gNode daemon) · storage adapter with the 8 methods · `geodineum-seal` + STORE pubkey (optional; absent key = sealing off).
CONSUMERS: premium manager packages (outside this repo) implement the interfaces; planning/shop modules use EventStore. Public gCore does NOT depend on this package (own copies in `gCore\Modules\Core\Interfaces\Extensions`; resolver `class_exists` by name, no interface check).

## ::USECASES
swap a manager behind one type · third-party implementation · provider-neutral payment start/status/refund · module event history with erasure by subject (`sj`) · rebuild state from events (`Replay`).

## ::LIMITATIONS
- nothing enforces that a loaded class implements an interface here
- adapter has no HDEL: index/map removal writes ""
- failed seal refuses the write; never clear fallback
- sealed fields absent from `p`: rebuild without STORE's key restores documents without them; email maps via `eh`
- `Sealer` tests only (`php tests/SealerTest.php`); interfaces untested
- docblock `@version 1.0.0` on interfaces; changelog tracks changes

## ::GRAPH
DEPENDS_ON: gNode daemon (lock FCALLs) · ValKey · Geodineum-STORE key + `geodineum-seal` (optional).
PROVIDES_TO: premium gCore manager packages · planning/shop modules.
ISOLATED_FROM: public gCore runtime (parallel interface copies).

## ::LATENT
- "event written before state; replay repairs"
- "GNODE_LOCK_ACQUIRE lease 5s 40x25ms; conflict=busy; error=unavailable not busy"
- "sealing: gs1 aad gs1|stream|kind|id|version, GEODINEUM_SEAL_BIN / GEODINEUM_SEAL_PUB"
- "idempotency_key required on startPayment and refund"
- "live Mollie: production only + payee_profile pin"
