#!/usr/bin/env bash
# Copies laravel/ plus the shared fixtures into the standalone VYLOXI/kivora-laravel
# repo that Packagist reads (Packagist needs composer.json at the repo root).
# Usage: scripts/sync-laravel.sh [tag]    e.g. scripts/sync-laravel.sh v0.1.0
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

git clone -q https://github.com/VYLOXI/kivora-laravel.git "$work/repo" 2>/dev/null || {
  mkdir -p "$work/repo" && git -C "$work/repo" init -q -b main
  git -C "$work/repo" remote add origin https://github.com/VYLOXI/kivora-laravel.git
}
cd "$work/repo"
git config core.autocrlf false
find . -mindepth 1 -maxdepth 1 ! -name .git -exec rm -rf {} +
(cd "$root" && git ls-files -z laravel fixtures) | while IFS= read -r -d '' f; do
  dest="${f#laravel/}"
  mkdir -p "$(dirname "$dest")"
  cp "$root/$f" "$dest"
done
git add -A
if git diff --cached --quiet; then
  echo "kivora-laravel already up to date"
else
  git commit -qm "Sync from kivora-sdks $(git -C "$root" rev-parse --short HEAD)"
  git push -q origin HEAD:main
fi
if [ "${1:-}" != "" ]; then
  git tag "$1" && git push -q origin "$1"
fi
echo "kivora-laravel synced"
