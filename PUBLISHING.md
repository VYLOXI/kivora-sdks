# Releasing the Kivora SDKs

## Release status of 0.1.0

| SDK | Where | Status |
| --- | --- | --- |
| Go | `github.com/vyloxi/kivora-sdks/go`, tag `go/v0.1.0` | Released and on proxy.golang.org. `gofmt`, `go vet` and 15 tests pass on Go 1.23. |
| Laravel | [VYLOXI/kivora-laravel](https://github.com/VYLOXI/kivora-laravel), tag `v0.1.0` | Tagged. Waiting for the Packagist submission (needs a Packagist login). |
| Python | PyPI `kivora` | Built and checked (`twine check` passes). Waiting for a PyPI account and token. |
| JavaScript | npm `kivora` | Built (`npm pack` OK). Waiting for an npm account. |
| Rust | crates.io `kivora` | Packaged (`cargo package` OK). Waiting for a crates.io token. |

Names were checked on 2026-12-22 without logging in and were all free. Check again before the first upload.

## Accounts and tokens

Only the owner can create these: each needs a password, an email code or a 2FA code.

| Registry | Account | Token |
| --- | --- | --- |
| PyPI | pypi.org account, email verified, 2FA on | Account settings, API tokens, scope "Entire account" for the first upload. Afterwards replace it with a token scoped to `kivora`, or set up Trusted Publishing for this repo. |
| npm | npmjs.com account, email verified, 2FA on | None for a manual publish (`npm login` opens the browser, `npm publish` asks for the 2FA code). |
| crates.io | Log in with GitHub, verify the email in Account Settings | API token with the `publish-new` and `publish-update` scopes. |
| Packagist | Log in with GitHub | None. Submit `https://github.com/VYLOXI/kivora-laravel`, then enable the GitHub hook so new tags show up. |
| Go | None | None. Public repo plus a `go/vX.Y.Z` tag. |

## Commands

Easiest: `powershell -ExecutionPolicy Bypass -File scripts\publish-registries.ps1` runs the three uploads below and
asks for each secret at a prompt. Or run them by hand from the repo root:

```bash
# Python
cd python && python -m build && python -m twine upload dist/*      # user: __token__, password: the pypi- token
# JavaScript
cd javascript && npm login && npm run build && npm publish --access public
# Rust
cd rust && cargo login && cargo publish                              # cargo login reads the token from the prompt
# Laravel: copy laravel/ and fixtures/ into VYLOXI/kivora-laravel and tag it
scripts/sync-laravel.sh v0.1.1
# Go
git tag go/v0.1.1 && git push origin go/v0.1.1
```

## Next release

1. Bump the version in `python/pyproject.toml`, `python/src/kivora/__init__.py`, `javascript/package.json`,
   `javascript/src/client.ts` (`VERSION`), `rust/Cargo.toml` and `go/client.go` (`Version`), and add a CHANGELOG entry in each SDK.
2. Run `scripts/test-all.sh`.
3. Tag the monorepo `vX.Y.Z`, tag Go `go/vX.Y.Z`, run `scripts/sync-laravel.sh vX.Y.Z`, then publish the three
   registries with the commands above.

## Notes

- The Laravel mirror is generated: change `laravel/` here, never the mirror.
- Rust: `cargo clippy` has not been run (not installed on the release machine).
- Deno and Bun have not been tested; the JavaScript SDK only uses `fetch`.
