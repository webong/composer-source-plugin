# Changelog

## Unreleased

- Add `composer source:surfaces [package] [--json]`: lists the surfaces installed packages declare, resolved patterns, the selection, and whether each projection is applied, pending or stale. Exits non-zero for unapplied selections.
- Add `composer source:project <package> [surfaces...]` with `--add`, `--remove`, `--clear`, `--dry-run` and an interactive picker. It validates names (with suggestions) and feature conflicts before editing `composer.json`, and prints the exact `composer update --lock` / `composer reinstall` step. `--clear` also removes the package's committed projection state.
- `composer source:workspaces` now warns about glob patterns that match nothing, linked workspaces nothing requires, and workspaces routed to the published package by an `outline` loader. JSON output gains a `warnings` list.

## 0.5.1 — 2026-11-16

- Fix committed workspace discovery when nested Composer manifests create their parent directories first.
- Support publishing Composer-plugin workspace packages without losing plugin metadata or binaries.
- Add opt-in short publication refs and a metadata filename alias for existing publisher migrations.
- Retain exact stable index records, historical source/dist identities, and legacy index URLs; reject ambiguous versions, conflicting aliases and immutable-reference changes.

## 0.5.0 — 2026-11-16

- Discover directory-owned surface groups through nested Composer manifest globs. Add surface inheritance, naming overrides, include-list shorthand and scoped exclusions while preserving existing include-only lock digests.
- Retain surface descriptors across pruning so fresh and repeated locked installations can reconstruct definitions and reject changed selections safely.
- Add `composer source:publish` to split committed workspace packages into package-root branches and version tags in the same repository, and generate `composer-packages.json`.
- Support writing the package index on the normal branch with `--no-metadata-branch --out-dir=DIR`.
- Add `composer source:catalog vendor/catalog:constraint` to register an index advertised through ordinary package metadata, including Packagist. Subsequent package installation uses standard Composer repositories and requirements.
- Add real Composer fixtures for publication, catalog registration, surface discovery, inheritance, exclusions and lock replay; run them in CI.

Packagist discovery applies to the catalog package. Nested packages still come from the advertised Composer index; this release does not change Packagist server-side discovery or merge nested surface requirements.
