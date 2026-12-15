# to run manually: docker run --rm -ti -v $pwd\..\..:c:\app -w c:\app chocolatey/choco:latest-windows powershell.exe .\dockerfiles\verify_packages\verify_windows.ps1

$ErrorActionPreference = 'Stop'

if (-not $env:ChocolateyInstall) { $env:ChocolateyInstall = 'C:\ProgramData\chocolatey' }
Import-Module $env:ChocolateyInstall\helpers\chocolateyProfile.psm1

# Chocolatey may already be installed without its bin directory on PATH.
$env:Path = "$env:ChocolateyInstall\bin;$env:Path"

# The Chocolatey feed answers 503/504 for minutes at a time, and choco exits 0
# after a feed error ("installed 0/0 packages"). Retry an install only when its
# output shows a 5xx or a connection error, then exit 75 (retried by GitLab) if
# it never succeeds. Any other failure fails the job right away.
$feedError = '\b5\d\d \(|timed out|Unable to connect|remote name could not be resolved|connection was (closed|forcibly closed)'
function Install-ChocoPackage($package, [scriptblock]$installed) {
    $delays = @(30, 60)
    for ($attempt = 1; $attempt -le 3; $attempt++) {
        choco install -y $package 2>&1 | Tee-Object -Variable chocoOutput
        $chocoExit = $LASTEXITCODE
        refreshenv
        if (& $installed) { return }
        if (-not (($chocoOutput | Out-String) -match $feedError)) {
            Write-Host "choco install $package failed (exit $chocoExit) without a feed or network error; not retrying"
            if ($chocoExit -ne 0) { exit $chocoExit } else { exit 1 }
        }
        if ($attempt -eq 3) {
            Write-Host "Infrastructure failure: $package is not installed after 3 attempts (feed failure?); exiting 75 so GitLab auto-retries"
            exit 75
        }
        $delay = $delays[$attempt - 1]
        Write-Host "choco install $package failed (attempt $attempt/3, exit $chocoExit), retrying in $delay s"
        Start-Sleep -Seconds $delay
    }
}

Install-ChocoPackage php { Get-Command php -ErrorAction SilentlyContinue }
# datadog-setup.php finds 7z on PATH or in Program Files\7-Zip
Install-ChocoPackage 7zip { (Get-Command 7z -ErrorAction SilentlyContinue) -or (Test-Path "$env:ProgramFiles\7-Zip\7z.exe") }

php build/packages/datadog-setup.php --php-bin=all --file=$(ls build/packages/dd-library-php-*-x86_64-windows.tar.gz)
if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }

# Check the installed integration, keeping its span until the assertion.
echo "<?php shell_exec('echo 1'); if (dd_trace_serialize_closed_spans()['chunks'][0]['spans'][0]['attributes']['cmd.shell'] !== 'echo 1') { echo 'No ExecIntegration present?'; exit(1); } echo 'SUCCESS';" | php "-ddatadog.trace.cli_enabled=1" "-ddatadog.trace.generate_root_span=0" "-ddatadog.trace.auto_flush_enabled=0"
exit $LASTEXITCODE
