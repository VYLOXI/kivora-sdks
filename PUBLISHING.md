# Publishing checklist (nothing has been published)

Checked on 2026-12-22 without logging in: every proposed name returned "not found" on its registry.
Names can be taken at any moment, so check again before the first upload.

| Registry | Proposed name | Lookup result | Account / token you create |
| --- | --- | --- | --- |
| PyPI | `kivora` | free | pypi.org account with 2FA, then an API token scoped to the project (`pypi-...`). First upload with a token for the whole account, then replace it with a project token. |
| npm | `kivora` (fallback `@kivora/sdk`) | free | npmjs.com account with 2FA, then an automation or granular access token with publish rights. Scoped names need the `kivora` org (or your user scope). |
| crates.io | `kivora` | free | Sign in with GitHub on crates.io, verify your email, create an API token with the `publish-new` scope. |
| Go modules | `github.com/vyloxi/kivora-sdks/go` | not on the proxy yet | A public GitHub repository at that path (check that you own the `vyloxi` owner, or change the module path), push the `go` folder as the repo root, tag `v0.1.0`. No token needed; pkg.go.dev indexes on first fetch. |
| Packagist | `kivora/laravel` | free | packagist.org account (GitHub login), a public GitHub repo with `laravel/` as the root, submit the repo URL, then add the GitHub webhook for auto updates. |

## Commands (run by you, when ready)

```bash
# Python
cd python && python -m pip install build twine && python -m build && twine upload dist/*
# JavaScript
cd javascript && npm install && npm run build && npm publish --access public
# Rust
cd rust && cargo publish
# Go (after pushing the repo)
git tag go/v0.1.0 && git push origin go/v0.1.0
# Laravel (after pushing the repo)
git tag v0.1.0 && git push origin v0.1.0   # Packagist reads the tag
```

## Before the first release

- The monorepo tests read `../fixtures`. When you split an SDK into its own repository (Go and Laravel must be
  split), copy `fixtures/` into it and change the path in the test helper, or keep the monorepo and use a git subtree.
- Python, Rust and npm publish from a subfolder as is.
- Go has not been compiled in the session that wrote it (no Go toolchain installed): run `gofmt -l .`, `go vet ./...`
  and `go test ./...` first.
- Rust: `cargo clippy` is not installed in the session that wrote it.
