# 업체 서버 스크립트 공통 ( 12-07 · docs/운영배포-가이드.md 8단계 ) — install · update · rollback · backup 이 불러 쓴다 ( 직접 실행하지 않음 )
#   부르는 쪽이 $Root( MES 폴더 · 예 D:\mes ) 와 $Project( compose 이름 · mes )를 먼저 정한다
$ErrorActionPreference = 'Stop'
try { [Console]::OutputEncoding = [Text.Encoding]::UTF8 } catch {}

# 키트에서 온 파일 — 업데이트 · 되돌리기가 덮어쓰는 것은 이것뿐 ( .env · storage · backup 은 절대 건드리지 않는다 )
#   업체마다 다른 값( 포트 등 )은 .env 에 · 그 밖에 compose 를 바꿔야 하면 docker-compose.override.yml ( 키트 파일이 아니라 덮지 않는다 · 12-15 )
$KitFiles = @('docker-compose.yml', '.env.example', 'VERSION', 'scripts')

function Write-Step([string]$msg) { Write-Host "`n== $msg" -ForegroundColor Cyan }
function Assert-Ok([string]$msg)  { if ($LASTEXITCODE -ne 0) { throw $msg } }
function Write-History([string]$msg) { Add-Content -Path (Join-Path $Root 'history.log') -Encoding UTF8 -Value "$(Get-Date -Format 'yyyy-MM-dd HH:mm:ss')  $msg" }

# docker compose — MES 폴더의 compose 파일로 ( + 있으면 docker-compose.override.yml · 12-15 )
function Invoke-Compose {
    $files = @('-f', (Join-Path $Root 'docker-compose.yml'))
    $over  = Join-Path $Root 'docker-compose.override.yml'
    if (Test-Path $over) { $files += @('-f', $over) }
    docker compose -p $Project --project-directory $Root @files @args
}
# artisan 은 늘 www-data 로 ( root 면 로그 · 캐시 파일을 앱이 못 쓴다 )
function Invoke-Artisan { Invoke-Compose exec -T -u www-data app php artisan @args | Out-Host }

function Get-EnvValue([string]$key) {
    foreach ($line in [IO.File]::ReadAllLines((Join-Path $Root '.env'))) {
        if ($line -match "^\s*$key\s*=(.*)$") { return $Matches[1].Trim().Trim('"').Trim("'") }
    }
    return ''
}

function Get-KitVersion([string]$dir) {
    $p = Join-Path $dir 'VERSION'
    if (-not (Test-Path $p)) { return '' }
    return ([IO.File]::ReadAllText($p)).Trim()
}

# 지금 상태( 버전 · 직전 버전 · 업데이트 직전 백업 ) — state.json
function Read-State {
    $p = Join-Path $Root 'state.json'
    if (-not (Test-Path $p)) { return $null }
    return [IO.File]::ReadAllText($p) | ConvertFrom-Json
}
function Save-State([string]$version, [string]$previous, [string]$backup, [bool]$dbChanged) {
    $json = [ordered]@{ version = $version; previous = $previous; backup = $backup; dbChanged = $dbChanged; at = (Get-Date -Format 'yyyy-MM-dd HH:mm:ss') } | ConvertTo-Json
    [IO.File]::WriteAllText((Join-Path $Root 'state.json'), $json)
}

function Assert-Server {
    docker version --format '{{.Server.Version}}' | Out-Null
    Assert-Ok 'Docker 가 켜져 있지 않습니다. Docker 를 먼저 켜세요.'
    if (-not (Test-Path (Join-Path $Root 'docker-compose.yml'))) { throw "$Root 에 docker-compose.yml 이 없습니다. 키트( mes-kit_….zip )를 이 폴더에 푸세요." }
    $free = (New-Object IO.DriveInfo ([IO.Path]::GetPathRoot($Root))).AvailableFreeSpace / 1GB
    if ($free -lt 5) { throw ('디스크 여유가 {0:N1}GB 뿐입니다. 5GB 이상 비우고 다시 하세요.' -f $free) }
}

# 반입한 이미지 파일이 온전한지( sha256 ) 확인하고 불러온다 — 이미 있는 이미지면 건너뛴다
function Import-Image([string]$image, [string]$tar) {
    if (-not (Test-Path $tar)) {
        if (docker images -q $image) { Write-Host "   $image 이미 있음"; return }
        throw "이미지 파일이 없습니다 : $tar"
    }
    if (-not (Test-Path "$tar.sha256")) { throw "확인 파일이 없습니다 : $tar.sha256 ( tar 와 같이 복사하세요 )" }
    $want = ([IO.File]::ReadAllText("$tar.sha256")).Trim().Split(' ')[0]
    if ((Get-FileHash $tar -Algorithm SHA256).Hash -ne $want) { throw "이미지 파일이 깨졌습니다 : $tar`n   다시 복사하세요." }
    docker load -i $tar | Out-Host
    Assert-Ok "이미지를 불러오지 못했습니다 : $tar"
    if (-not (docker images -q $image)) { throw "$tar 안에 $image 가 없습니다." }
}

# 앱이 응답할 때까지 기다린다 ( /up 은 점검 모드에서도 200 )
function Wait-App([int]$seconds = 120) {
    $port = Get-EnvValue 'MES_PORT'
    if (-not $port) { $port = '80' }
    $until = (Get-Date).AddSeconds($seconds)
    while ((Get-Date) -lt $until) {
        try {
            if ((Invoke-WebRequest "http://127.0.0.1:$port/up" -UseBasicParsing -TimeoutSec 5).StatusCode -eq 200) { return }
        } catch {}
        Start-Sleep -Seconds 2
    }
    Invoke-Compose logs --tail 20 app | Out-Host
    throw "MES 가 $seconds 초 안에 응답하지 않습니다. 위 로그를 확인하세요."
}

# 그 버전을 쓰게 한다 : mes-app:<버전> → mes-app:current + 키트 파일 → 다시 띄움
function Switch-Version([string]$version) {
    docker tag "mes-app:$version" mes-app:current
    Assert-Ok "mes-app:$version 이미지가 없습니다."
    Copy-Kit (Join-Path $Root "kits\$version") $Root
    Invoke-Compose up -d
    Assert-Ok 'MES 를 띄우지 못했습니다.'
    Wait-App
}

function Copy-Kit([string]$from, [string]$to) {
    if (-not (Test-Path (Join-Path $from 'VERSION'))) { throw "키트가 없습니다 : $from" }
    New-Item -ItemType Directory -Force (Join-Path $to 'scripts') | Out-Null
    foreach ($f in $KitFiles) {
        $src = Join-Path $from $f
        if ($f -eq 'scripts') { Copy-Item (Join-Path $src '*') (Join-Path $to 'scripts') -Force }
        elseif (Test-Path $src) { Copy-Item $src (Join-Path $to $f) -Force }
    }
}

# ---------- DB ----------
# 컨테이너 안에서 덤프 · 압축한 뒤 꺼낸다 ( PowerShell 로 흘리면 한글이 깨진다 ) — 만든 파일 경로를 돌려준다
function Backup-Db([string]$tag) {
    $dir = Join-Path $Root 'backup'
    New-Item -ItemType Directory -Force $dir | Out-Null
    $file = Join-Path $dir "mes_$(Get-Date -Format 'yyyyMMdd_HHmmss')_$tag.sql.gz"
    Invoke-Compose exec -T mysql sh -c 'set -e; MYSQL_PWD=$MYSQL_ROOT_PASSWORD mysqldump -uroot --single-transaction --routines --triggers --no-tablespaces --set-gtid-purged=OFF --default-character-set=utf8mb4 --result-file=/tmp/mes.sql $MYSQL_DATABASE; tail -n 1 /tmp/mes.sql | grep -q Dump.completed; gzip -f /tmp/mes.sql' | Out-Host
    Assert-Ok 'DB 백업에 실패했습니다.'
    Invoke-Compose cp mysql:/tmp/mes.sql.gz "$file.part" | Out-Host
    Assert-Ok 'DB 백업 파일을 꺼내지 못했습니다.'
    if ((Get-Item "$file.part").Length -lt 1000) { throw 'DB 백업 파일이 비어 있습니다.' }
    Move-Item "$file.part" $file
    Invoke-Compose exec -T mysql rm -f /tmp/mes.sql.gz | Out-Host
    Write-Host ('   {0}  {1:N1}MB' -f (Split-Path -Leaf $file), ((Get-Item $file).Length / 1MB))
    return $file
}

# 백업으로 되돌린다 — DB 를 비우고 다시 넣는다 ( 백업 파일이 온전한지 먼저 확인한 뒤에만 비운다 )
function Restore-Db([string]$file) {
    if (-not $file -or -not (Test-Path $file)) { throw "백업 파일이 없습니다 : $file" }
    Invoke-Compose cp $file mysql:/tmp/restore.sql.gz | Out-Host
    Assert-Ok '백업 파일을 DB 컨테이너에 넣지 못했습니다.'
    Invoke-Compose exec -T mysql sh -c 'set -e; gunzip -f /tmp/restore.sql.gz; tail -n 1 /tmp/restore.sql | grep -q Dump.completed' | Out-Host
    Assert-Ok '백업 파일이 온전하지 않습니다. DB 는 그대로입니다.'
    Invoke-Compose exec -T mysql sh -c 'set -e; export MYSQL_PWD=$MYSQL_ROOT_PASSWORD; printf ''DROP DATABASE IF EXISTS `%s`; CREATE DATABASE `%s`;'' $MYSQL_DATABASE $MYSQL_DATABASE | mysql -uroot; mysql -uroot --default-character-set=utf8mb4 $MYSQL_DATABASE < /tmp/restore.sql; rm -f /tmp/restore.sql' | Out-Host
    Assert-Ok "DB 를 되돌리지 못했습니다. 백업 파일 : $file"
}

# MES 계정에 「DB이름_무엇」 DB 권한도 준다 ( 12-15 · 예 pntech → pntech_demo · pntech_test ) — 여러 번 해도 같다
#   MySQL 이미지는 MYSQL_DATABASE 하나에만 권한을 준다 · \_ = 진짜 밑줄 · % = 뒤에 아무거나
function Grant-DbFamily {
    Invoke-Compose exec -T mysql sh -c 'set -e; printf ''GRANT ALL PRIVILEGES ON `%s\\_%%`.* TO `%s`@`%%`;'' $MYSQL_DATABASE $MYSQL_USER | MYSQL_PWD=$MYSQL_ROOT_PASSWORD mysql -uroot' | Out-Host
    Assert-Ok 'DB 권한을 주지 못했습니다.'
    Write-Host "   $(Get-EnvValue 'DB_USERNAME') : $(Get-EnvValue 'DB_DATABASE') · $(Get-EnvValue 'DB_DATABASE')_*"
}

# 적용된 migration 수 ( 업데이트 전후를 견줘 DB 구조가 바뀌었는지 본다 )
function Get-MigrationCount {
    $n = Invoke-Compose exec -T mysql sh -c 'printf ''select count(*) from migrations'' | MYSQL_PWD=$MYSQL_ROOT_PASSWORD mysql -uroot -N $MYSQL_DATABASE'
    Assert-Ok 'DB 를 읽지 못했습니다.'
    return [int]"$n".Trim()
}

# 30일 지난 DB 백업을 지운다 ( 최근 10개와 되돌리기에 쓸 백업은 남긴다 )
function Clear-OldBackup {
    $state = Read-State
    Get-ChildItem (Join-Path $Root 'backup') -Filter 'mes_*.sql.gz' | Sort-Object LastWriteTime -Descending | Select-Object -Skip 10 |
        Where-Object { $_.LastWriteTime -lt (Get-Date).AddDays(-30) -and (-not $state -or $_.FullName -ne $state.backup) } |
        ForEach-Object { Remove-Item $_.FullName; Write-Host "   지움 : $($_.Name)" }
}
