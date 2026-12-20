<p align="center">
  <a href="https://geodineum.com">
    <img src="https://geodineum.com/wp-content/uploads/2026/07/logo_geodineum_launch.png" alt="Geodineum" width="128">
  </a>
</p>

# gCore Contracts

Interface contracts for gCore premium managers, plus a small shared event store.

## What it is

A Composer package (`geodineum/gcore-contract`, namespace `gCore\Contracts\`, PHP 7.4 or later). It holds the PHP interfaces that premium gCore managers implement, so a caller depends on the interface and not on a particular implementation, and the `Events\` classes (`EventStore`, `Kept`, `Replay`, `Ids`, `Sealer`) that modules use to keep documents and their event history in ValKey. The public gCore does not depend on this package: its free-tier stubs implement a matching interface set kept inside gCore (`gCore\Modules\Core\Interfaces\Extensions`).

## Public build surface

Everything under `src/` is the public surface; the docblock on each interface is the per-method reference.

| Namespace | Contents |
|---|---|
| `Shared` | `ModuleInterface` (base of every manager), `PaymentGatewayInterface`, `PaymentLedgerInterface` |
| `Premium` | `Analytics`, `Comms`, `Inference`, `Manifest`, `Metrics`, `Mollie`, `Optimization`, `Planning`, `SEO`, `State`, `Template`, `Topology` `ManagerInterface` (each extends `ModuleInterface`) |
| `Events` | `EventStore`, `Kept`, `Replay`, `Ids`, `Sealer` |

## Capabilities

- One type per manager, so implementations are swappable.
- Provider-neutral payments: exact decimal amounts, idempotent start and refund.
- An event store with per-record leases; personal fields leave the process only sealed.

## Contract

Keys, event fields, lease functions, seal-tool path and environment variables: [CONTRACT.md](CONTRACT.md) (agents: [CONTRACT.scn.md](CONTRACT.scn.md)).

## Quick start

```bash
composer require geodineum/gcore-contract
```

```php
use gCore\Contracts\Premium\MetricsManagerInterface;

class MyMetricsManager implements MetricsManagerInterface
{
    // implement every method of the interface and of ModuleInterface
}

function record(MetricsManagerInterface $metrics): void
{
    $metrics->trackMetric('cache_hit');
}
```

## Limits worth knowing

- Adding a method to an interface breaks existing implementers.
- Nothing here checks that a class a consumer loads implements these interfaces.
- Tests: `php tests/SealerTest.php` (the `Sealer` only).

## Versioning

Semantic versioning. Major: any change to an interface signature or a new interface method. Minor: new interfaces and classes. Patch: documentation and bug fixes.

## Collaborate

Contributions are welcome. Open issues and pick up work on the ecosystem board
at [geodineum.com](https://geodineum.com); issues tagged `good-first-issue` are
a good place to start.

- Fork, branch, and open a pull request against `main`.
- Any change to a wire contract must update **both** `CONTRACT.md` and
  `CONTRACT.scn.md` in the same commit.
- A change to a signed extension must be re-signed in the same commit.

## Author & support

Built by **Niels Erik Toren**.

If you want to support the work:

| Currency | Address |
|---|---|
| Bitcoin (BTC) | `bc1qwf78fjgapt2gcts4mwf3gnfkclvqgtlg4gpu4d` |
| Ethereum (ETH) | `0xf38b517Dd2005d93E0BDc1e9807665074c5eC731` / `nierto.eth` |
| Monero (XMR) | `8BPaSoq1pEJH4LgbGNQ92kFJA3oi2frE4igHvdP9Lz2giwhFo2VnNvGT8XABYasjtoVY2Qb3LVHv6CP3qwcJ8UnyRtjWRZ5` |

## Disclaimer

This software is provided **"as is"**, without warranty of any kind, express or
implied. Use of this software is entirely at your own risk. In no event shall the
author or contributors be held liable for any damages arising from the use or
inability to use this software.

## License

Licensed under either of

* [Apache License, Version 2.0](LICENSE-APACHE)
* [MIT License](LICENSE-MIT)

at your option.

## Part of the Geodineum ecosystem

This package is the contract layer for the premium managers of [gCore](https://github.com/geodineum/gCore), the PHP manager-of-managers framework in the [Geodineum](https://github.com/geodineum) ecosystem.
