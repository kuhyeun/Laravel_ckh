# DB 백업 ( 12-07 · docs/운영배포-가이드.md ) — 작업 스케줄러에 매일 · 손으로 실행해도 된다
#   powershell -ExecutionPolicy Bypass -File D:\mes\scripts\backup.ps1 [-CopyTo \\NAS\mes]
#   결과 : backup\mes_날짜_시각_daily.sql.gz · 30일 지난 것은 지운다 ( 최근 10개는 남김 )
#   -CopyTo : 서버 밖에도 — DB 백업과 첨부( storage\app )를 복사한다 ( 그쪽에서 지우지는 않는다 )
#             없으면 .env 의 BACKUP_COPY_TO ( 12-18 — 예약 명령은 그대로 두고 .env 만 고치면 된다 ) · 둘 다 없으면 DB 만
#   첨부 ( 12-30 ) : 어제 날짜 폴더만 복사 — 새벽에 돌면 「어제 올린 파일」 을 옮기는 것
#             경로 attachments\{DB}\{대상 종류}\{yyyy}\{MM}\{dd} ( AttachmentService ) · 로고 · 직인 · 활동 로그 보관 등 나머지는 작아서 늘 통째로
#             -Days N : 어제부터 N 일 ( 백업이 며칠 빠졌을 때 ) · -All : 첨부 전체 ( 처음 한 번 · 복사할 곳을 바꿨을 때 )
#   .env ( 12-30 ) : config\.env 를 늘 최신으로 · 내용이 바뀐 때만 config\.env_날짜_시각 사본도 남긴다 ( APP_KEY · DB 비밀번호 — 복사할 곳의 접근 권한을 꼭 제한 )
param([string]$CopyTo = '', [string]$Project = '', [int]$Days = 1, [switch]$All)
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
        # .env — 잃으면 APP_KEY 를 되살릴 수 없다 ( 내용은 화면에 찍지 않는다 )
        $envSrc = Join-Path $Root '.env'
        $cfg    = Join-Path $CopyTo 'config'
        $envDst = Join-Path $cfg '.env'
        New-Item -ItemType Directory -Force $cfg | Out-Null
        if (-not (Test-Path $envDst) -or (Get-FileHash $envSrc).Hash -ne (Get-FileHash $envDst).Hash) {
            Copy-Item $envSrc (Join-Path $cfg ('.env_{0:yyyyMMdd_HHmmss}' -f (Get-Date)))
            Copy-Item $envSrc $envDst -Force
            Write-Host '   .env : 바뀜 → 새 사본'
            $envNote = ' · .env 새 사본'
        } else {
            Write-Host '   .env : 그대로'
            $envNote = ''
        }
        # robocopy 는 8 미만이 성공
        $app = Join-Path $Root 'storage\app'
        $att = Join-Path $app 'private\attachments'
        $dst = Join-Path $CopyTo 'storage\app'
        # 1) 나머지 ( 로고 · 직인 · 활동 로그 보관 … ) — 첨부 폴더는 빼고 통째로
        if (Test-Path $app) {
            robocopy $app $dst /E /XD $att /R:2 /W:5 /NFL /NDL /NJH /NJS /NP | Out-Host
            if ($LASTEXITCODE -ge 8) { throw '로고 · 보관 파일을 복사하지 못했습니다.' }
        }
        # 2) 첨부 — 어제 날짜 폴더만 ( -Days · -All )
        $copied = @()
        if (Test-Path $att) {
            if ($All) {
                robocopy $att (Join-Path $dst 'private\attachments') /E /R:2 /W:5 /NFL /NDL /NJH /NJS /NP | Out-Host
                if ($LASTEXITCODE -ge 8) { throw '첨부 파일을 복사하지 못했습니다.' }
                $copied += '전체'
            } else {
                foreach ($d in 1..([Math]::Max(1, $Days))) {
                    $rel = '{0:yyyy}\{0:MM}\{0:dd}' -f (Get-Date).Date.AddDays(-$d)
                    foreach ($db in Get-ChildItem $att -Directory) {
                        foreach ($kind in Get-ChildItem $db.FullName -Directory) {
                            $src = Join-Path $kind.FullName $rel
                            if (-not (Test-Path $src)) { continue }
                            robocopy $src (Join-Path $dst "private\attachments\$($db.Name)\$($kind.Name)\$rel") /E /R:2 /W:5 /NFL /NDL /NJH /NJS /NP | Out-Host
                            if ($LASTEXITCODE -ge 8) { throw "첨부 파일을 복사하지 못했습니다 : $src" }
                            $copied += "$($db.Name)\$($kind.Name)\$rel"
                        }
                    }
                }
            }
        }
        Write-Host ('   첨부 : {0}' -f $(if ($copied.Count) { $copied -join ' · ' } else { '복사할 날짜 폴더 없음' }))
    }
    Write-History ("백업  $(Split-Path -Leaf $file)" + $(if ($CopyTo) { "  → $CopyTo ( 첨부 $(if ($All) { '전체' } else { "어제부터 $([Math]::Max(1, $Days))일" })$envNote )" } else { '' }))
    Write-Host "`n백업 완료 : $file" -ForegroundColor Green
    exit 0
} catch {
    Write-History "백업 실패  $($_.Exception.Message)"
    Write-Host "`n[실패] $($_.Exception.Message)" -ForegroundColor Red
    exit 1
}
