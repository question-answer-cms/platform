# Q&A CMS Extension SDK Guide

This guide explains how to build, test, and package extensions for Q&A CMS using only the public contracts in `app/Contracts/`. A complete working example lives in [`extensions/sample-badges/`](sample-badges/).

## 1. Architecture & Layer Rules

Extensions live under `extensions/<slug>/` and are checked in CI by `python3 tools/validate_architecture.py`:

- Every PHP file **must** begin with `declare(strict_types=1);`.
- Extensions **may only** import `QuestionAnswer\Contracts\*`, their own `QuestionAnswer\Extensions\*` namespace, `Psr\*`, and PHP 8.5 built-ins.
- Extensions **must never** import `QuestionAnswer\Core\*` or `QuestionAnswer\Modules\*` concrete classes.
- No runtime directory scanning or reflection on the request path: all routes, services, listeners, template namespaces, template slots, and migrations are declared statically and compiled into OPcache-friendly PHP artifacts at install/activation time.

## 2. Directory Layout

```text
extensions/
  sample-badges/
    extension.json              # Required manifest validated at install time
    README.md
    src/
      SampleBadgesModule.php    # Implements QuestionAnswer\Contracts\Extension\ModuleInterface
      BadgeCatalog.php          # Service registered via ContainerBuilder
      BadgeController.php       # Route handler
      AnswerAcceptedBadgeListener.php # Lazy PSR-14 event listener
      CreateSampleBadgesTable.php     # Implements QuestionAnswer\Contracts\Database\Migration
    views/
      badge-pill.php            # Template rendered in a declared UI slot
    lang/
      en/
        badges.php              # Locale message catalog returning array<string, string>
```

## 3. Manifest (`extension.json`)

Manifests are validated at install/build time against `app/Modules/Extensions/extension.manifest.schema.json` into an immutable `ExtensionManifest`:

```json
{
  "id": "qa-cms/sample-badges",
  "name": "Sample Badges",
  "version": "1.0.0",
  "type": "plugin",
  "core": "^0.4.0",
  "php": "^8.5.0",
  "license": "Apache-2.0",
  "entrypoint": "QuestionAnswer\\Extensions\\SampleBadges\\SampleBadgesModule",
  "dependencies": {},
  "capabilities": [
    "template.slots",
    "admin.nav",
    "migrations.rollback_on_uninstall"
  ]
}
```

- `id`: `<vendor>/<name>` lowercase slug.
- `type`: one of `plugin`, `theme`, `module`, `widget`, `provider`, `adapter`, `mcp-tool`, or `languages`.
- `core` / `php`: semver constraints verified before install and migration.
- `entrypoint`: FQCN implementing `QuestionAnswer\Contracts\Extension\ModuleInterface` (omitted for data-only `languages` packs).
- `capabilities`: declare `template.slots`, `admin.nav`, and `migrations.rollback_on_uninstall` (or `migrations.keep_on_uninstall`) as needed.

## 4. Implementing `ModuleInterface`

Implement `QuestionAnswer\Contracts\Extension\ModuleInterface`:

- `id(): string` — matches `extension.json` `id`.
- `registerServices(ContainerBuilder $builder): void` — register services with `ServiceDefinition`. Decorating a contract is allowed; replacing a security primitive (`Authorizer`, `Escaper`, `OutboundHttpClient`, `SecretBox`) is refused unless an administrator explicitly confirms it.
- `routes(): array` — declare HTTP routes (`name`, `method`, `path`, `handler`, optional `queryBudget`, `cacheable`). Extension routes can never shadow a core route by method+path or name.
- `eventListeners(): array` — map event names to `[['service' => ListenerClass::class, 'priority' => 10]]`. Listeners are instantiated **lazily** only when their event fires.
- `templateNamespaces(): array` & `templateSlots(): array` — map template namespaces and UI slots ordered by priority descending. Plain-string slot output is automatically escaped via `Escaper::html()`; only typed `SafeHtml` passes through raw.
- `migrations(): array` — return ordered `Migration` class names. Migrations run namespaced by extension ID (`ext:<id>:<version>`) and are kept or rolled back on uninstall according to the manifest capability.

## 5. Lifecycle, Integrity & Safe Mode

1. **Discover & Validate:** `ExtensionDiscovery` scans `extensions/` strictly at install/build time (refusing symlink escapes, duplicate IDs, and schema/version mismatches).
2. **Package Integrity:** Distributed archives require a detached Ed25519 signature from a trusted key before extraction; path traversal entries are refused.
3. **Install / Activate / Deactivate / Update / Uninstall:** Administrator-only, step-up authenticated transitions with dependency cycle detection and atomic artifact recompilation. A failed activation keeps the previous build serving.
4. **Safe Mode:** Creating `config/safe_mode.lock` boots the application without loading any extensions for recovery.

## 6. Performance & Cost Gate

Before release or merge, extensions must pass `ExtensionCostGate` (`PERF-008`):

- Stay within the per-request query budget (`maxQueriesPerRequest`), render budget (`maxRenderMs`), and compiled artifact size budget (`maxCompiledBytes`).
- Keep listeners lazy so unrelated requests incur zero instantiation overhead.
- See `tests/Unit/Modules/Extensions/SdkAndSampleExtensionTest.php` for a complete CI verification template.
