# TEMPORARY flake-verification scaffolding, remove before merge.
param([int]$Runs, [string]$BuildDir, [string]$Label)
$ErrorActionPreference = 'Continue'
$app = 'C:\Users\ContainerAdministrator\app'
Set-Location $app
$test = "$app\tests\ext\remote_config\rc_process_tags.phpt"
$ext = "$app\x64\$BuildDir\php_ddtrace.dll"
$logDir = "$app\rc-repeat"
New-Item -ItemType Directory -Force -Path $logDir | Out-Null
$pass = 0; $fail = 0; $termsig = 0; $other = 0; $skip = 0
$start = Get-Date
for ($i = 1; $i -le $Runs; $i++) {
    $out = & C:\php\php.exe -n -d memory_limit=-1 -d output_buffering=0 run-tests.php -q --show-diff -p C:\php\php.exe -d "extension=$ext" $test 2>&1 | Out-String
    if ($out -match 'Tests passed\s*:\s*1') {
        $pass++
    } elseif ($out -match 'Tests skipped\s*:\s*1') {
        $skip++
        if ($skip -eq 1) { Write-Host $out }
    } else {
        $fail++
        if ($out -match 'Termsig=') { $termsig++ } else { $other++ }
        $out | Out-File -Encoding utf8 "$logDir\fail-$i.txt"
        Write-Host "run $i FAILED"
        Write-Host $out
    }
    if ($i % 50 -eq 0) { Write-Host "progress $i/$Runs pass=$pass fail=$fail termsig=$termsig elapsed=$([int]((Get-Date) - $start).TotalSeconds)s" }
}
$dumps = @(Get-ChildItem -Path "$app\dumps" -Filter *.dmp -Recurse -ErrorAction SilentlyContinue).Count
Write-Host "RC_REPEAT_SUMMARY $Label runs=$Runs pass=$pass fail=$fail termsig=$termsig other=$other skip=$skip php_dumps=$dumps"
