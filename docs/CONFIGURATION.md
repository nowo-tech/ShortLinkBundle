# Configuration

## Table of contents

- [Full reference](#full-reference)
- [Validation](#validation)
- [Environment variables](#environment-variables)
- [Messenger click writes](#messenger-click-writes)
- [Own-host targets (`target.allow_own_host`)](#own-host-targets-targetallow_own_host)

- [Routes and prefixes (REQ-SF-004)](#routes-and-prefixes-req-sf-004)
- [FormKit profile](#formkit-profile)
- [Container parameters](#container-parameters)
- [Host application example](#host-application-example)

The tree is strict (REQ-SF-006): unknown keys and invalid values are refused at container build, and the message names
the path and the allowed values. Every key of the contract exists from S0; S1 wires the manager, the ports and the store (no route before S2).

## Full reference

```yaml
nowo_short_link:
    public_base_url: null            # absolute http(s) URL, e.g. '%env(DEFAULT_URI)%'; null or '' = the router request context
    redirect:
        path_prefix: /s              # absolute, no trailing slash, never "/"
        status: 302                  # 302 | 307 (301 / 308 refused: browsers cache them forever)
        not_found_template: '@NowoShortLinkBundle/redirect/not_found.html.twig'
        rate_limit:
            enabled: true
            cache_pool: cache.app    # give a fast shared pool (Redis / APCu); the host application: cache.rate_limiter
            ipv6_prefix: 64          # 56..64: IPv6 clients are limited per network (IPv4 per address)
            misses: { limit: 20, interval: '1 minute' }   # unknown / disabled / expired / deleted codes, per IP
            hits:   { limit: 120, interval: '1 minute' }  # active links, per IP
            over_limit_hits: redirect_unlogged            # redirect_unlogged | block
    code:
        random_length: 7             # 6..16
        allow_custom: true
        reserved: []                 # added to the built-in list, case-insensitive, [a-z0-9-]{1,32}
        blocklist: true              # generated codes skip offensive substrings
        max_attempts: 5              # 1..20 collisions, then length + 1
        quarantine: P365D            # ISO 8601 duration; null = deleted codes stay taken forever
        custom_code_rate_limit:      # per-person limit on custom-code lookups (audits L7 / NY-S4), in redirect.rate_limit.cache_pool
            enabled: true
            limit: 10                # 1..100000 lookups per tenant + actor (free codes count too: the attempt is taken first)
            interval: '1 minute'     # then no custom code is looked up until the window ends
            limiter: null            # CustomCodeLimiterInterface service id; null = symfony/rate-limiter (atomic with symfony/lock)
    target:
        max_length: 2048             # 64..2048
        guard: auto                  # auto (basic + OutboundUrlGuard) | basic | <service id>: a service REPLACES the whole chain (self chain, OutboundUrlGuard, denylist)
        recheck_max_unresolvable_percent: 20  # 0..100 of all checked targets unresolvable → the recheck aborts, checked after every link (0 = on any, once recheck_min_sample links were checked)
        recheck_min_sample: 20       # the threshold applies once this many links were checked
        save_resolve_dns: true       # DNS check on create / update / enable / recheck, never on the redirect
        self_paths: ['/s/']          # targets on own_hosts under these paths are refused (no chains)
        own_hosts: []                # host names, lowercased
        allow_own_host: false        # true = targets on this application's own origins skip the rest of the guard (self_paths stay refused); see below
        denylist:
            hosts: []                # exact host or ".suffix"
            provider: null           # TargetDenylistInterface service id; null = the hosts list
    click_log:
        enabled: true
        write: terminate             # terminate | messenger | sync
        store: { ip_prefix: true, user_agent_family: true, referrer_host: true, country: true }
        ipv4_prefix: 24              # 16..32
        ipv6_prefix: 48              # 32..64
        country_resolver: null       # ClickCountryResolverInterface service (local lookup only); refused with write: messenger
        honour_gpc: true             # Sec-GPC: 1 → count only
        retention: P90D              # raw rows; null = keep
        rollup: { lag_days: 2, referrer_top_n: 50, retention: null }
    tenancy:
        context: null                # ShortLinkTenantContextInterface service id; null = single tenant "default"
    access:
        provider: null               # ShortLinkAccessInterface service id; null = role-based
        view_role: ROLE_ADMIN
        manage_role: ROLE_ADMIN
        enforce_in_manager: true
    quota:
        provider: null               # ShortLinkQuotaInterface service id; null = default_limit
        default_limit: null          # integer >= 0; null (or ~) = unlimited
        counted_kinds: [manual]      # only configured kinds
        lock_timeout: 10             # seconds a counted create waits for the tenant's database lock (1..300); the quota provider runs under it: no slow I/O
    kinds:                           # manual and email are built in; add yours (^[a-z][a-z0-9_]{0,31}$)
        email: { allow_custom_code: false, show_in_ui: false, counted: false }
    ui:
        enabled: false
        path_prefix: /short-links
        tenant_route_parameter: null # route parameter of the host prefix kept in UI links (the host application: uuid)
        page_size: 25                # 10..100
        stats_default_days: 30       # 1..366
        csv_max_days: 366            # 1..366: a longer CSV range keeps its last days
        layout_template: null        # layout of the UI pages; null = the UiKit admin layout (nowo_ui_kit.layouts.admin)
    doctrine:
        entity_manager: null         # null = default EntityManager; dedicated one recommended for DDD hosts
        connection: null             # DBAL connection of the click tables; null = the EntityManager's
        table_prefix: ''             # '' or [a-z][a-z0-9_]{0,29}
        mapping: xml                 # xml | attribute
        close_open_transaction_at_boundary: false  # true = close the connection (rolling back) when still inside a transaction at a request / command / message boundary (worker mode); false = warn only (docs/USAGE.md, delivery of events)
    conflict_response:               # REQ-RUNTIME-003: lock conflicts on the bundle's routes (docs/CONCURRENCY.md)
        status: null                 # 409 | 503; null = transaction-doctrine's conflict_response, else 409
        retry_after: null            # Retry-After seconds of CONFLICT_001; null = transaction-doctrine's, else 1
        commit_tracking: bundle      # bundle (the bundle's connection only) | off
```

A host entry for a built-in kind keeps the built-in values of the flags it leaves out (`kinds: {email: {show_in_ui:
true}}` keeps `allow_custom_code: false` and `counted: false`). A kind is counted by the quota only when it is listed in
`quota.counted_kinds` **and** its `counted` flag is true.

## Validation

- `public_base_url`: absolute `http` / `https` URL with a host, no userinfo, query or fragment; an env placeholder is
  accepted and re-checked at runtime.
- `redirect.path_prefix` and `ui.path_prefix`: absolute, no trailing slash, not `/`, and different from each other.
- `code.reserved`: lowercased, `[a-z0-9-]{1,32}`. The bundle also refuses custom codes starting with `_` or `.` (they
  never match the custom-code pattern).
- Durations (`code.quarantine`, `click_log.retention`, `click_log.rollup.retention`): ISO 8601 (`P90D`, `P1Y`, `PT12H`)
  or null.
- `click_log.retention` must be at least `click_log.rollup.lag_days` + 1 days (the rollup recomputes those days from
  raw rows), and `click_log.rollup.retention`, when set, at least `click_log.retention`.
- `tenancy.context` needs `access.provider`: the default role-based access grants the same role in every tenant, so a
  multi-tenant host must give an access port that checks the tenant (the container refuses to build otherwise).
- `REQ-CFG-001` (profiles) does not apply: one instance-wide configuration; per-tenant variation goes through the ports.

## Environment variables

Keys read at runtime accept an env placeholder (`%env(…)%`, integers as `%env(int:…)%`): `public_base_url`,
`quota.default_limit`, `code.quarantine`, `click_log.retention`, `click_log.rollup.retention`, the rate-limit
`interval` and `limit` keys, `ui.tenant_route_parameter`, `ui.page_size` and the other integers, `code.reserved`,
`target.self_paths`, `target.own_hosts` and `target.denylist.hosts`. Their value is checked when it is read; the
retention cross-check above only runs on literal values. `redirect.path_prefix`, `ui.path_prefix`,
`doctrine.table_prefix` and `target.allow_own_host` are used while the container and the routes are compiled and
refuse an env placeholder.

## Own-host targets (`target.allow_own_host`)

By default a target on the application's own host goes through the whole guard like any other: the self chain refuses
`self_paths` (and `redirect.path_prefix` + `/`), and OutboundUrlGuard refuses it when the host is private or local (an
intranet deployment, `localhost` in development). `allow_own_host: true` lets the application link to its own pages:

```yaml
nowo_short_link:
    public_base_url: '%env(DEFAULT_URI)%'   # e.g. https://beacon.internal:8443
    target:
        allow_own_host: true
        own_hosts: []                       # optional extra hosts (default ports only)
```

- **Own origins** (`scheme://host:port`), from configuration only:
  - the origin of `public_base_url`, with its exact scheme, host and port (`https://beacon.internal:8443` is own;
    `http://beacon.internal:8443` and `https://beacon.internal` are not);
  - each exact host of `target.own_hosts`, as `http://host` (port 80) and `https://host` (port 443). A `.suffix` entry
    never matches, and a non-default port only through `public_base_url`.
- **Never the request:** the `Host` header is never read. It is spoofable unless `framework.trusted_hosts` is set, and
  the recheck command and Messenger workers have no request; a target gets the same verdict over HTTP, on the CLI and in
  a kept-alive FrankenPHP worker.
- **On an own origin:** a path under `self_paths` or `redirect.path_prefix`, at the root and under the path of
  `public_base_url` when it has one (`/app/s/`) (the prefix itself, `/s`, included; compared
  after the router's decoding, `//` and dot-segment collapsing, case-insensitively) is refused as `SelfLoop`; any other
  path is allowed **without** OutboundUrlGuard and the denylist.
- **Everything else** goes to the guard unchanged (the `auto` / `basic` chain, or the `target.guard` service, which
  `allow_own_host` wraps): another port or scheme, a subdomain, `own.example.evil`, an IDN look-alike (its punycode
  differs). Userinfo (`https://own@evil`), scheme-relative (`//own/…`) and backslash forms are refused by `TargetUrl`
  before any guard; case and a trailing dot are normalised first, so they cannot dodge the `SelfLoop` check.
- `allow_own_host` is read while the container is compiled: an env placeholder is refused. `public_base_url` and
  `own_hosts` may still come from env variables.

## Messenger click writes

`click_log.write: messenger` is optional and needs `symfony/messenger`. The bundle dispatches `RecordShortLinkClick`
(a final readonly message carrying the click payload; never the raw IP, so no country is stored in this mode) and
registers its handler `RecordShortLinkClickHandler` (`#[AsMessageHandler]`).

- **Transport.** Route `Nowo\ShortLinkBundle\Infrastructure\Messenger\RecordShortLinkClick` to the transport of your
  choice in `framework.messenger.routing`; without a routing entry the message is handled synchronously, in the request.
- **Retries.** The handler never throws on the click itself: a store failure is logged as a warning with the link id
  and the exception class, and the click is dropped (the click path never fails a request or a worker), so the
  transport's `retry_strategy` does not re-run it. A click whose link is missing, deleted, erased or in another tenant
  is dropped the same way, so a queued click never undoes an erasure. The retry strategy still applies to
  transport-level failures (for example a message that cannot be deserialized).
- **Failure transport.** Set `framework.messenger.failure_transport` so a message that exhausts its transport-level
  retries can be inspected with `messenger:failed:show` and retried or discarded; the message holds no secret.
- **Redelivery.** Delivery is at-least-once: a message redelivered after a worker crash between the write and the
  acknowledgement records the click twice. Clicks are counters, not unique visits, so this is accepted.
- **Logging.** Warnings carry the link id and the exception class only, never the click payload.

## Routes and prefixes (REQ-SF-004)

The routes are `#[Route]` attributes on the two controllers and stay opt-in: hosts import the two documented files,
unchanged since 0.1.

| Import | Loader (type) | How the prefix is applied |
| --- | --- | --- |
| `@NowoShortLinkBundle/Resources/config/routes/redirect.php` | `RedirectRouteLoader` (`nowo_short_link_redirect`) | The attribute path is `%nowo_short_link.redirect_path_prefix%/{code}`; the router resolves the container parameter (from `redirect.path_prefix`), as with the 0.2 PHP route file |
| `@NowoShortLinkBundle/Resources/config/routes/ui.php` | `UiRouteLoader` (`nowo_short_link_ui`) | The attribute paths are relative (`/` for the index, `/new`, `/{id}/edit`, …); the loader prepends `ui.path_prefix` as is (the index is the prefix itself) and returns no route while `ui.enabled` is false |

A `prefix:` / `requirements:` on the host import still applies on top (the host application: `/organizations/{uuid}`). Every route
keeps its 0.2 name, path, methods, requirements, defaults (`_controller`, `_stateless` on the redirect), options and
order, on the standard and the DDD host and with custom prefixes: `tests/Integration/Routing/RouteCollectionFixtureTest.php`
compares the collection with the fixture dumped before the attributes (`tests/Fixtures/Routing/`). The controller
services are registered explicitly (`controller.service_arguments`) and not autoconfigured, so on Symfony >= 7.3 a
host's default `routing.controllers` import never loads them (rule 7, `HostRoutingControllersTest`). Do not import the
controllers with `type: attribute` yourself: that skips `ui.path_prefix` and the `ui.enabled` switch.

## FormKit profile

The UI forms use the FormKit profile `short_link`, prepended by the bundle (`translation_domain: NowoShortLinkBundle`,
`attr.class: nowo-ui-input`). Define `nowo_form_kit.profiles.short_link` yourself to replace it (yours wins).

## Container parameters

| Parameter | Value |
| --- | --- |
| `nowo_short_link.redirect_path_prefix` | `redirect.path_prefix` (e.g. for a stateless firewall pattern) |
| `nowo_short_link.ui_enabled` | `ui.enabled` |
| `nowo_short_link.ui_path_prefix` | `ui.path_prefix` |
| `nowo_short_link.table_prefix` | `doctrine.table_prefix` |
| `nowo_short_link.config` | The processed tree |

## Host application example

From the host application answers (contract §17):

```yaml
nowo_short_link:
    public_base_url: '%env(DEFAULT_URI)%'
    redirect:
        rate_limit:
            cache_pool: cache.rate_limiter
    code:
        reserved: [account, accounts, admin, api, autocomplete, billing, build, chat, dashboard, developer, files, health,
                   hooks, invitation, legal, locale, login, logout, manual, mcp, metrics, offline, organization,
                   organizations, projects, register, reset-password, search, secret, settings, setup, share, status,
                   tasks, time, time-track, tools, uptime, uptime-push, wiki, working-time, beacon, nowo, nowo-tech, s, e]
    target:
        own_hosts: ['beacon.example']
        denylist:
            provider: App\ShortLink\InstanceSettingsDenylist
    tenancy:
        context: App\ShortLink\OrganizationTenantContext
    access:
        provider: App\ShortLink\OrganizationShortLinkAccess
    quota:
        provider: App\ShortLink\PlanShortLinkQuota
    ui:
        enabled: true
        tenant_route_parameter: uuid
```
