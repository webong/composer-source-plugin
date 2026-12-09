# Projections

A **surface** is a named group of files declared by a package author. A
**projection** is a consumer's selection of surfaces from one normally installed
package. Composer downloads the complete archive; the plugin then deletes every
file that is not in the selected surfaces.

Use a projection when one package ships several optional modules and an
application needs only some of them. It is not a metapackage and not a new
package: it is a pruned installation of the same package at the same version.

```text
acme/monolith 1.4.0
├── core          selected
├── javascript    selected
├── lua           removed
└── every other   removed
```

Packagist does not serve partial archives, so projection does **not** reduce
network transfer. It reduces the installed tree and the files exposed to the
application.

## Directory-owned surfaces (since 0.5.0)

Discover groups through manifest globs instead of listing their runtime files:

```json
{
  "extra": {
    "source-plugin": {
      "surfaces": ["src/composer.json", "ext/*/composer.json"]
    }
  }
}
```

`src/composer.json` identifies the core directory:

```json
{"extra": {"source-plugin": {"surface": {"name": "core"}}}}
```

`ext/Laravel/composer.json` can inherit it and exclude development files:

```json
{
  "extra": {
    "source-plugin": {
      "surface": {"extends": "core", "exclude": ["tests"]}
    }
  }
}
```

The surface defaults to the directory name in lowercase with camel-case word breaks (`Laravel` becomes `laravel`, `OpenWorkflow` becomes `open-workflow`). `"surface": true` is the shortest marker. An object can override `name`, declare `extends` as one name or a list, and optionally specify `include`/`exclude` patterns. Unmarked nested Composer manifests are ignored. The matching manifest itself must be a regular file; linked descriptors and unsafe package links are rejected.

By default the complete owning directory is included recursively, so resources, config and the local manifest travel with its code. Optional `include` **replaces** that default with selected paths relative to the owning directory. `exclude` subtracts paths from that directory. Neither permits escaping with `../`. Use inheritance to combine groups rather than reaching into sibling directories. Broad owning directories also include any nested groups beneath them; prefer disjoint roots or narrow an explicit include list when that is unwanted. Shared CLI/providers/resources outside a group's directory still need their own grouping or an explicit file-based definition; discovery does not infer runtime dependency closures.

Inheritance resolves before projection; parent includes and exclusions are inherited, with duplicates removed and patterns sorted. A parent's exclusions continue to apply in a derived surface. Exclusions apply within each selected surface, not as a global veto: a different selected surface can explicitly retain the same file. Unknown parents, cycles, duplicate names and inheritance beyond 128 levels fail before pruning. Globs use the include-pattern syntax below. Missing literal manifests are errors; unmatched wildcard patterns are ignored provided another marked group is discovered. The root `composer.json` cannot itself be a discovered surface.

All discovered surface descriptors are retained as metadata, including unselected groups' descriptors, so a later locked install can reconstruct the full definition set and diagnose widening. Excluded runtime code remains pruned. Expanded definitions and exclusions participate in lock validation; existing include-only definitions retain their original digests. Changes require the normal intentional update/reinstall workflow, not silent lock mutation.

These are **grouping manifests**, not automatically merged packages. Nested `require`, `autoload`, `bin`, `scripts`, `repositories`, Laravel discovery metadata and config are not merged or executed. The root package still owns the Composer contract; consumers install integration dependencies normally. Independent packages use the separate [workspace publisher](publication.md). Keep the descriptors in release archives and use plugin 0.5.0 or newer; release 0.4 does not understand this new format. A package author adding the plugin to `require-dev` does not upgrade a consumer's runtime plugin.

The root `surfaces` value supports either this list of manifest patterns or the compatible named map below. Consumer `projections` syntax is unchanged.

## Author configuration

Surfaces are declared in the package's own root `composer.json`, under
`extra.source-plugin.surfaces`:

```json
{
    "name": "acme/monolith",
    "extra": {
        "source-plugin": {
            "surfaces": {
                "core": {
                    "include": ["composer.json", "LICENSE", "src/Core/**"]
                },
                "javascript": {
                    "include": ["src/JavaScript/**", "resources/javascript/**"]
                },
                "lua": {
                    "include": ["src/Lua/**", "resources/lua/**"]
                }
            }
        }
    }
}
```

An explicit surface must resolve to at least one include path, directly or through inheritance. Surface names may contain
letters, digits, dots, dashes, and underscores, and must start with a letter or
digit.

Named maps also accept list shorthand and inheritance:

```json
{
  "core": ["src", "bin/workflow", "LICENSE"],
  "laravel": {"extends": "core", "include": ["ext/Laravel"], "exclude": ["ext/Laravel/tests"]}
}
```

Unlike discovered manifests, named-map paths are relative to the package root. The existing `{ "include": [...] }` form stays supported. `composer.json` is always retained automatically.

## Include patterns

Paths are package-relative. Supported tokens:

| Token | Matches |
| --- | --- |
| `*` | Any run of characters within one path segment. |
| `**` | Any run of characters across segments. |
| `?` | One non-separator character. |
| `[a-z]` | A character class; `[!a-z]` / `[^a-z]` negate. |

A pattern that names a directory retains that directory's whole subtree, so
`src/Core` and `src/Core/**` select the same files. `src/Core/*.php` only
matches PHP files directly in `src/Core`; use the directory pattern when
nested files must survive.

Rejected paths:

- absolute paths (`/...`, `C:...`);
- `..` traversal;
- backslashes;
- colons;
- empty paths;
- unterminated or malformed character classes.

The complete allowlist is resolved before anything on disk is changed.

## Consumer configuration

```json
{
    "require": {
        "webong/composer-source-plugin": "^0.5",
        "acme/monolith": "^1.0"
    },
    "extra": {
        "source-plugin": {
            "projections": {
                "acme/monolith": {
                    "surfaces": ["core", "javascript"]
                }
            }
        }
    }
}
```

The resulting tree:

```text
vendor/acme/monolith/composer.json
vendor/acme/monolith/LICENSE
vendor/acme/monolith/src/Core/**
vendor/acme/monolith/src/JavaScript/**
vendor/acme/monolith/resources/javascript/**
```

The Lua files and every other unselected path are removed. Selected surface
names are sorted, so declaration order does not matter. An unknown surface is
an error, not a no-op.

## Choosing surfaces from the command line (since 0.6.0)

You do not have to read the author's manifest or edit `projections` by hand.

```sh
composer source:surfaces                    # every package that offers surfaces
composer source:surfaces acme/monolith      # one package in detail
```

```text
acme/monolith 1.4.0  projected
  [x] core        LICENSE, composer.json, src/Core/**
  [x] javascript  resources/javascript/**, src/JavaScript/**
  [ ] lua         resources/lua/**, src/Lua/**  (adding needs a reinstall)
```

Patterns are shown after inheritance is resolved; `!pattern` marks an
exclusion. Each package reports one status:

| Status | Meaning |
| --- | --- |
| `full package` | Not projected; nothing pruned. |
| `projected` | Installed tree and `composer-source.lock` match the selection. |
| `pending` | The selection changed but has not been applied or recorded yet. |
| `pruned, not configured` | The projection was removed; the tree is still pruned. |
| `not installed` | Configured, but the package is not installed. |
| `cannot project` | The package is a workspace, loader or mirror. |

The command exits non-zero when any projection is pending, not installed or
stale, so CI can catch a selection that was edited but never applied. `--json`
gives the same data, including a `needs_reinstall` flag per surface and the
`next` commands.

`source:project` edits the selection and prints what to run next:

```sh
composer source:project acme/monolith core javascript    # set the selection
composer source:project acme/monolith --add lua           # widen
composer source:project acme/monolith --remove javascript # narrow
composer source:project acme/monolith --clear             # back to the full package
composer source:project acme/monolith                     # pick interactively
composer source:project acme/monolith core --dry-run      # show, do not write
```

```text
Changing acme/monolith: [core, javascript] -> [core, javascript, lua]
Updated composer.json.
Next: composer reinstall acme/monolith then composer update --lock
```

Names are checked against the installed package before anything is written,
with a suggestion for typos. The resulting configuration is validated like
plugin activation would (no mirror, loader or workspace conflicts), and a
selection cannot become empty; use `--clear` instead. `--clear` also drops the
package's entry from `composer-source.lock`. Lists may be comma-separated
(`core,javascript`).

The command never installs or reinstalls anything. The `Next:` line is exact:

- `composer update --lock` applies a narrowing or a first selection and records
  state without upgrading any package (it also refreshes the lock hash, which
  covers `extra`);
- `composer reinstall <pkg>` comes first when files the new selection needs
  were already pruned, or when clearing a projection.

## Mandatory files

The plugin always retains:

- the installed package's root `composer.json`;
- its own marker at `.source-plugin/projection.json`;
- a root `.git` directory, when Composer installed from source.

`LICENSE`, `NOTICE`, and `README` are **not** implicit. Put them in a base or
core surface if they must survive:

```json
{
    "core": {
        "include": ["composer.json", "LICENSE", "README.md", "src/Core/**"]
    }
}
```

`composer.json` is mandatory because Composer and this plugin both read package
metadata after projection. It is also why a projection cannot hide a package's
declared dependencies.

## Lifecycle

```text
composer install/update
    └── post-package-install / post-package-update
            project the package immediately
    └── pre-autoload-dump
            reconcile packages that were not reinstalled
    └── post-autoload-dump
            generate aliases from the retained files
    └── post-install-cmd / post-update-cmd
            finalize projections when no autoload dump happened
```

Projection runs after the archive is extracted and before the autoloader is
dumped. No nested Composer command is executed.

| Command | Projection behaviour |
| --- | --- |
| `composer update` | Projects and may advance `composer-source.lock`. |
| `composer install` | Projects only when the committed state matches; does not write state. |
| `composer reinstall <pkg>` | Restores the archive, projects, and may advance state. |
| `composer dump-autoload` | Verifies committed state and repairs a projected tree for that selection; cannot restore deleted files or apply an uncommitted selection change. |
| `composer update --no-install` | Resolves only; no package is installed and no state is written. |
| `composer update --dry-run` | Composer dispatches no package or script events; nothing changes. |
| `--no-plugins` | Normal install; the full package remains and no projection happens. |
| first run that installs the plugin | The plugin is not active yet; the full package is installed. |

The bootstrap is therefore:

```sh
composer update   # installs the plugin and the full packages
composer update   # applies and records projections
```

A lock-based clone follows the same rule:

```sh
composer install  # installs the plugin and full packages
composer install  # applies the committed projection state
```

`prefer-dist` is recommended. Source installs can be projected, but the
resulting git checkout has deleted tracked files. Composer may then refuse a
later source update until `composer reinstall`; the plugin prints a warning.

## State in `composer-source.lock`

Projection state lives in `composer-source.lock` beside `composer.json`. It
shares the file with mirror baselines, and each feature preserves the other's
entries. Commit it.

Each projection entry records:

| Field | Meaning |
| --- | --- |
| key | Installed package name. |
| `format` | Projection state format version (`1`). |
| `reference` | Installed source or dist reference; a dist checksum when neither exists. |
| `version` | Pretty installed version. |
| `surfaces` | Selected surface names, sorted. |
| `patterns` | Complete normalized include list, including `composer.json`. |
| `patterns_digest` | SHA-256 of the newline-joined pattern list. |
| `definition_digest` | SHA-256 of **all** expanded surface definitions, including exclusions and retained descriptor paths when used. |

No absolute paths are stored. On `composer install` and `composer dump-autoload`
these values must match the committed entry exactly. A missing entry or a
different value is an actionable error instead of silent drift.

Because `definition_digest` covers every declared surface, adding or editing an
unselected surface in a new package version also invalidates the committed
state. That is intentional: the allowlist is only trustworthy if the
definitions behind it are the ones that were reviewed.

## Narrowing, widening, and reinstalling

Narrowing is safe and needs no download:

```text
["core", "javascript"]  ->  ["core"]
```

Widening cannot invent files that a previous projection deleted. If a newly
selected surface needs a file recorded as removed, the plugin fails before
changing anything:

```text
Cannot widen projection of [acme/monolith]: 12 previously removed file(s) are
needed by the newly selected surface(s) [lua], including [src/Lua/Runtime.php].
Reinstall the package to restore the full archive: composer reinstall acme/monolith
```

A fresh install clears the previous removal history, because Composer has just
extracted the complete archive. A compatible `composer update` or
`composer reinstall` can therefore widen successfully. A failed widening leaves
the previous state and tree untouched.

## Path and filesystem safety

Before anything is deleted, the plugin:

1. parses every surface declaration;
2. validates every selected name;
3. resolves the complete keep/remove plan;
4. enumerates package files without following symlinks out of the root.

Safety rules:

- paths must stay package-relative; traversal, absolute paths, backslashes,
  colons, and malformed globs are rejected;
- a symlink that resolves outside the package root aborts the projection;
- symlinked directories are never traversed (the link itself may be kept or
  removed);
- a symlinked package installation, such as a `path` repository with
  `"symlink": true`, is rejected:

  ```text
  Cannot project [...]: the installed package path is a symlink. Use a copied
  installation rather than a symlinked path repository.
  ```

- the projected tree is built in a sibling staging directory, retained files
  are copied with their permissions, and the completed tree is swapped into
  place atomically;
- a failure before the swap leaves the original package intact; the old tree is
  removed only after a successful swap;
- Composer's download cache and upstream checkouts are never modified.

## Autoload and dependency limitations

Package metadata is resolved before projection. The root autoload contract has
to remain valid after optional files disappear:

- PSR-4/PSR-0 mappings may point at selected or absent directories;
- unconditional `autoload.files` entries must belong to retained/core files;
- optional bootstrap files should be routed through one retained dispatcher
  that conditionally discovers the selected modules.

The plugin drops in-memory `files`, `classmap`, and `exclude-from-classmap`
entries whose target no longer exists, so Composer does not try to require a
deleted file. It does not add module autoloading or solve dependencies.

A projection never merges a nested `composer.json` and never invents
dependencies after the solver has run. Optional third-party packages must be
normal requirements, suggestions, or a future explicitly designed mechanism.
The containing package must declare its Composer dependencies and autoload
contract normally.

## Conflicts and exclusions

A projection references a concrete installed package and must select at least
one declared surface. The plugin package itself cannot be projected because it
must remain fully installed to run.

A package cannot simultaneously be projected and:

- **mirrored** — a mirror syncs the full package into a working copy;
- **a loader** — a loader chooses a candidate before resolution;
- **a workspace** — a workspace is an implicit inline loader.

Both combinations are rejected at activation. Namespace aliases are allowed and
are generated after projection, so only retained classes are aliased or
rebased.

## Example: optional gateway modules

```json
{
    "name": "acme/gateway",
    "autoload": {
        "psr-4": { "Acme\\Gateway\\": "src/" }
    },
    "extra": {
        "source-plugin": {
            "surfaces": {
                "core": { "include": ["composer.json", "LICENSE", "src/Core/**"] },
                "reverb": { "include": ["src/Reverb/**", "config/reverb.php"] },
                "mercure": { "include": ["src/Mercure/**", "config/mercure.php"] },
                "shell": { "include": ["src/Shell/**", "bin/**"] }
            }
        }
    }
}
```

```json
{
    "extra": {
        "source-plugin": {
            "projections": {
                "acme/gateway": {
                    "surfaces": ["core", "reverb", "mercure"]
                }
            }
        }
    }
}
```

The package keeps one root `autoload` contract and routes optional bootstraps
through retained code. The plugin has no gateway-specific behavior.

## Limits

- **Full download, pruned install.** Network transfer is unchanged.
- **One package at a time.** Each projection references one installed package.
- **No dependency invention.** The solver has already run.
- **No restoration from the projected tree.** Widening needs a reinstall or a
  fresh update.
- **Not a package split.** The projected package keeps its original name and
  version.
