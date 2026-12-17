# 처음 설치 ( 12-07 · docs/운영배포-가이드.md 14절 ) — 업체마다 한 번
#   1) 키트 zip 을 D:\mes 에 풀고  2) 버전 폴더( release\<버전> )를 통째로 D:\mes\images 에 두고
#   3) powershell -ExecutionPolicy Bypass -File D:\mes\scripts\install.ps1   ( 처음 실행하면 .env 를 만들어 주고 멈춘다 — 채운 뒤 다시 )
#   중간에 실패해도 고친 뒤 다시 실행하면 이어서 된다
param([string]$Project = '')
$Root = Split-Path -Parent $PSScriptRoot
. (Join-Path $PSScriptRoot 'common.ps1')

try {
    Write-Step '1/5 사전 확인'
    Assert-Server
    $version = Get-KitVersion $Root
    if (-not $version) { throw "$Root 에 VERSION 이 없습니다. 키트( mes-kit_….zip )를 이 폴더에 푸세요." }
    if (Read-State) { throw "이미 설치돼 있습니다. 새 버전은 update.ps1 을 쓰세요." }
    $envFile = Join-Path $Root '.env'
    if (-not (Test-Path $envFile)) {
        Copy-Item (Join-Path $Root '.env.example') $envFile
        throw "$envFile 을 만들었습니다. 「★」 칸( 주소 · 비밀번호 )을 채운 뒤 다시 실행하세요."
    }
    foreach ($k in 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD', 'DB_ROOT_PASSWORD') {
        if (-not (Get-EnvValue $k)) { throw ".env 에 $k 값이 없습니다." }
    }
    if ((Get-EnvValue 'APP_URL') -notmatch '^https?://[\w.\-]+(:\d+)?/?$' -or (Get-EnvValue 'APP_URL') -match '업체서버주소') { throw '.env 의 APP_URL 을 업체 서버 주소로 고치세요. ( 예 http://192.168.0.10 )' }
    Write-Host "   $version"

    Write-Step '2/5 이미지 불러오기'
    $images = Join-Path $Root 'images'
    $mysql = (Select-String -Path (Join-Path $Root 'docker-compose.yml') -Pattern '^\s*image:\s*(mysql:\S+)' | Select-Object -First 1).Matches[0].Groups[1].Value
    Import-Image "mes-app:$version" (Find-ReleaseFile $images $version "mes-app_$version.tar")
    Import-Image $mysql (Find-ReleaseFile $images $version ($mysql.Replace(':', '_') + '.tar'))
    New-Item -ItemType Directory -Force (Join-Path $Root "kits\$version") | Out-Null
    Copy-Kit $Root (Join-Path $Root "kits\$version")

    Write-Step '3/5 암호화 키( APP_KEY )'
    if (Get-EnvValue 'APP_KEY') {
        Write-Host '   이미 있음'
    } else {
        $key = "$(docker run --rm "mes-app:$version" php artisan key:generate --show)".Trim()
        if ($LASTEXITCODE -ne 0 -or $key -notmatch '^base64:\S+$') { throw '암호화 키를 만들지 못했습니다.' }
        $text = [IO.File]::ReadAllText($envFile)
        if ($text -notmatch '(?m)^APP_KEY=') { throw '.env 에 APP_KEY= 줄이 없습니다.' }
        [IO.File]::WriteAllText($envFile, [regex]::Replace($text, '(?m)^APP_KEY=[^\r\n]*', "APP_KEY=$key"))
        Write-Host '   만들었습니다. ( .env 를 사무실 보관함에도 복사해 두세요 )'
    }

    Write-Step '4/5 MES 띄우기'
    Switch-Version $version
    Grant-DbFamily

    Write-Step '5/5 DB 만들기 · 처음 데이터'
    Invoke-Artisan migrate --force
    Assert-Ok 'DB 를 만들지 못했습니다.'
    Invoke-Artisan db:seed --force
    Assert-Ok '처음 데이터를 넣지 못했습니다.'
    Save-State $version '' '' $false
    Write-History "설치  $version"
    Write-Host "`n설치 완료 : $version   접속 주소 $(Get-EnvValue 'APP_URL')" -ForegroundColor Green
    Write-Host '로그인한 뒤 처음 관리자 비밀번호를 꼭 바꾸세요.'
    exit 0
} catch {
    Write-Host "`n[중단] $($_.Exception.Message)" -ForegroundColor Red
    exit 1
}
