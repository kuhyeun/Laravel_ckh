#!/bin/bash
# 운영 시작 스크립트 ( 12-07 · docs/운영배포-가이드.md 4단계 ) — 운영 이미지에만 들어간다 · 개발은 docker-entrypoint.sh
#   migrate · seed 는 하지 않는다 ( install · update 스크립트가 백업 뒤에 한다 )
set -e

cd /var/www/html

# 웹 서버가 아닌 명령( 예 : docker run --rm mes-app:current php artisan key:generate --show )은 그대로 실행
if [ "$1" != "apache2-foreground" ]; then
    exec "$@"
fi

# 1. 꼭 있어야 하는 설정 — .env 는 파일이 아니라 환경 값으로 들어온다 ( compose env_file )
for k in APP_KEY DB_HOST DB_DATABASE DB_USERNAME DB_PASSWORD; do
    if [ -z "${!k}" ]; then
        echo "[entrypoint] .env 에 ${k} 값이 없습니다. 채운 뒤 docker compose up -d 를 다시 하세요." >&2
        exit 1
    fi
done

# 2. 업체 서버 폴더로 연결되는 곳 — 처음에는 비어 있다
mkdir -p storage/app/public storage/app/private storage/logs
chown www-data:www-data storage/app storage/app/public storage/app/private storage/logs 2>/dev/null || true

# 3. 설정 · 주소 · 화면 틀을 미리 만들어 둔다 — www-data 로 ( root 면 로그 · 캐시 파일을 앱이 못 쓴다 )
#    실패하면 여기서 멈춘다 ( docker compose logs app 에 원인 )
su -s /bin/bash -p www-data -c 'php artisan optimize'

echo "[entrypoint] 준비 완료. 웹 서버( Apache ) 시작."
exec "$@"
