#!/usr/bin/env bash
# Run every SDK test suite. A missing toolchain is reported and skipped, never counted as a pass.
# Usage: scripts/test-all.sh [python|javascript|rust|go|laravel ...]
set -u
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
SELECT=("$@")
[ ${#SELECT[@]} -eq 0 ] && SELECT=(python javascript rust go laravel)
PASS=(); FAIL=(); SKIP=()

run() { # name, tool, command...
  local name="$1" tool="$2"; shift 2
  if ! command -v "$tool" >/dev/null 2>&1; then SKIP+=("$name (no $tool)"); echo "== $name: SKIPPED, $tool not found"; return; fi
  echo "== $name"
  if (cd "$ROOT/$name" && "$@"); then PASS+=("$name"); else FAIL+=("$name"); fi
}

for sdk in "${SELECT[@]}"; do
  case "$sdk" in
    python)
      PY=python
      [ -x "$ROOT/python/.venv/Scripts/python.exe" ] && PY="$ROOT/python/.venv/Scripts/python.exe"
      [ -x "$ROOT/python/.venv/bin/python" ] && PY="$ROOT/python/.venv/bin/python"
      run python "$PY" "$PY" -m pytest -q ;;
    javascript)
      [ -d "$ROOT/javascript/node_modules" ] || (cd "$ROOT/javascript" && npm install --no-audit --no-fund >/dev/null 2>&1)
      run javascript npm npm test --silent ;;
    rust) run rust cargo cargo test --quiet ;;
    go) run go go go test ./... ;;
    laravel)
      [ -d "$ROOT/laravel/vendor" ] || (cd "$ROOT/laravel" && composer install --no-interaction --no-progress >/dev/null 2>&1)
      run laravel composer composer test ;;
    *) echo "unknown SDK: $sdk"; FAIL+=("$sdk") ;;
  esac
done

echo
echo "passed : ${PASS[*]:-none}"
echo "failed : ${FAIL[*]:-none}"
echo "skipped: ${SKIP[*]:-none}"
[ ${#FAIL[@]} -eq 0 ]
