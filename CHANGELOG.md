# Changelog

Follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.1.0] - 2026-08-06

### Added

- `TenantOwnedTrait` supplies the tenant column and accessor, so a tenant-scoped
  entity needs one attribute, one interface and one `use` rather than repeating
  four things per entity. It also makes `TenantOwnedInterface` hard to forget,
  which matters because forgetting it silently disables the voter's ownership
  check.
- `preset: api` and `preset: web` configuration presets. A preset only fills in
  keys the application did not state, so explicit configuration always wins.
  `preset: api` removes the need for an API-first application to disable a
  subdomain resolver it never wanted or set a base domain it has no subdomains
  for.
- Issuer validation for APIs (`security.api.issuer.enabled`). With one identity
  provider realm per tenant - the usual Keycloak arrangement - the tenant claim
  inside a token proves nothing on its own, because any trusted realm can mint a
  token carrying any claim value. `TenantIssuerAssertionListener` compares the
  verified `iss` against the tenant's expected issuer, and runs ahead of the
  claim assertion so a token from the wrong provider is rejected before its
  claims are trusted.

### Fixed

- The tenant filter's metadata registry is now installed when
  `TenantFilterInitializer` is constructed, and `DiscriminatorIsolationStrategy`
  takes one so the registry is guaranteed present before the filter can be
  enabled. Previously it was installed only on `kernel.request` and
  `console.command`, so anything reaching the EntityManager outside those -
  functional tests, data fixtures, Messenger workers between messages - hit an
  unconfigured filter and got `MisconfiguredFilterException`. Failing closed was
  correct, but nothing had offered an opportunity to configure it.

### Changed

- The missing-membership-provider error now says when security was enabled by a
  preset rather than by the application, since the application never wrote
  `security.enabled` itself.

## [1.0.0] - 2026-08-05

First stable release.

### Isolation

- `discriminator` strategy: a Doctrine SQL filter driven by `#[TenantAware]` /
  `#[TenantShared]` attributes, plus a flush listener that rejects cross-tenant
  inserts, updates and deletions.
- `database` strategy: one database per tenant, via a DSN template. Connections
  are pooled per tenant inside a DBAL driver wrapper and bounded by
  `max_connections`.
- `TenantContext::runFor()` clears the EntityManager on entry and exit. This is
  a security control, not an optimisation — see the README.
- Switching is refused while a transaction is open, because DBAL's `close()`
  discards an in-flight transaction silently.
- Tenants spread across different database platforms are rejected: DBAL caches
  the platform on first use, so later tenants would get SQL built for the first
  one's platform.

### Resolution

- Resolver chain with `ExplicitTenantResolver` (300), `HeaderTenantResolver`
  (200, **off by default**) and `SubdomainTenantResolver` (100).
- Doctrine-backed or in-memory tenant registry.

### Security (optional, off by default)

- `TenantTokenAssertionListener` and `TenantUserProvider`: two independent
  defences against cross-tenant session replay.
- `TenantPermissionVoter`: per-tenant permissions, including a subject-ownership
  check.
- `ApiTenantAssertionListener`: the tenant comes from the verified token claim,
  closing the confused-deputy gap on token-authenticated requests.

### Integration (optional, off by default)

- Messenger: `TenantStamp` on dispatch, tenant re-established on consumption.
- Cache: per-tenant key namespacing on explicitly named pools.

### Tooling

- `tenant:list`, `tenant:each`, `tenant:schema:audit`.

### Known limitations

Documented rather than fixed; see the README section of the same name.

- Raw DBAL bypasses the discriminator filter entirely.
- All tenants must share one database platform.
- Per-tenant SSO, schema-per-tenant isolation and a serialization leak guard are
  not implemented.

