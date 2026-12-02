# TEMPORARY flake-verification scaffolding, remove before merge.
param([int]$Runs, [string]$BuildDir, [string]$Label)
$ErrorActionPreference = 'Continue'
$app = 'C:\Users\ContainerAdministrator\app'
Set-Location $app
$test = "$app\tests\ext\remote_config\rc_process_tags.phpt"
$ext = "$app\x64\$BuildDir\php_ddtrace.dll"
$logDir = "$app\rc-repeat"
New-Item -ItemType Directory -Force -Path $logDir | Out-Null

function Show-Memory([string]$tag) {
    $os = Get-CimInstance Win32_OperatingSystem
    $commitUsed = ($os.TotalVirtualMemorySize - $os.FreeVirtualMemory) / 1024
    $commitLimit = $os.TotalVirtualMemorySize / 1024
    Write-Host ("MEM {0} commit_used_mb={1:N0} commit_limit_mb={2:N0}" -f $tag, $commitUsed, $commitLimit)
    Get-Process | Group-Object Name | ForEach-Object {
        $priv = ($_.Group | Measure-Object PrivateMemorySize64 -Sum).Sum / 1MB
        $handles = ($_.Group | Measure-Object HandleCount -Sum).Sum
        [pscustomobject]@{ Name = $_.Name; Count = $_.Count; PrivMB = [int]$priv; Handles = $handles }
    } | Sort-Object PrivMB -Descending | Select-Object -First 8 | ForEach-Object {
        Write-Host ("MEM {0}   {1} count={2} priv_mb={3} handles={4}" -f $tag, $_.Name, $_.Count, $_.PrivMB, $_.Handles)
    }
    return $commitUsed / $commitLimit
}

$pass = 0; $fail = 0; $termsig = 0; $other = 0; $skip = 0; $ran = 0
$start = Get-Date
Show-Memory 'start' | Out-Null
for ($i = 1; $i -le $Runs; $i++) {
    $ran = $i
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
    if ($i % 25 -eq 0) {
        Write-Host "progress $i/$Runs pass=$pass fail=$fail termsig=$termsig elapsed=$([int]((Get-Date) - $start).TotalSeconds)s"
        $ratio = Show-Memory "run$i"
        if ($ratio -gt 0.8) { Write-Host "STOP: commit above 80% of limit"; break }
    }
}
$dumps = @(Get-ChildItem -Path "$app\dumps" -Filter *.dmp -Recurse -ErrorAction SilentlyContinue).Count
Write-Host "RC_REPEAT_SUMMARY $Label runs=$ran pass=$pass fail=$fail termsig=$termsig other=$other skip=$skip php_dumps=$dumps"
Show-Memory 'end' | Out-Null
Get-Process -Name php*, datadog* -ErrorAction SilentlyContinue | ForEach-Object { Write-Host "KILL $($_.Name) $($_.Id)"; Stop-Process -Id $_.Id -Force -ErrorAction SilentlyContinue }
