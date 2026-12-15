# 업데이트 ( 12-07 · docs/운영배포-가이드.md 16절 )
#   새 버전 파일 셋( mes-kit_<버전>.zip · mes-app_<버전>.tar · .sha256 )을 D:\mes\images 에 두고
#   powershell -ExecutionPolicy Bypass -File D:\mes\scripts\update.ps1 -Version v2026.12.10-01 [-From E:\v2026.12.10-01]
#   이미지 불러오기 → 점검 모드 → DB 백업 → 교체 → DB 맞추기 → 점검 해제 · 중간에 실패하면 전 버전( DB 포함 )으로 되돌린다
#   -Root 는 스크립트가 스스로 쓴다 ( 새 키트를 kits\<버전> 에 풀고 그 안의 update.ps1 로 이어 간다 — 새 버전의 순서를 따르게 )
param(
    [Parameter(Mandatory = $true)][string]$Version,
    [string]$From = '',
    [string]$Project = 'mes',
    [string]$Root = ''
)
$handedOver = [bool]$Root
if (-not $handedOver) { $Root = Split-Path -Parent $PSScriptRoot }
. (Join-Path $PSScriptRoot 'common.ps1')
if (-not $From) { $From = Join-Path $Root 'images' }

$down = $false; $switched = $false; $migrating = $false; $bk = ''; $old = ''
try {
    if (-not $handedOver) {
        Write-Step '키트 풀기'
        Assert-Server
        if ($Version -cnotmatch '^v\d{4}\.\d{2}\.\d{2}-\d{2}$') { throw "버전 이름이 맞지 않습니다 : $Version  ( 예 v2026.12.10-01 )" }
        if (-not (Read-State)) { throw '설치 기록( state.json )이 없습니다. 처음 설치는 install.ps1 을 쓰세요.' }
        $zip = Join-Path $From "mes-kit_$Version.zip"
        if (-not (Test-Path $zip)) { throw "키트가 없습니다 : $zip" }
        $kitDir = Join-Path $Root "kits\$Version"
        Expand-Archive $zip $kitDir -Force
        if ((Get-KitVersion $kitDir) -cne $Version) { throw "키트 버전이 다릅니다 : $(Get-KitVersion $kitDir)" }
        & powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $kitDir 'scripts\update.ps1') -Version $Version -From $From -Project $Project -Root $Root
        exit $LASTEXITCODE
    }

    Write-Step '1/6 사전 확인'
    $state = Read-State
    $old = $state.version
    if ([string]::CompareOrdinal($Version, $old) -le 0) { throw "지금 버전( $old )보다 새 버전이 아닙니다 : $Version`n   전 버전으로 돌아가려면 rollback.ps1 을 쓰세요." }
    if (-not (docker images -q "mes-app:$old")) { throw "지금 버전의 이미지( mes-app:$old )가 없어 실패했을 때 되돌릴 수 없습니다." }
    $before = Get-MigrationCount
    Write-Host "   $old → $Version"

    Write-Step '2/6 이미지 불러오기 ( MES 는 그대로 쓸 수 있습니다 )'
    Import-Image "mes-app:$Version" (Join-Path $From "mes-app_$Version.tar")

    Write-Step '3/6 점검 모드 · DB 백업 ( 여기부터 MES 를 쓸 수 없습니다 )'
    $started = Get-Date
    $down = $true
    Invoke-Artisan down --retry=15
    if ($LASTEXITCODE -ne 0) {   # 앱이 이미 고장 나 있으면 꺼 둔다 ( 백업 뒤에 데이터가 바뀌지 않게 )
        Invoke-Compose stop app
        Assert-Ok 'MES 를 멈추지 못했습니다.'
    }
    Start-Sleep -Seconds 3   # 저장 중이던 요청이 끝나게
    $bk = Backup-Db "before_$Version"

    Write-Step '4/6 새 버전으로 교체'
    $switched = $true
    Switch-Version $Version
    Grant-DbFamily   # 예전에 설치한 서버도 업데이트 때 권한이 붙는다 ( 12-15 )

    Write-Step '5/6 DB 맞추기'
    $migrating = $true
    Invoke-Artisan migrate --force
    Assert-Ok 'DB 를 새 버전에 맞추지 못했습니다.'
    Invoke-Artisan db:seed --force
    Assert-Ok '기본 데이터를 맞추지 못했습니다.'
    $after = Get-MigrationCount
    Save-State $Version $old $bk ($after -ne $before)
    Invoke-Artisan up
    Assert-Ok '점검 모드를 풀지 못했습니다.'
} catch {
    $why = $_.Exception.Message
    Write-Host "`n[실패] $why" -ForegroundColor Red
    if ($down) {
        # 점검 모드라 백업 뒤에 들어온 데이터가 없다 → DB 까지 그대로 되돌려도 잃는 것이 없다
        try {
            if ($switched) {
                Write-Step "전 버전( $old )으로 되돌리기"
                Invoke-Compose stop app
                if ($migrating) { Restore-Db $bk }
                Switch-Version $old
                Save-State $old $state.previous $state.backup $state.dbChanged   # 업데이트 전 기록 그대로
            } else {
                Invoke-Compose up -d
                Wait-App
            }
            Invoke-Artisan up
            Assert-Ok '점검 모드를 풀지 못했습니다.'
            Write-History "업데이트 실패 → 되돌림  $old  ( $Version : $why )"
            Write-Host "`n$old 로 되돌렸습니다. MES 는 전처럼 쓸 수 있습니다." -ForegroundColor Yellow
        } catch {
            Write-History "업데이트 실패 · 되돌리기도 실패  $Version : $why / $($_.Exception.Message)"
            Write-Host "`n[긴급] 되돌리지도 못했습니다 : $($_.Exception.Message)" -ForegroundColor Red
            Write-Host "   DB 백업 : $bk`n   아무것도 지우지 말고 개발 담당자에게 알리세요." -ForegroundColor Red
        }
    }
    exit 1
}

# 여기부터는 사용자가 쓰는 중 — 문제가 있어도 DB 를 저절로 되돌리지 않는다
Write-Step '6/6 확인 · 정리'
Write-History "업데이트  $old → $Version"
$code = 0
try {
    Wait-App 30
    Write-Host ('   쓸 수 없던 시간 {0:N0}초 · DB 구조 변경 {1}' -f ((Get-Date) - $started).TotalSeconds, $(if ($after -ne $before) { '있음' } else { '없음' }))
    # 이미지는 최근 3개 버전만 ( 지금 · 직전은 늘 남긴다 )
    $tags = @(docker images mes-app --format '{{.Tag}}' | Where-Object { $_ -cmatch '^v\d{4}\.' } | Sort-Object -Descending)
    $tags | Select-Object -Skip 3 | Where-Object { $_ -ne $Version -and $_ -ne $old } | ForEach-Object { docker rmi "mes-app:$_" | Out-Null }
    Clear-OldBackup
} catch {
    Write-Host "   [주의] $($_.Exception.Message)" -ForegroundColor Yellow
    $code = 2
}
if ($code -eq 0) { Write-Host "`n업데이트 완료 : $Version" -ForegroundColor Green }
else { Write-Host "`n$Version 으로 바꿨지만 확인이 필요합니다. 화면이 안 열리면 rollback.ps1 을 쓰세요." -ForegroundColor Yellow }
exit $code
