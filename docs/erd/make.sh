#!/usr/bin/env bash
# MES DB ERD 다시 만들기 — docs/erd/README.md
#   bash docs/erd/make.sh   ( Git Bash 또는 WSL · 컨테이너 laravel_php 가 떠 있어야 한다 · python 3 — python3 / python / py 중 있는 것 )
#   결과 : docs/erd/erd.html ( 스키마 JSON 은 만들고 지운다 )
set -e
DIR="$(cd "$(dirname "$0")" && { pwd -W 2>/dev/null || pwd; })"   # Git Bash 면 C:/… ( docker cp 용 )
C=laravel_php
# python 찾기 ( WSL · 리눅스는 python3 · 윈도는 python 또는 py ) — 없으면 시작 전에 멈춘다
PY=""
for p in python3 python py; do
    if command -v "$p" >/dev/null 2>&1 && "$p" -c 'import sys; sys.exit(0 if sys.version_info[0] == 3 else 1)' >/dev/null 2>&1; then PY="$p"; break; fi
done
if [ -z "$PY" ]; then echo "python 3 이 없습니다. ( WSL : sudo apt install python3 )" >&2; exit 1; fi
trap 'rm -f "$DIR/.schema.json"' EXIT   # 중간에 멈춰도 스키마 JSON 은 지운다
export MSYS_NO_PATHCONV=1   # Git Bash 가 컨테이너 경로( /tmp )를 윈도 경로로 바꾸지 않게

docker cp "$DIR/dump_schema.php" "$C:/tmp/erd_dump.php"
docker exec -u www-data -e HOME=/tmp "$C" php artisan tinker --execute="require '/tmp/erd_dump.php';"
docker cp "$C:/tmp/erd_schema.json" "$DIR/.schema.json"
docker exec "$C" rm -f /tmp/erd_dump.php /tmp/erd_schema.json

"$PY" "$DIR/erd_gen.py" "$DIR/.schema.json" "$DIR/erd.html"
echo "→ $DIR/erd.html"
