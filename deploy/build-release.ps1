# 사무실 빌드 ( 12-07 · docs/운영배포-가이드.md 7단계 ) — 빌드 폴더에서 배포할 태그를 checkout 한 뒤 실행한다
#   powershell -ExecutionPolicy Bypass -File deploy\build-release.ps1 -Version v2026.12.10-01 [-WithMysql]
#   결과 : release\<버전>\  mes-app_<버전>.tar + .sha256 ( MES 이미지 ) · mes-kit_<버전>.zip ( 서버 키트 )
#   -WithMysql : 처음 설치하는 업체용 — MySQL 이미지도 파일로 ( 업데이트에는 필요 없음 )
#   -NoCache   : 처음부터 다시 빌드 ( 오래 걸림 )
#   -Force     : 이미 만든 버전을 다시 만든다 ( 업체에 나간 버전이면 쓰지 말고 다음 순번으로 )
param(
    [Parameter(Mandatory = $true)][string]$Version,
    [switch]$WithMysql,
    [switch]$NoCache,
    [switch]$Force
)
$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
Set-Location $root

function Stop-Build([string]$msg) { Write-Host "`n[중단] $msg" -ForegroundColor Red; exit 1 }
function Write-Step([string]$msg) { Write-Host "`n== $msg" -ForegroundColor Cyan }
function Assert-Ok([string]$msg)  { if ($LASTEXITCODE -ne 0) { Stop-Build $msg } }
function Get-SizeMB([string]$path) { '{0:N0}MB' -f ((Get-Item $path).Length / 1MB) }
# 이미지를 파일로 저장하고 검사 값( sha256 )을 옆에 둔다 — 업체 서버가 파일이 온전한지 확인할 때 쓴다
function Save-Image([string]$image, [string]$path) {
    docker save -o $path $image
    Assert-Ok "$image 이미지를 파일로 저장하지 못했습니다. ( 디스크 여유를 확인하세요 )"
    $hash = (Get-FileHash $path -Algorithm SHA256).Hash.ToLower()
    [IO.File]::WriteAllText("$path.sha256", "$hash  $(Split-Path -Leaf $path)`n")
    Write-Host "   $(Split-Path -Leaf $path)  $(Get-SizeMB $path)"
}

# ---------- 1. 사전 확인 ----------
Write-Step '1/4 사전 확인'
if ($Version -cnotmatch '^v\d{4}\.\d{2}\.\d{2}-\d{2}$') { Stop-Build "버전 이름이 맞지 않습니다 : $Version  ( 예 v2026.12.10-01 )" }
docker version --format '{{.Server.Version}}' | Out-Null
Assert-Ok 'Docker 가 켜져 있지 않습니다. Docker Desktop 을 먼저 켜세요.'
$dirty = git status --porcelain
Assert-Ok 'git 저장소가 아닙니다. 빌드 폴더에서 실행하세요.'
if ($dirty) { Write-Host ($dirty -join "`n"); Stop-Build '커밋하지 않은 변경이 있습니다. 태그의 코드 그대로 빌드해야 합니다.' }
$tags = @(git tag --points-at HEAD)
if ($tags -cnotcontains $Version) { Stop-Build "지금 코드가 $Version 태그가 아닙니다.`n   git fetch --tags`n   git checkout $Version" }
$commit = (git rev-parse HEAD).Trim()
$out = Join-Path $root "release\$Version"
if ((Test-Path $out) -and -not $Force) { Stop-Build "이미 만든 버전입니다 : $out`n   고친 것이 있으면 다음 순번 태그로 · 만들다 실패한 것이면 -Force 를 붙이세요." }
Write-Host "   $Version  ( 커밋 $($commit.Substring(0, 7)) )"

# ---------- 2. 이미지 빌드 ----------
Write-Step '2/4 이미지 빌드 ( 몇 분 걸립니다 )'
$image = "mes-app:$Version"
$buildArgs = @('build', '-f', 'deploy/Dockerfile', '-t', $image, '--provenance=false',
    '--label', "org.opencontainers.image.version=$Version", '--label', "org.opencontainers.image.revision=$commit")
if ($NoCache) { $buildArgs += '--no-cache' }
docker @buildArgs .
Assert-Ok '이미지 빌드에 실패했습니다. 위 오류를 확인하세요.'

# ---------- 3. 이미지 확인 ----------
Write-Step '3/4 이미지 확인'
$laravel = docker run --rm $image php artisan --version
Assert-Ok '이미지에서 Laravel 이 실행되지 않습니다.'
Write-Host "   $laravel"
docker run --rm $image test -f public/build/manifest.json
Assert-Ok '빌드된 화면( public/build )이 이미지에 없습니다.'
docker run --rm $image test '!' -e .env
Assert-Ok '이미지 안에 .env 가 들어 있습니다. 업체에 내보내면 안 됩니다.'
# 풀리지 않은 import 가 남으면 화면이 멈춘다 ( 12-04 xlsx ) — grep 은 찾으면 0 · 없으면 1
docker run --rm $image grep -rlE 'from.xlsx' public/build/assets
if ($LASTEXITCODE -ne 1) { Stop-Build '화면 파일에 풀리지 않은 xlsx 가 남아 있습니다. ( 업체에서 화면이 멈춥니다 )' }
docker run --rm $image apache2ctl -t
Assert-Ok '웹 서버( Apache ) 설정이 잘못됐습니다.'
Write-Host '   화면 파일 · 설정 이상 없음'

# ---------- 4. 파일로 저장 ----------
Write-Step '4/4 업체에 보낼 파일 만들기'
New-Item -ItemType Directory -Force $out | Out-Null
Save-Image $image (Join-Path $out "mes-app_$Version.tar")

# 서버 키트 = git 에 있는 deploy\server 파일 + VERSION ( git 에 없는 파일 · .env 는 들어가지 않는다 )
Add-Type -AssemblyName System.IO.Compression, System.IO.Compression.FileSystem
$kit = Join-Path $out "mes-kit_$Version.zip"
if (Test-Path $kit) { Remove-Item $kit }
$files = @(git ls-files deploy/server)
if (-not $files) { Stop-Build 'deploy\server 에 파일이 없습니다.' }
$zip = [IO.Compression.ZipFile]::Open($kit, 'Create')
try {
    foreach ($f in $files) {
        [void][IO.Compression.ZipFileExtensions]::CreateEntryFromFile($zip, (Join-Path $root $f), $f.Substring('deploy/server/'.Length))
    }
    $w = New-Object IO.StreamWriter($zip.CreateEntry('VERSION').Open())
    $w.Write($Version)
    $w.Dispose()
} finally {
    $zip.Dispose()
}
Write-Host "   $(Split-Path -Leaf $kit)  ( 파일 $($files.Count + 1)개 )"

if ($WithMysql) {
    $m = Select-String -Path 'deploy\server\docker-compose.yml' -Pattern '^\s*image:\s*(mysql:\S+)' | Select-Object -First 1
    if (-not $m) { Stop-Build 'docker-compose.yml 에서 MySQL 이미지 이름을 찾지 못했습니다.' }
    $mysql = $m.Matches[0].Groups[1].Value
    if (-not (docker images -q $mysql)) {
        docker pull $mysql
        Assert-Ok "$mysql 을 받지 못했습니다. ( 인터넷 연결을 확인하세요 )"
    }
    Save-Image $mysql (Join-Path $out ($mysql.Replace(':', '_') + '.tar'))
}

Add-Content -Path (Join-Path $root 'release\history.log') -Encoding UTF8 -Value "$(Get-Date -Format 'yyyy-MM-dd HH:mm')  $Version  $commit"
Write-Host "`n완료 : $out" -ForegroundColor Green
exit 0
