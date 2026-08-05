# Changelog

Follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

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

