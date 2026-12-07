# 되돌리기 ( 12-07 · docs/운영배포-가이드.md 17절 ) — 바로 전 버전으로
#   powershell -ExecutionPolicy Bypass -File D:\mes\scripts\rollback.ps1 [-RestoreDb] [-Yes]
#   -RestoreDb : DB 도 업데이트 직전 백업으로 — 업데이트 뒤에 입력한 데이터는 사라진다 ( 그 전에 지금 DB 도 백업해 둔다 )
#   -Yes       : 묻지 않고 진행
param([switch]$RestoreDb, [switch]$Yes, [string]$Project = 'mes')
$Root = Split-Path -Parent $PSScriptRoot
. (Join-Path $PSScriptRoot 'common.ps1')

$bk = ''
try {
    Write-Step '1/3 사전 확인'
    Assert-Server
    $state = Read-State
    if (-not $state -or -not $state.previous) { throw '되돌아갈 전 버전이 없습니다.' }
    $now = $state.version; $prev = $state.previous
    if (-not (docker images -q "mes-app:$prev")) { throw "전 버전 이미지( mes-app:$prev )가 없습니다." }
    if (-not (Test-Path (Join-Path $Root "kits\$prev\VERSION"))) { throw "전 버전 키트( kits\$prev )가 없습니다." }
    if ($RestoreDb -and (-not $state.backup -or -not (Test-Path $state.backup))) { throw "업데이트 직전 백업이 없습니다 : $($state.backup)" }
    Write-Host "   $now → $prev"
    if ($state.dbChanged -and -not $RestoreDb) { Write-Host '   이번 업데이트에서 DB 구조가 바뀌었습니다. 프로그램만 되돌리고 DB 는 그대로 둡니다. 전 버전에서 오류가 나면 -RestoreDb 를 생각하세요.' -ForegroundColor Yellow }
    if ($RestoreDb) { Write-Host "   DB 도 $($state.at) 업데이트 직전으로 되돌립니다. 그 뒤에 입력한 데이터는 사라집니다." -ForegroundColor Yellow }
    if (-not $Yes -and (Read-Host '   진행하려면 y 를 입력하세요') -ne 'y') { throw '취소했습니다.' }

    Write-Step '2/3 MES 멈춤 · DB 백업'
    Invoke-Compose up -d mysql
    Assert-Ok 'DB 를 띄우지 못했습니다.'
    Invoke-Compose stop app
    Assert-Ok 'MES 를 멈추지 못했습니다.'
    $bk = Backup-Db "rollback_$now"

    Write-Step "3/3 $prev 로 되돌리기"
    if ($RestoreDb) { Restore-Db $state.backup }
    Switch-Version $prev
    Save-State $prev '' '' $false
    Invoke-Artisan up   # 업데이트 직전 백업에는 점검 모드 표시가 들어 있다
    Assert-Ok '점검 모드를 풀지 못했습니다.'
    Write-History "되돌리기  $now → $prev$(if ($RestoreDb) { ' ( DB 포함 )' })"
    Write-Host "`n되돌리기 완료 : $prev" -ForegroundColor Green
    Write-Host "되돌리기 전 DB 백업 : $bk"
    exit 0
} catch {
    Write-Host "`n[중단] $($_.Exception.Message)" -ForegroundColor Red
    if ($bk) {
        Write-History "되돌리기 실패  $($_.Exception.Message)"
        Write-Host "   MES 가 멈춰 있을 수 있습니다. DB 백업 : $bk`n   아무것도 지우지 말고 개발 담당자에게 알리세요." -ForegroundColor Red
    }
    exit 1
}
