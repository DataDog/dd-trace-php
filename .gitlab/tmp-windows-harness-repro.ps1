# TEMPORARY scaffolding (remove before merge): repeat the run-tests abort
# repros and tally the outcomes.
param([string]$Ext, [int]$Iterations = 10)
$ErrorActionPreference = 'Continue'
$app = 'C:\Users\ContainerAdministrator\app'
$dir = "$app\tests\win-harness-repro"
Set-Location $app

$handle = $null
try {
    Invoke-WebRequest -UseBasicParsing -Uri 'https://live.sysinternals.com/handle64.exe' -OutFile 'C:\handle64.exe'
    $handle = 'C:\handle64.exe'
} catch { Write-Host "handle64 unavailable: $_" }

function Show-Holders($label) {
    Write-Host "---- DIAG ${label}: processes"
    Get-CimInstance Win32_Process | Where-Object { $_.Name -notmatch '^(svchost|conhost|csrss|smss|wininit|services|lsass|System|Idle|CExecSvc|powershell|WmiPrvSE)' } |
        Format-Table -AutoSize -Wrap ProcessId, ParentProcessId, Name, CommandLine | Out-String -Width 400 | Write-Host
    if ($handle) {
        Write-Host "---- DIAG ${label}: handles under $dir"
        & $handle -accepteula -nobanner -u $dir 2>&1 | Out-String -Width 400 | Write-Host
    }
}

function Reset-State {
    Get-Process php -ErrorAction SilentlyContinue | Stop-Process -Force -ErrorAction SilentlyContinue
    Start-Sleep -Seconds 2
    Get-ChildItem $dir -Exclude *.phpt -ErrorAction SilentlyContinue | Remove-Item -Force -ErrorAction SilentlyContinue
}

$tally = @{}
$cases = @(
    @('run-tests.orig.php', 'timeout_retry.phpt'),
    @('run-tests.php', 'timeout_retry.phpt'),
    @('run-tests.orig.php', 'log_collision.phpt'),
    @('run-tests.php', 'log_collision.phpt')
)
for ($i = 1; $i -le $Iterations; $i++) {
    foreach ($c in $cases) {
        Reset-State
        $runner = $c[0]; $test = $c[1]
        $sw = [Diagnostics.Stopwatch]::StartNew()
        $out = & C:\php\php.exe -n -d memory_limit=-1 -d output_buffering=0 $runner -q --show-diff -p C:\php\php.exe -d "extension=$Ext" "$dir\$test" 2>&1 | Out-String
        $sw.Stop()
        if ($out -match 'save_text') { $r = 'abort_save_text' }
        elseif ($out -match 'Cannot create test log') { $r = 'abort_test_log' }
        elseif ($out -match 'Tests failed\s*:\s*1') { $r = 'completed_fail' }
        elseif ($out -match 'Tests passed\s*:\s*1') { $r = 'completed_pass' }
        else { $r = 'other' }
        Write-Host ("RESULT iter={0} runner={1} test={2} result={3} secs={4:N1}" -f $i, $runner, $test, $r, $sw.Elapsed.TotalSeconds)
        if ($r -ne 'completed_fail' -or $i -eq 1) {
            Write-Host $out
            Show-Holders "$runner $test $r"
        }
        $key = "$runner $test $r"
        if ($tally.ContainsKey($key)) { $tally[$key]++ } else { $tally[$key] = 1 }
    }
}
Write-Host "==== TALLY ($Iterations iterations)"
$tally.GetEnumerator() | Sort-Object Name | ForEach-Object { Write-Host ("TALLY {0} = {1}" -f $_.Name, $_.Value) }
exit 0
