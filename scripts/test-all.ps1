# Windows wrapper: runs scripts/test-all.sh with Git Bash.
$bash = (Get-Command bash -ErrorAction SilentlyContinue).Source
if (-not $bash) { Write-Error "Git Bash (bash) is required"; exit 1 }
& $bash "$PSScriptRoot/test-all.sh" @args
exit $LASTEXITCODE
