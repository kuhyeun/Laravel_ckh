# 업체 서버 스크립트 공통 ( 12-07 · docs/운영배포-가이드.md 8단계 ) — install · update · rollback · backup 이 불러 쓴다 ( 직접 실행하지 않음 )
#   부르는 쪽이 $Root( MES 폴더 · 예 D:\mes )를 먼저 정한다 · $Project( 설치 이름 )는 비어 있으면 아래에서 .env 값으로 채운다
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

# 설치 이름 = .env COMPOSE_PROJECT_NAME · 없으면 mes ( 12-16 · 전에는 실행할 때마다 -Project 를 붙였다 )
function Get-EnvProject { if (Test-Path (Join-Path $Root '.env')) { Get-EnvValue 'COMPOSE_PROJECT_NAME' } else { '' } }
if (-not $Project) { $Project = Get-EnvProject }
if (-not $Project) { $Project = 'mes' }

# 이름이 다른 설치와 겹치거나 설치 때와 달라졌으면 멈춘다 — 그대로 가면 남의 컨테이너 · DB 를 쓰거나 빈 DB 로 시작한다
function Assert-Project {
    if ($Project -cnotmatch '^[a-z0-9][a-z0-9_-]*$') { throw ".env 의 COMPOSE_PROJECT_NAME 은 영문 소문자 · 숫자 · - · _ 만 쓸 수 있습니다 : $Project" }
    $envName = Get-EnvProject
    if ($envName -and $envName -cne $Project) { throw "설치 이름이 다릅니다 : 실행 $Project · .env $envName`n   설치한 뒤에는 COMPOSE_PROJECT_NAME 을 바꾸지 않습니다. 설치 때 이름으로 되돌리세요." }
    foreach ($dir in Get-InstallDir $Project) {
        if ($dir.TrimEnd('\') -ine $Root.TrimEnd('\') -and (Test-Path (Join-Path $dir 'docker-compose.yml'))) {
            throw "설치 이름 $Project 를 다른 폴더가 쓰고 있습니다 : $dir`n   .env 의 COMPOSE_PROJECT_NAME 에 겹치지 않는 이름을 적으세요. ( 이미 설치한 곳이면 설치 때 -Project 로 준 이름 )"
        }
    }
    $hasDb = [bool](docker volume ls -q --filter "name=^${Project}_db$")
    if ((Read-State) -and -not $hasDb) { throw "설치 이름 $Project 의 DB 가 없습니다. .env 의 COMPOSE_PROJECT_NAME 을 설치 때 이름으로 되돌리세요. ( 처음 설치가 이름을 안 적었으면 mes )" }
    if (-not (Read-State) -and $hasDb) { Write-Host "   [주의] 전에 쓰던 DB( ${Project}_db )가 남아 있어 그대로 이어서 씁니다. 빈 DB 로 시작하려면 멈추고 docker compose down -v 를 먼저 하세요." -ForegroundColor Yellow }
}

# MES 가 설치된 폴더들 ( 컨테이너에 적힌 폴더 · 이름을 주면 그 설치만 )
function Get-InstallDir([string]$name = '') {
    $f = @('--filter', 'label=com.docker.compose.service=app')
    if ($name) { $f += @('--filter', "label=com.docker.compose.project=$name") }
    foreach ($id in @(docker ps -aq @f)) {
        $l = (docker inspect $id | ConvertFrom-Json)[0].Config.Labels
        $l.'com.docker.compose.project.working_dir'
    }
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
    Assert-Project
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

# 반입한 파일 찾기 ( 12-17 ) — 버전 폴더( images\<버전>\ )를 먼저 · 없으면 그 폴더 바로 아래( 12-17 전 방식 )
function Find-ReleaseFile([string]$from, [string]$version, [string]$name) {
    $inFolder = Join-Path (Join-Path $from $version) $name
    $flat     = Join-Path $from $name
    if ((Test-Path $inFolder) -or -not (Test-Path $flat)) { return $inFolder }
    return $flat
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

# 그 버전을 쓰게 한다 : 키트 파일 → mes-app:<버전> 을 compose 가 쓰는 이름( mes-app:current-<설치 이름> )으로 → 다시 띄움
#   이름은 바꾼 키트의 compose 에서 읽는다 — 12-15 까지의 키트는 mes-app:current 라 되돌릴 때 그 이름이어야 한다
function Switch-Version([string]$version) {
    if (-not (docker images -q "mes-app:$version")) { throw "mes-app:$version 이미지가 없습니다." }
    Copy-Kit (Join-Path $Root "kits\$version") $Root
    $image = @(Invoke-Compose config --images | Where-Object { $_ -like 'mes-app:*' })[0]
    if (-not $image) { throw 'docker-compose.yml 에서 MES 이미지 이름을 찾지 못했습니다.' }
    docker tag "mes-app:$version" $image
    Assert-Ok "$image 이름을 붙이지 못했습니다."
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

# 옛 이미지를 지운다 — 최근 3개 버전 · 이 PC 의 모든 설치가 지금 쓰거나 되돌아갈 버전은 남긴다 ( 12-16 )
function Clear-OldImage {
    $keep = @()
    foreach ($dir in @($Root) + @(Get-InstallDir)) {
        $p = Join-Path $dir 'state.json'
        if (Test-Path $p) { $s = [IO.File]::ReadAllText($p) | ConvertFrom-Json; $keep += $s.version, $s.previous }
    }
    $tags = @(docker images mes-app --format '{{.Tag}}' | Where-Object { $_ -cmatch '^v\d{4}\.' } | Sort-Object -Descending)
    $tags | Select-Object -Skip 3 | Where-Object { $keep -notcontains $_ } | ForEach-Object { docker rmi "mes-app:$_" | Out-Null }
}

# 옛 버전 폴더( images\<버전>\ )를 지운다 — 지금 버전 · 직전 버전은 남긴다 ( 12-17 · 되돌리기는 docker 이미지와 kits 를 쓴다 )
#   버전 이름 폴더만 · 지금보다 새 버전 폴더( 미리 넣어 둔 것 )와 images 바로 아래 파일은 건드리지 않는다
function Clear-OldRelease {
    $state = Read-State
    $images = Join-Path $Root 'images'
    if (-not $state -or -not $state.version -or -not (Test-Path $images)) { return }
    Get-ChildItem $images -Directory | Where-Object {
        $_.Name -cmatch '^v\d{4}\.\d{2}\.\d{2}-\d{2}$' -and $_.Name -cne $state.previous -and [string]::CompareOrdinal($_.Name, $state.version) -lt 0
    } | ForEach-Object { Remove-Item $_.FullName -Recurse -Force; Write-Host "   지움 : images\$($_.Name)" }
}

# 30일 지난 DB 백업을 지운다 ( 최근 10개와 되돌리기에 쓸 백업은 남긴다 )
function Clear-OldBackup {
    $state = Read-State
    Get-ChildItem (Join-Path $Root 'backup') -Filter 'mes_*.sql.gz' | Sort-Object LastWriteTime -Descending | Select-Object -Skip 10 |
        Where-Object { $_.LastWriteTime -lt (Get-Date).AddDays(-30) -and (-not $state -or $_.FullName -ne $state.backup) } |
        ForEach-Object { Remove-Item $_.FullName; Write-Host "   지움 : $($_.Name)" }
}
