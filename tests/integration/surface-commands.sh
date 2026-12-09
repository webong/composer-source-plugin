#!/usr/bin/env bash
# Real Composer run of the selection commands: source:surfaces, source:project
# and the source:workspaces diagnostics. Runs on the host like
# surface-discovery.sh; needs php, composer and git.
set -uo pipefail
ROOT=$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)
# KEEP_LAB=/some/dir keeps the fixture around for manual exploration.
if [ -n "${KEEP_LAB:-}" ]; then LAB="$KEEP_LAB"; mkdir -p "$LAB"; else LAB=$(mktemp -d); trap 'rm -rf "$LAB"' EXIT; fi
export COMPOSER_HOME="$LAB/home" COMPOSER_CACHE_DIR="$LAB/cache" COMPOSER_NO_INTERACTION=1 COMPOSER_ROOT_VERSION=1.0.0
MODULE="$LAB/module"
CONSUMER="$LAB/consumer"
PACKAGE="$CONSUMER/vendor/acme/monolith"
PASS=0
FAIL=0

pass() { echo "  PASS  $1"; PASS=$((PASS+1)); }
fail() { echo "  FAIL  $1"; FAIL=$((FAIL+1)); }
check()       { if eval "$1"; then pass "$2"; else fail "$2"; fi; }
contains()    { grep -qF -- "$2" "$1" && pass "$3" || { fail "$3 ('$2' not in output)"; sed 's/^/        /' "$1"; }; }
run()         { ( cd "$CONSUMER" && COLUMNS=200 composer "$@" 2>&1 ); }
selection()   { php -r '$j=json_decode(file_get_contents($argv[1]),true); echo json_encode($j["extra"]["source-plugin"]["projections"]["acme/monolith"]["surfaces"] ?? null);' "$CONSUMER/composer.json"; }

mkdir -p "$MODULE/src/Core" "$MODULE/src/JavaScript" "$MODULE/src/Lua" "$CONSUMER/packages/util"
cat > "$MODULE/composer.json" <<'JSON'
{
  "name": "acme/monolith", "version": "1.0.0", "type": "library",
  "extra": {"source-plugin": {"surfaces": {
    "core": ["src/Core", "LICENSE"],
    "javascript": {"extends": "core", "include": ["src/JavaScript"]},
    "lua": {"include": ["src/Lua"]}
  }}}
}
JSON
echo MIT > "$MODULE/LICENSE"
echo '<?php' > "$MODULE/src/Core/Thing.php"
echo '<?php' > "$MODULE/src/JavaScript/Widget.php"
echo '<?php' > "$MODULE/src/Lua/Runtime.php"
printf '%s\n' '{"name":"acme/util","version":"1.0.0"}' > "$CONSUMER/packages/util/composer.json"
php -r 'echo json_encode([
  "name" => "acme/consumer",
  "require" => ["webong/composer-source-plugin" => "@dev", "acme/monolith" => "1.0.0"],
  "repositories" => [
    ["type" => "path", "url" => $argv[1], "options" => ["symlink" => true]],
    ["type" => "path", "url" => $argv[2], "options" => ["symlink" => false]],
    ["packagist.org" => false],
  ],
  "extra" => ["source-plugin" => ["workspaces" => ["packages/*", "plugins/*"]]],
  "config" => ["allow-plugins" => ["webong/composer-source-plugin" => true]],
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);' "$ROOT" "$MODULE" > "$CONSUMER/composer.json"

echo '### bootstrap'
run update -q >/dev/null || { echo 'bootstrap failed'; exit 1; }

echo '== source:surfaces lists what is on offer =='
run source:surfaces > "$LAB/out" ; code=$?
contains "$LAB/out" 'acme/monolith' 'overview lists the package'
contains "$LAB/out" 'core, javascript, lua' 'overview lists surface names'
contains "$LAB/out" 'full package' 'unprojected package reports full'
check "[ $code -eq 0 ]" 'overview exits 0 with nothing pending'
run source:surfaces acme/monolith > "$LAB/out"
contains "$LAB/out" '[ ] javascript  LICENSE, src/Core, src/JavaScript' 'detail resolves inherited patterns'
# stdout only. Composer 2.3 on PHP 8.4 prints a "Deprecated:" notice about its
# own code to stdout before it boots, so parse from the first line opening "{".
( cd "$CONSUMER" && composer source:surfaces acme/monolith --json 2>/dev/null ) > "$LAB/json"
check "php -r 'preg_match(\"/^\\{.*\\z/ms\", file_get_contents(\$argv[1]), \$m); \$j=json_decode(\$m[0] ?? \"\", true); exit(\$j[\"packages\"][0][\"status\"]===\"full\" && count(\$j[\"packages\"][0][\"surfaces\"])===3 ? 0 : 1);' '$LAB/json'" 'json reports status and surfaces'

echo '== source:project validates names =='
run source:project acme/monolith javscript > "$LAB/out"; code=$?
check "[ $code -ne 0 ]" 'unknown surface fails'
contains "$LAB/out" 'Did you mean [javascript]?' 'typo gets a suggestion'
check "[ \"\$(selection)\" = null ]" 'failed selection leaves composer.json untouched'
run source:project acme/monolith core --dry-run > "$LAB/out"
contains "$LAB/out" 'Would change acme/monolith: [full package] -> [core]' 'dry run describes change'
check "[ \"\$(selection)\" = null ]" 'dry run writes nothing'

echo '== select, then apply with the printed command =='
run source:project acme/monolith core,javascript > "$LAB/out"
contains "$LAB/out" 'Next: composer update --lock' 'narrowing from full only needs update --lock'
check "[ \"\$(selection)\" = '[\"core\",\"javascript\"]' ]" 'selection written to composer.json'
run source:surfaces acme/monolith > "$LAB/out"; code=$?
contains "$LAB/out" 'pending' 'unapplied selection reports pending'
check "[ $code -ne 0 ]" 'pending selection exits non-zero for CI'
run update --lock -q >/dev/null
check "[ ! -f '$PACKAGE/src/Lua/Runtime.php' ] && [ -f '$PACKAGE/src/JavaScript/Widget.php' ]" 'update --lock projects the package'
run source:surfaces acme/monolith > "$LAB/out"; code=$?
contains "$LAB/out" 'projected' 'applied selection reports projected'
contains "$LAB/out" '[ ] lua' 'lua shown unselected'
contains "$LAB/out" 'adding needs a reinstall' 'widening hint shown'
check "[ $code -eq 0 ]" 'projected selection exits 0'
run install -q > "$LAB/out" 2>&1; code=$?
check "[ $code -eq 0 ]" 'locked install accepts the recorded state'

echo '== narrow =='
run source:project acme/monolith --remove javascript > "$LAB/out"
contains "$LAB/out" '[core, javascript] -> [core]' 'remove narrows'
contains "$LAB/out" 'Next: composer update --lock' 'narrowing needs no reinstall'
run update --lock -q >/dev/null
check "[ ! -f '$PACKAGE/src/JavaScript/Widget.php' ] && [ -f '$PACKAGE/src/Core/Thing.php' ]" 'narrowed tree'

echo '== widen past pruned files =='
run source:project acme/monolith --add lua > "$LAB/out"
contains "$LAB/out" 'Next: composer reinstall acme/monolith then composer update --lock' 'widening prints reinstall'
run reinstall acme/monolith -q >/dev/null && run update --lock -q >/dev/null
check "[ -f '$PACKAGE/src/Lua/Runtime.php' ] && [ ! -f '$PACKAGE/src/JavaScript/Widget.php' ]" 'printed commands widen'
run source:surfaces acme/monolith > "$LAB/out"; code=$?
check "[ $code -eq 0 ]" 'widened selection is settled'
run install -q > "$LAB/out" 2>&1; code=$?
check "[ $code -eq 0 ]" 'locked install accepts widened state'

echo '== already selected is a no-op =='
run source:project acme/monolith lua core > "$LAB/out"
contains "$LAB/out" 'is already projected to [core, lua]' 'same selection reports no-op'

echo '== empty selection and conflicts =='
run source:project acme/monolith --remove core --remove lua > "$LAB/out"; code=$?
check "[ $code -ne 0 ]" 'removing everything fails'
contains "$LAB/out" 'Use --clear' 'points at --clear'

echo '== clear =='
run source:project acme/monolith --clear > "$LAB/out"
contains "$LAB/out" 'Next: composer reinstall acme/monolith then composer update --lock' 'clear prints reinstall'
check "php -r '\$l=json_decode(file_get_contents(\$argv[1]),true); exit(isset(\$l[\"projections\"][\"acme/monolith\"]) ? 1 : 0);' '$CONSUMER/composer-source.lock'" 'clear drops committed state'
check "php -r '\$j=json_decode(file_get_contents(\$argv[1]),true); exit(isset(\$j[\"extra\"][\"source-plugin\"][\"projections\"]) ? 1 : 0);' '$CONSUMER/composer.json'" 'clear removes empty projections key'
run reinstall acme/monolith -q >/dev/null && run update --lock -q >/dev/null
check "[ -f '$PACKAGE/src/JavaScript/Widget.php' ] && [ ! -d '$PACKAGE/.source-plugin' ]" 'full package restored'
run source:surfaces > "$LAB/out"; code=$?
check "[ $code -eq 0 ]" 'nothing pending after clear'

echo '== workspace diagnostics =='
run source:workspaces > "$LAB/out"
contains "$LAB/out" 'Workspace pattern [plugins/*] matched no package' 'unmatched glob warned'
contains "$LAB/out" 'Workspace [acme/util] is linked but neither the root' 'unrequired workspace warned'
run source:project acme/util core > "$LAB/out"; code=$?
check "[ $code -ne 0 ]" 'projecting a workspace fails'
contains "$LAB/out" 'cannot be both projected and loadable' 'workspace conflict explained'

echo
echo "surface commands: $PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
