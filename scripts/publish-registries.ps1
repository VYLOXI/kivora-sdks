# Publishes the Python, JavaScript and Rust SDKs. Every secret is typed at a prompt, never stored in a file here.
# Usage: powershell -ExecutionPolicy Bypass -File scripts\publish-registries.ps1 [-Only python,npm,rust]
param([string[]]$Only = @('python', 'npm', 'rust'))
$ErrorActionPreference = 'Stop'
$root = Split-Path $PSScriptRoot -Parent

if ($Only -contains 'python') {
    Write-Host "`n== PyPI: when asked, username is __token__ and the password is your pypi- token ==" -ForegroundColor Cyan
    Push-Location "$root\python"
    python -m pip install -q build twine
    if (Test-Path dist) { Remove-Item -Recurse -Force dist }
    python -m build
    python -m twine upload dist/*
    Pop-Location
}

if ($Only -contains 'npm') {
    Write-Host "`n== npm: sign in in the browser, then type your 2FA code if asked ==" -ForegroundColor Cyan
    Push-Location "$root\javascript"
    npm whoami 2>$null
    if ($LASTEXITCODE -ne 0) { npm login }
    npm ci
    npm run build
    npm publish --access public
    Pop-Location
}

if ($Only -contains 'rust') {
    Write-Host "`n== crates.io: paste your API token when cargo asks ==" -ForegroundColor Cyan
    Push-Location "$root\rust"
    cargo login
    cargo publish
    Pop-Location
}

Write-Host "`nDone." -ForegroundColor Green
