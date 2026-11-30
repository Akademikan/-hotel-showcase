param([switch]$SkipBuild, [switch]$SkipLoad, [switch]$Long)
$ErrorActionPreference = 'Stop'
Set-Location (Split-Path -Parent $PSScriptRoot)

function Invoke-Docker {
    & docker @args
    if ($LASTEXITCODE -ne 0) {
        throw "Docker command failed: $args"
    }
}

$mount = $PSScriptRoot + ':/app/tests:ro'
$network = 'hotels-test-net'
$api = 'hotels-test-api'
$supplier = 'hotels-test-supplier'
$networkCreated = $false
$apiCreated = $false
$supplierCreated = $false

try {
    if (-not $SkipBuild) { Invoke-Docker build -t hotels . }
    Invoke-Docker network create --internal $network
    $networkCreated = $true
    Invoke-Docker run -d --rm --name $api --network $network --read-only --tmpfs '/tmp:rw,noexec,nosuid,size=64m' --cap-drop ALL --user 1000:1000 --memory 256m --memory-swap 256m --cpus 0.5 --pids-limit 64 hotels
    $apiCreated = $true
    Invoke-Docker run -d --rm --name $supplier --network $network --read-only --tmpfs '/tmp:rw,noexec,nosuid,size=64m' --cap-drop ALL --user 1000:1000 --memory 256m --memory-swap 256m --cpus 0.5 --pids-limit 64 -v $mount hotels php /app/tests/MockSupplier/server.php
    $supplierCreated = $true

    foreach ($test in @('Unit/smoke.php', 'Unit/import_payload.php', 'Unit/xml_security.php', 'Integration/api.php', 'Integration/stale.php')) {
        Invoke-Docker run --rm --network $network --memory 256m --memory-swap 256m --cpus 0.5 --pids-limit 64 -v $mount hotels php "/app/tests/$test"
    }
    if (-not $SkipLoad) {
        Invoke-Docker run --rm --network $network --memory 256m --memory-swap 256m --cpus 0.5 --pids-limit 64 -v $mount hotels php /app/tests/Load/snapshot.php
        Invoke-Docker run --rm --network $network --memory 256m --memory-swap 256m --cpus 0.5 --pids-limit 64 -v $mount hotels php /app/tests/Load/stress.php
        Invoke-Docker run --rm --network $network --memory 256m --memory-swap 256m --cpus 0.5 --pids-limit 64 -v $mount hotels php /app/tests/Load/mixed.php
        Invoke-Docker run --rm --network $network --memory 256m --memory-swap 256m --cpus 0.5 --pids-limit 64 -v $mount hotels php /app/tests/Load/large_record.php
    }
    if ($Long) {
        Invoke-Docker run --rm --network $network --memory 256m --memory-swap 256m --cpus 0.5 --pids-limit 64 -v $mount hotels php /app/tests/Integration/ttl.php
    }
    Invoke-Docker stats $api --no-stream
    Invoke-Docker exec $api cat /sys/fs/cgroup/memory.peak
    Write-Host 'ALL TEST SUITES PASSED'
}
finally {
    if ($supplierCreated) { & docker stop $supplier }
    if ($apiCreated) { & docker stop $api }
    if ($networkCreated) { & docker network rm $network }
}
