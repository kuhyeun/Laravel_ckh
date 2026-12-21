# DB 백업 ( 12-07 · docs/운영배포-가이드.md ) — 작업 스케줄러에 매일 · 손으로 실행해도 된다
#   powershell -ExecutionPolicy Bypass -File D:\mes\scripts\backup.ps1 [-CopyTo \\NAS\mes]
#   결과 : backup\mes_날짜_시각_daily.sql.gz · 30일 지난 것은 지운다 ( 최근 10개는 남김 )
#   -CopyTo : 서버 밖에도 — DB 백업과 첨부( storage\app )를 복사한다 ( 그쪽에서 지우지는 않는다 )
#             없으면 .env 의 BACKUP_COPY_TO ( 12-18 — 예약 명령은 그대로 두고 .env 만 고치면 된다 ) · 둘 다 없으면 DB 만
param([string]$CopyTo = '', [string]$Project = '')
$Root = Split-Path -Parent $PSScriptRoot
. (Join-Path $PSScriptRoot 'common.ps1')

try {
    Write-Step 'DB 백업'
    Assert-Server
    if (-not $CopyTo) { $CopyTo = Get-EnvValue 'BACKUP_COPY_TO' }
    $file = Backup-Db 'daily'
    Clear-OldBackup
    if ($CopyTo) {
        Write-Step "서버 밖으로 복사 : $CopyTo"
        if (-not (Test-Path $CopyTo)) { throw "복사할 곳이 없습니다 : $CopyTo" }
        New-Item -ItemType Directory -Force (Join-Path $CopyTo 'db') | Out-Null
        Copy-Item $file (Join-Path $CopyTo 'db')
        # robocopy 는 8 미만이 성공
        robocopy (Join-Path $Root 'storage\app') (Join-Path $CopyTo 'storage\app') /E /R:2 /W:5 /NFL /NDL /NJH /NJS /NP | Out-Host
        if ($LASTEXITCODE -ge 8) { throw '첨부 파일을 복사하지 못했습니다.' }
    }
    Write-History "백업  $(Split-Path -Leaf $file)"
    Write-Host "`n백업 완료 : $file" -ForegroundColor Green
    exit 0
} catch {
    Write-History "백업 실패  $($_.Exception.Message)"
    Write-Host "`n[실패] $($_.Exception.Message)" -ForegroundColor Red
    exit 1
}
