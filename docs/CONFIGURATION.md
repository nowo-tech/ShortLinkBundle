# Configuration

## Table of contents

- [Full reference](#full-reference)
- [Validation](#validation)
- [Environment variables](#environment-variables)
- [Settings and where they come from](#settings-and-where-they-come-from)
  - [Settings from the database](#settings-from-the-database)
  - [All settings](#all-settings)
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
        quarantine: P365D            # ISO 8601 duration; null = deleted codes stay taken forever, P0D = no quarantine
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
    runtime_settings:                # "Settings from the database" below
        source: config               # config | instance_settings (needs nowo-tech/instance-settings-bundle)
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
  or null, at most 1000 years. The purge checks the three before it deletes anything: when one cannot be used it deletes
  nothing, says which one, without its value, and exits with 1.
- `code.quarantine: P0D` means no quarantine: the next purge frees a deleted code, and somebody else can take it. `null`
  is the opposite, the code stays taken forever.
- `click_log.retention` must be at least `click_log.rollup.lag_days` + 1 days (the rollup recomputes those days from
  raw rows), and `click_log.rollup.retention`, when set, at least `click_log.retention`. Literal values are checked when
  the container is built; `nowo:short-link:purge` and `nowo:short-link:rollup` check the values in force on every run,
  also that `lag_days` is between 0 and 30.
- `tenancy.context` needs `access.provider`: the default role-based access grants the same role in every tenant, so a
  multi-tenant host must give an access port that checks the tenant (the container refuses to build otherwise).
- `REQ-CFG-001` (profiles) does not apply: one instance-wide configuration; per-tenant variation goes through the ports.

## Environment variables

Keys read at runtime accept an env placeholder (`%env(…)%`, integers as `%env(int:…)%`): `public_base_url`,
`quota.default_limit`, `code.quarantine`, `click_log.retention`, `click_log.rollup.retention`, the rate-limit
`interval` and `limit` keys, `ui.tenant_route_parameter`, `ui.page_size` and the other integers, `code.reserved`,
`target.self_paths`, `target.own_hosts` and `target.denylist.hosts`. Their value is checked when it is read; a
duration or a `lag_days` that cannot be applied makes the purge fail without deleting anything. The page size, the days
of the statistics and of the CSV, `quota.lock_timeout`, `rollup.referrer_top_n` and the IPv6 prefixes are kept within
the documented maximum (and the first five within the minimum). The settings of the port below are
resolved one by one, when each is asked for: the purge and the rollup do not need the variables of the pages, nor the
pages the one of `click_log.retention`. `redirect.path_prefix`, `ui.path_prefix`,
`doctrine.table_prefix`, `target.allow_own_host` and `runtime_settings.source` are used while the container and the
routes are compiled and refuse an env placeholder.

## Settings and where they come from

Every setting comes from this configuration (literal values or environment variables). Three of them, the **runtime
settings**, can also come from the database, so an administrator changes them without a deploy: the ones whose
"Env-only" column says `no` in [All settings](#all-settings). The bundle reads them through one port,
`Nowo\ShortLinkBundle\Settings\ShortLinkConfigProviderInterface`, every time it needs a value: a change applies to the
next request, also in a FrankenPHP worker that keeps the kernel booted.

### Settings from the database

With [InstanceSettingsBundle](https://github.com/nowo-tech/InstanceSettingsBundle) (^1.13.1) installed and enabled:

```yaml
nowo_short_link:
    runtime_settings:
        source: instance_settings
```

The bundle then adds the section `short_link` to the settings page:

| Field | Replaces | Accepts |
| --- | --- | --- |
| `click_log_retention` | `click_log.retention` | ISO 8601 duration, at least `click_log.rollup.lag_days` + 1 days and at most `click_log.rollup.retention` |
| `page_size` | `ui.page_size` | 10..100 |
| `stats_default_days` | `ui.stats_default_days` | 1..366 |

Limits are not in the section: `quota.default_limit` and `ui.csv_max_days` come from the configuration. The port serves
them too, so your own provider can decide them (below).

- **An empty field keeps the configured value**, which the form shows under the field. Emptying the retention can
  therefore shorten it: with `P5Y` stored and `P90D` configured, the next purge deletes everything older than 90 days.
  "Keep raw clicks" is an empty field *and* `click_log.retention: null`; the database cannot store it over a configured
  value.
- **A number out of its bounds** (written to the store without the form) is brought to the nearest bound; a stored value
  that is not a number counts as empty.
- **A wrong retention deletes nothing.** That includes a row that exists but holds something else than a text (written
  without the form, or by a data migration): it is not an empty field. `nowo:short-link:purge` prints the reason,
  deletes nothing at all and exits with 1; `nowo:short-link:rollup` still rolls the days that were never rolled, and
  recomputes none.
- **Each value is read when it is asked for.** The limits come from the configuration, so asking for one never reads the
  store: creating a link makes no settings query.
- **When the store cannot be read** the page size and the days of the statistics fall back to the configured value. The
  retention does not: it is unusable (as above), because the configured one could be shorter than the stored one. A
  warning names the setting, what happens to it and the exception class, never the message.
- **Two failures are rethrown** instead: a lock conflict, and any failure while a transaction is open on the connection of
  the bundle. The transaction may already be lost, and going on would hide the cause behind the next statement
  ([CONCURRENCY.md](CONCURRENCY.md)).
- **Environment variables.** The section resolves none when it is registered or asked for its fields, so the cache warm-up
  and the settings of other sections never need one. When a configured value cannot be resolved or used on the settings
  page, for example because its variable exists only where the purge runs, the help text appears without the value. A
  retention is checked against `click_log.rollup.lag_days` and `click_log.rollup.retention`: when one of them is not
  available or is wrong there, the form says that the retention could not be checked and saves nothing.

To serve the values from somewhere else, alias the port to your own service; `runtime_settings.source` stays `config`:

```php
use Nowo\ShortLinkBundle\Settings\{ConfiguredShortLinkConfigProvider, ShortLinkConfig, ShortLinkConfigProviderInterface};

final readonly class AppShortLinkConfigProvider implements ShortLinkConfigProviderInterface
{
    public function __construct(private ConfiguredShortLinkConfigProvider $configured, private MySettings $settings) {}

    // Called on every use: read the current values here and keep nothing in the service.
    public function current(): ShortLinkConfig
    {
        return $this->configured->current()->with(pageSize: $this->settings->shortLinksPerPage());
    }
}
```

`with()` keeps what you leave out. Every value also takes a closure, called when the value is asked for: use it when
reading your store costs a query. Two values have their own way to say "no limit": `withoutQuotaLimit()`, and
`with(clickRetention: new ClickRetention(null))` to keep raw clicks. If you build a `ShortLinkConfig` yourself, the
retention is a required argument: it is the value that deletes data. When your store holds a retention you cannot use,
return `ClickRetention::unreadable()`; do not fall back to another one.

```yaml
services:
    App\ShortLink\AppShortLinkConfigProvider: ~
    Nowo\ShortLinkBundle\Settings\ShortLinkConfigProviderInterface: '@App\ShortLink\AppShortLinkConfigProvider'
```

### All settings

The same list in code: `Nowo\ShortLinkBundle\Settings\ShortLinkSettings::settings()`. "Default" is JSON. "Why" says why a
setting may come from the database (`display`, `business`) or not: `security` (a security control), `privacy` (what is
stored about a visitor), `limit` (protects the system), `bound` (another setting is checked against it) and `wiring`
(which services, routes, templates or tables exist).

| Setting | Type | Default | Secret | Env-only | Why |
| --- | --- | --- | --- | --- | --- |
| `click_log.retention` | duration | `"P90D"` | no | no | business: how long the product keeps raw clicks; checked again on every purge, a wrong value deletes nothing |
| `ui.page_size` | int | `25` | no | no | display: rows per page of the list |
| `ui.stats_default_days` | int | `30` | no | no | display: range the statistics page opens with |
| `public_base_url` | string | `null` | no | yes | security: host of the printed links and of the own-origin check |
| `redirect.path_prefix` | string | `"/s"` | no | yes | wiring: route path, compiled |
| `redirect.status` | enum | `302` | no | yes | wiring: redirect contract with caches and clients |
| `redirect.not_found_template` | string | `"@NowoShortLinkBundle/redirect/not_found.html.twig"` | no | yes | wiring: Twig template name |
| `redirect.rate_limit.enabled` | bool | `true` | no | yes | limit: protects the public redirect |
| `redirect.rate_limit.cache_pool` | string | `"cache.app"` | no | yes | wiring: service id |
| `redirect.rate_limit.ipv6_prefix` | int | `64` | no | yes | limit: who shares a rate limit |
| `redirect.rate_limit.misses.limit` | int | `20` | no | yes | limit: slows down code guessing |
| `redirect.rate_limit.misses.interval` | string | `"1 minute"` | no | yes | limit: slows down code guessing |
| `redirect.rate_limit.hits.limit` | int | `120` | no | yes | limit: protects the click log |
| `redirect.rate_limit.hits.interval` | string | `"1 minute"` | no | yes | limit: protects the click log |
| `redirect.rate_limit.over_limit_hits` | enum | `"redirect_unlogged"` | no | yes | limit: answer over the hit limit |
| `code.random_length` | int | `7` | no | yes | security: how hard a code is to guess |
| `code.allow_custom` | bool | `true` | no | yes | security: whether people may choose codes |
| `code.reserved` | list | `[]` | no | yes | security: codes nobody may take |
| `code.blocklist` | bool | `true` | no | yes | security: offensive substrings in generated codes |
| `code.max_attempts` | int | `5` | no | yes | limit: retries after a collision |
| `code.quarantine` | duration | `"P365D"` | no | yes | security: keeps a deleted code from being taken over |
| `code.custom_code_rate_limit.enabled` | bool | `true` | no | yes | limit: slows down code enumeration |
| `code.custom_code_rate_limit.limit` | int | `10` | no | yes | limit: slows down code enumeration |
| `code.custom_code_rate_limit.interval` | string | `"1 minute"` | no | yes | limit: slows down code enumeration |
| `code.custom_code_rate_limit.limiter` | string | `null` | no | yes | wiring: service id |
| `target.max_length` | int | `2048` | no | yes | limit: size of a stored target |
| `target.guard` | string | `"auto"` | no | yes | security: which target guard runs |
| `target.recheck_max_unresolvable_percent` | int | `20` | no | yes | security: when the recheck stops |
| `target.recheck_min_sample` | int | `20` | no | yes | security: when the recheck stops |
| `target.save_resolve_dns` | bool | `true` | no | yes | security: DNS check of the target guard |
| `target.self_paths` | list | `["/s/"]` | no | yes | security: refuses redirect chains |
| `target.own_hosts` | list | `[]` | no | yes | security: hosts of the self-chain and own-origin checks |
| `target.allow_own_host` | bool | `false` | no | yes | security: relaxes the target guard; compiled |
| `target.denylist.hosts` | list | `[]` | no | yes | security: refused targets; use the provider for a list in the database |
| `target.denylist.provider` | string | `null` | no | yes | wiring: service id |
| `click_log.enabled` | bool | `true` | no | yes | privacy: whether visits are recorded |
| `click_log.write` | enum | `"terminate"` | no | yes | wiring: which services write the clicks |
| `click_log.store.ip_prefix` | bool | `true` | no | yes | privacy: data stored about a visitor |
| `click_log.store.user_agent_family` | bool | `true` | no | yes | privacy: data stored about a visitor |
| `click_log.store.referrer_host` | bool | `true` | no | yes | privacy: data stored about a visitor |
| `click_log.store.country` | bool | `true` | no | yes | privacy: data stored about a visitor |
| `click_log.ipv4_prefix` | int | `24` | no | yes | privacy: how much of an address is stored |
| `click_log.ipv6_prefix` | int | `48` | no | yes | privacy: how much of an address is stored |
| `click_log.country_resolver` | string | `null` | no | yes | wiring: service id |
| `click_log.honour_gpc` | bool | `true` | no | yes | privacy: respects the browser signal |
| `click_log.rollup.lag_days` | int | `2` | no | yes | bound: lower bound of `click_log.retention` |
| `click_log.rollup.referrer_top_n` | int | `50` | no | yes | limit: size of the daily table |
| `click_log.rollup.retention` | duration | `null` | no | yes | bound: upper bound of `click_log.retention` |
| `tenancy.context` | string | `null` | no | yes | wiring: service id |
| `access.provider` | string | `null` | no | yes | wiring: service id |
| `access.view_role` | string | `"ROLE_ADMIN"` | no | yes | security: who may see the pages |
| `access.manage_role` | string | `"ROLE_ADMIN"` | no | yes | security: who may change links |
| `access.enforce_in_manager` | bool | `true` | no | yes | security: access check of the PHP API |
| `quota.provider` | string | `null` | no | yes | wiring: service id; a provider replaces `quota.default_limit` |
| `quota.default_limit` | int | `null` | no | yes | limit: how many links a tenant can have; unlimited when null |
| `quota.counted_kinds` | list | `["manual"]` | no | yes | wiring: validated against `kinds` at build |
| `quota.lock_timeout` | int | `10` | no | yes | limit: database lock timeout |
| `kinds.*.allow_custom_code` | bool | `true` | no | yes | security: whether people may choose codes |
| `kinds.*.show_in_ui` | bool | `true` | no | yes | security: whether the pages reach links of the kind |
| `kinds.*.counted` | bool | `true` | no | yes | wiring: validated with `quota.counted_kinds` |
| `ui.enabled` | bool | `false` | no | yes | wiring: registers the pages and their routes |
| `ui.path_prefix` | string | `"/short-links"` | no | yes | wiring: route path, compiled |
| `ui.tenant_route_parameter` | string | `null` | no | yes | wiring: route parameter name |
| `ui.layout_template` | string | `null` | no | yes | wiring: Twig template name |
| `ui.csv_max_days` | int | `366` | no | yes | limit: size of an export; never more than 366 |
| `doctrine.entity_manager` | string | `null` | no | yes | wiring: needed to reach the database |
| `doctrine.connection` | string | `null` | no | yes | wiring: needed to reach the database |
| `doctrine.table_prefix` | string | `""` | no | yes | wiring: table names |
| `doctrine.mapping` | enum | `"xml"` | no | yes | wiring: mapping driver |
| `doctrine.close_open_transaction_at_boundary` | bool | `false` | no | yes | wiring: connection handling in worker mode |
| `conflict_response.status` | int | `null` | no | yes | wiring: answer to clients that retry |
| `conflict_response.retry_after` | int | `null` | no | yes | limit: wait before a retry |
| `conflict_response.commit_tracking` | enum | `"bundle"` | no | yes | wiring: registers a DBAL middleware |
| `runtime_settings.source` | enum | `"config"` | no | yes | wiring: chooses the settings provider |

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
