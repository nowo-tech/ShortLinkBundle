# FrankenPHP worker mode audit (kernel not reset between requests)

| Field | Value |
|-------|-------|
| Package | `nowo-tech/short-link-bundle` (`symfony-bundle`) |
| Audited revision | S2 redirect (2026-11-12), re-checked per release; last re-check 0.8.0 (`704be94`, 2026-11-23) for the 1.0.0 candidate |
| Audit date | 2026-11-12 |
| Method | Manual review of every file under `src/`; PHPStan `ruleset-classic` + `ruleset-worker-strict` + `ruleset-hardening`; Igor (`composer igor`); `WorkerRequestLoopTest` (one kernel, 2,000 requests, two tenants alternating, memory drift < 1 MiB) |
| **Verdict** | ✅ **Viable** — every S1 service is `readonly` and stateless except the after-commit queue, which holds request-scoped work and drops it at every request / message boundary and on `kernel.reset` when the connection is at level 0 |

## Table of contents

- [Execution model assumed](#execution-model-assumed)
- [Summary](#summary)
- [Rules for the next slices](#rules-for-the-next-slices)
- [Re-audit triggers](#re-audit-triggers)

## Execution model assumed

FrankenPHP worker mode boots the kernel once and serves many requests with the same container. The bundle must work in
the strictest case: **kernel kept alive and NOT reset** (`FRANKENPHP_RESET_KERNEL=false`), with no services resetter
between requests (REQ-RUNTIME-002).

## Summary

| Area | Status | Notes |
|------|--------|-------|
| Mutable state in shared services | ✅ | Only `AfterCommitQueue` (events of writes that joined an open host transaction, weak-keyed by connection, and committed events waiting for nesting level 0), drained at level 0 (ready work, a `draining` flag set and cleared inside one `drain()` call), a connection left inside a transaction reported (closed with `doctrine.close_open_transaction_at_boundary`, recommended in worker mode), and cleared on `kernel.finish_request` (main), `kernel.terminate`, `console.terminate`, Messenger worker events and `kernel.reset` (the reset listener, with the same level check: never inside a transaction, never dropping committed work, audit ZJM R1) |
| Statics | ✅ | None |
| Randomness | ✅ | `random_int()` per character, no seeded engine kept |
| Request-dependent reads | ✅ | Access (token storage), tenant context and short-URL base (request context) are read on every call |
| Redirect | ✅ | `RedirectController`, `RedirectResolver`, `ClickRecorder`, `ClickTerminateListener` are readonly; the click payload travels on the request attribute `_nowo_short_link_click` (removed when recorded) or in a Messenger message; limiters are created per call from their factories |
| Worker tests | ✅ | `WorkerRequestLoopTest` (2,000 requests) and the functional `testOneKeptAliveKernelServesManyCallsWithoutBleedOrGrowth` (300 creates alternating two tenants, no cross-tenant read, memory flat) on both host kinds; `RedirectTest::testOneKeptAliveKernelServesThousandsOfRedirectsWithoutBleedOrGrowth` (5,000 redirects over two tenants and three states, terminate mode, memory flat, in-kernel p95 < 20 ms) |
| Usage and retention ports (0.7.0) | ✅ | `DbalUsageReader` and `DbalSourceRetention` are readonly, keep nothing between calls (the batch loop's counters are locals) and leave no transaction open (each batch is one runner unit; the erasure refuses an open transaction). `UsageRetentionTest::testOneKeptAliveKernelCountsManyTenantsWithoutBleedOrGrowth` (500 counts alternating two tenants, memory flat) on both host kinds |
| Identity-column declaration (0.8.0) | ✅ | `ShortLinkExactKeyColumns` is readonly and builds its list on each call from constructor arguments (table prefix, connection flag) and class constants only |
| Settings port (Unreleased) | ✅ | `ConfigQuota`, the UI controller and the purge / rollup commands hold `ShortLinkConfigProviderInterface` and ask on every use; no resolved value is kept. `ConfiguredShortLinkConfigProvider` holds the immutable configuration; `InstanceSettingsShortLinkConfigProvider` keeps nothing. `testChangedRuntimeSettingsApplyInTheKeptAliveKernel` changes the values under one booted kernel |
| Form dialog (Unreleased) | ✅ | The dialog or page decision reads the header of the current request in the controller call; `ShortLinkPages` is built per request |
| Boot-time caches | ✅ | `NowoShortLinkBundle::getContainerExtension()` keeps its extension (Symfony's own pattern, `@igor-ignore`) |
| Worker test | ✅ | `tests/Integration/Worker/WorkerRequestLoopTest.php` |

## Rules for the next slices

From contract §7.5:

- Every service `readonly`; no memo of codes, links, tenants, IPs or limiter state in properties or statics.
- Per-request data (the click payload) on `Request` attributes only, cleared on `kernel.finish_request`.
- The UA classifier and the reserved / blocklist sets are immutable compiled arrays (container parameters).
- Own DBAL usage: no transaction left open; reconnect-safe.
- With the default EntityManager, the manager detaches only its own entities after each write unit; with a dedicated
  one, `clear()` after each unit and recreate a closed EntityManager.
- `Random\Randomizer(new Random\Engine\Secure())` per call; no seeded engine kept in a service.
- The worker test grows to 5,000 alternating requests over two tenants and three link states (S2).

## Re-audit triggers

Any new service, listener, static, cache or Messenger handler; any change to the redirect path.
