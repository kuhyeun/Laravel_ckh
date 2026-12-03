# 개발 환경 nginx → Apache 전환 가이드

> 작성 2026-12-03 · 대상 : 이 저장소( `smart-mes` )를 받아 로컬 Docker 로 개발하는 개발부 전원
> 상태 : **작성자 PC 전환 완료 ( 2026-12-03 )** — 커밋 · push 뒤 팀원은 그 커밋을 받아 [4. 팀원 전환 방법](#4-팀원-전환-방법-pull-받은-뒤) 만 따라 하면 된다.

---

## 1. 요약

| | 지금 | 바꾼 뒤 |
|---|---|---|
| 웹 서버 | nginx 컨테이너( `laravel_nginx` ) | **없음** — PHP 컨테이너 안의 Apache |
| PHP | php-fpm 컨테이너( `laravel_php` ) | **php-apache** 컨테이너( 이름은 그대로 `laravel_php` ) |
| 컨테이너 | mysql · php · nginx ( 3개 ) | mysql · php ( **2개** ) |
| 접속 주소 | http://localhost:8080 | **그대로** http://localhost:8080 |
| DB 접속 | 127.0.0.1:3305 | **그대로** |
| Vite | 호스트에서 `npm run dev` | **그대로** |

**왜 바꾸나**
- nginx 취약점 소식으로 웹 서버를 Apache 로 통일하기로 함
- 운영 배포( 이미지 방식 )에서 웹 서버 · PHP 가 이미지 **하나**로 끝나 배포 · 되돌리기가 단순해진다
- 개발 · 운영을 같은 구성으로 맞춘다

**코드( PHP · Vue )는 바뀌지 않는다.** 바뀌는 것은 Docker 설정 파일뿐이다.

---

## 2. 바뀌는 파일

| 파일 | 변경 |
|---|---|
| `Dockerfile` | 기본 이미지 `php:8.2-fpm` → `php:8.2-apache` · `mod_rewrite` · `mod_headers` 켜기 · 웹 루트 `public` · 실행 명령 `apache2-foreground` |
| `.dockerignore` ( **새 파일** ) | 이미지 빌드에 `apache/` · `docker-entrypoint.sh` 만 보낸다 ( 전에는 프로젝트 전체 — mysql-data · node_modules 수백 MB — 를 보내 빌드가 느렸다 ) |
| `apache/000-default.conf` ( **새 파일** ) | 사이트 설정 — 웹 루트 `/var/www/html/public` · `.htaccess` 허용 · 업로드 한도 60MB · 서버 버전 숨김 |
| `docker-compose.yml` | `nginx` 서비스 삭제 · `php` 서비스에 포트 `8080:80` · Apache 설정 파일 연결 |
| `nginx/` 폴더 | 삭제 |
| `docker-entrypoint.sh` | 거의 그대로 ( 마지막 `exec "$@"` 가 Apache 를 띄운다 ) |
| `DOCKER.md` · `docs/자주-묻는-질문.md` · `AttachmentService` 주석 | nginx 언급 → Apache |

### 바뀌지 않는 것

- `src/.env` — **수정할 것 없음** ( DB_HOST=mysql 그대로 )
- `mysql-data/` — DB 데이터 그대로 ( 바인드 폴더라 컨테이너를 지워도 남는다 )
- `php/uploads.ini` · `php/security.ini` — 같은 경로( `/usr/local/etc/php/conf.d/` )로 그대로 연결
- `src/public/.htaccess` — Laravel 기본 파일이 이미 있다 ( Apache 가 이걸로 주소를 `index.php` 로 넘긴다 )
- `docker exec laravel_php php artisan …` 같은 명령 — 컨테이너 이름이 같아 **그대로**
- 실행 계정 `www-data` — php-fpm 과 같다 ( storage 권한 그대로 )

---

## 3. 작업 순서 ( 작성자 PC — 이 순서로 한 단계씩 진행 · 확인 )

> 각 단계 끝의 **확인** 을 통과해야 다음 단계로 간다. 막히면 [6. 문제 해결](#6-문제-해결).

### 단계 0. 준비

```bash
git status                      # 커밋 안 한 작업 확인 ( 필요하면 커밋 · stash )
docker compose ps               # mysql_8_laravel · laravel_php · laravel_nginx 가 떠 있는지
```

- **DB 백업** ( 만약을 위해 ) — **저장소 밖**에 둔다 ( 실제 데이터라 git 에 올라가면 안 된다 )
  ```bash
  mkdir -p ../mes_backup
  docker exec mysql_8_laravel sh -c "mysqldump -uroot -p123456 --single-transaction --routines --triggers --default-character-set=utf8mb4 laravel 2>/dev/null" > ../mes_backup/backup_before_apache.sql
  ```
- **확인** : 파일 크기가 0 이 아니고 · 마지막 줄이 `-- Dump completed on …` · `CREATE TABLE` 수가 DB 테이블 수와 같음
- ( 작성자 PC 12-03 : `Desktop/mes_backup/backup_before_apache_20261203.sql` 3.3MB · 105 테이블 · 완료 )

### 단계 1. Apache 설정 파일 만들기 — `apache/000-default.conf`

- 웹 루트 `/var/www/html/public` · `AllowOverride All`( `.htaccess` 사용 ) · `Require all granted`
- 업로드 한도 `LimitRequestBody 62914560` ( 60MB — nginx `client_max_body_size 60m` 과 같게 · PHP `post_max_size 60M` 과 맞춤 )
- 서버 정보 숨김 `ServerTokens Prod` · `ServerSignature Off`
- 오류 · 접근 로그는 Docker 로그로 ( `docker compose logs php` 로 본다 )
- **확인** : `docker run --rm -v ./apache/000-default.conf:/etc/apache2/sites-available/000-default.conf:ro php:8.2-apache apache2ctl configtest` → `Syntax OK` ( 파일만 만든 상태 — 아직 아무것도 바뀌지 않음 )
- ( 작성자 PC 12-03 : Syntax OK · Apache 2.4.71 · PHP 8.2.36 )

### 단계 2. `Dockerfile` 바꾸기

- `FROM php:8.2-apache` ( 버전은 고정해서 쓴다 — 보안 패치가 나오면 태그를 올린다 )
- PHP 확장 설치는 지금과 같게( pdo_mysql · mbstring · exif · pcntl · bcmath · gd · opcache )
- `a2enmod rewrite headers`
- `apache/000-default.conf` 를 `/etc/apache2/sites-available/000-default.conf` 로
- Node.js 20 · Composer · entrypoint 는 그대로
- `CMD ["apache2-foreground"]`
- `.dockerignore` 새로 — 빌드에 필요한 두 가지만 보낸다
- **확인** : `docker build -t mes-apache-test .` 성공 → 그 이미지에서 PHP 확장 7개 · `rewrite` · `headers` 모듈 · `apache2ctl configtest` Syntax OK 확인 → `docker rmi mes-apache-test` ( 돌고 있는 컨테이너는 그대로 )
- ( 작성자 PC 12-03 : 기본 이미지 `php:8.2.36-apache` 고정 · 빌드 18초 · 모두 통과 )

### 단계 3. `docker-compose.yml` 바꾸기

- `nginx:` 서비스 통째로 삭제
- `php:` 서비스에 `ports: - "8080:80"` 추가
- ( 개발 중 설정을 바로 고칠 수 있게 ) `./apache/000-default.conf:/etc/apache2/sites-available/000-default.conf:ro` 연결
- 나머지( src · packages · ini 연결 · vendor · node_modules 볼륨 · mysql )는 그대로
- **확인** : `docker compose config` 가 오류 없이 설정을 출력 · 서비스가 `mysql` · `php` 둘 · php 에 `8080 → 80` · Apache 설정 연결이 보임
- ( 작성자 PC 12-03 : 통과 · 돌고 있는 컨테이너 3개는 그대로 — 단계 4 에서 바뀐다 )

### 단계 4. 다시 빌드하고 띄우기

```bash
docker compose down --remove-orphans       # ⚠ -v 는 붙이지 않는다 ( vendor · node_modules 볼륨이 지워져 다시 설치하게 됨 )
docker compose up -d --build --remove-orphans
docker compose logs -f php                 # "[entrypoint] 준비 완료" 뒤 Apache 시작 줄이 나오면 Ctrl+C
```

- `--remove-orphans` : 이제 compose 에 없는 `laravel_nginx` 컨테이너를 같이 지운다
- 첫 빌드는 기본 이미지를 새로 받아 몇 분 걸린다
- **확인**
  - `docker compose ps` → `mysql_8_laravel` · `laravel_php` 둘만 · `laravel_php` 에 `0.0.0.0:8080->80/tcp`
  - `curl -I http://localhost:8080/user/login` → `HTTP/1.1 200 OK` · 응답 머리에 `Server: Apache` ( 버전 번호 없이 )
- 처음 띄울 때 **composer install 이 한 번 돈다** ( 새 컨테이너라 vendor 볼륨이 새로 생김 · 1분 안팎 ) — 로그에 `ERROR The [public/storage] link already exists.` 가 보여도 괜찮다( 이미 있는 링크 )
- ( 작성자 PC 12-03 : 컨테이너 2개 · `Server: Apache` · `X-Request-Id` 있음 · 빌드 파일 200 · 없는 주소 → Laravel 로 넘어감 · 폴더 목록 403 · 로그인 · 화면 4개 · F5 · 로고 · 직인 그림 정상 · 오류 응답 없음 )

### 단계 5. 동작 확인 ( 아래 [5. 확인 목록](#5-확인-목록) 전부 )

- ( 작성자 PC 12-03 결과 ) 1 로그인 ✅ · 2 화면 이동 · F5 ✅ · 3 목록 ✅ · 4 / 5 Vite 켠 상태 화면 정상 · 꺼도 `public/build` 200 ✅ · 6 첨부 40MB 올리기 1.4초 · 받기 같은 크기 · 지우기 ✅ · 7 로고 · 직인 ✅ · 8 엑셀( 수주목록 xlsx ) ✅ · 9 스캔 풀이( OP-2-E ) · `/go/op/2` → 공정실적관리 ✅ · 10 X-Request-Id ✅ · 11 sql.log 계속 쌓임 ✅ · 12 `artisan about`( Laravel 12.73 · PHP 8.2.36 ) ✅
- 업로드 한도 : 64MB 를 보내면 Apache 가 **413** 을 바로 돌려준다 ( `LimitRequestBody` 동작 ) — 화면( 첨부 )은 50MB 넘는 파일을 보내기 전에 막고 413 이면 「파일이 너무 큽니다」
  - 참고 : mod_php 특성상 413 본문 뒤에 Laravel 오류 화면이 붙어 나온다( 개발 `APP_DEBUG=true` 일 때만 길다 · 상태는 413 그대로 · 처리는 되지 않음 ) — 운영( `APP_DEBUG=false` )에서는 짧은 문구

### 단계 6. 정리 · 문서

- ( 작성자 PC 12-03 : nginx/ 삭제 · entrypoint 글 「웹 서버( Apache ) 시작」 · DOCKER.md · README · 자주-묻는-질문 · 진행상황-인수인계 · repo_분리_가이드 · php/uploads.ini · AttachmentService 주석 · DOCKER.md / README 맨 위에 전환 안내 · 캐시 없이 빌드 148초 통과 )

- `nginx/` 폴더 삭제
- `DOCKER.md` 접속 표 · `docs/자주-묻는-질문.md`( APP_URL · 첨부 한도 ) · `AttachmentService` 주석의 nginx → Apache
- 이 문서 상태를 **완료** 로
- 커밋 · push → 팀에 공지 ( 아래 4절 링크 )

---

## 4. 팀원 전환 방법 ( pull 받은 뒤 )

> 작성자가 push 하고 공지한 뒤에 한다. **각자 한 번만** 하면 된다.

### 4-1. 순서

```bash
# 1. 내 작업 정리 ( 커밋하거나 잠시 넣어 두기 )
git status
git stash            # 커밋하지 않을 거라면

# 2. 최신 받기
git pull

# 3. 옛 컨테이너 내리고 새로 빌드
docker compose down --remove-orphans
docker compose up -d --build --remove-orphans

# 4. 준비될 때까지 로그 보기 ( "준비 완료" 가 나오면 Ctrl+C )
docker compose logs -f php

# 5. 넣어 둔 작업 되돌리기
git stash pop
```

### 4-2. 확인

- 브라우저 http://localhost:8080 → 로그인 → 아무 화면이나 열어 보기
- `docker compose ps` 에 `laravel_nginx` 가 **없어야** 한다

### 4-3. 꼭 지킬 것

- **`docker compose down -v` 를 쓰지 않는다.** `-v` 는 vendor · node_modules 볼륨을 지운다 ( DB 는 `mysql-data/` 폴더라 남지만, 습관이 되면 운영에서 사고가 난다 )
- **`.env` 는 고치지 않아도 된다.** 혹시 `APP_URL` 에 포트를 따로 적어 두었어도 8080 그대로다
- **Vite** 는 전과 같다 — `cd src && npm run dev` ( 끄고 볼 땐 `npm run dev:off` 또는 빌드 )
- 다른 프로그램이 8080 을 쓰고 있으면 [6. 문제 해결](#6-문제-해결) 「포트가 이미 사용 중」

---

## 5. 확인 목록

| # | 확인 | 방법 | 기대 |
|---|---|---|---|
| 1 | 로그인 | http://localhost:8080 | 로그인 · 대시보드 |
| 2 | 화면 이동 | 메뉴 몇 개 · 새로고침( F5 ) | 404 없음 ( 주소 넘기기 = `.htaccess` 동작 ) |
| 3 | 목록 · 저장 | 아무 화면에서 조회 · 저장 1건 | 정상 · 토스트 |
| 4 | 빌드된 화면 | `npm run dev` 끈 상태로 새로고침 | 하얀 화면 없음 ( `public/build` 서빙 ) |
| 5 | Vite | `npm run dev` 켜고 화면 수정 | 바로 반영 |
| 6 | 첨부 업로드 | 품목 · 거래처 첨부 탭에 큰 파일( 40MB 안팎 ) | 올라감 · 내려받기 됨 |
| 7 | 회사 로고 · 직인 | 기준정보 > 자사정보 | 그림이 보임 ( `/storage` 링크 ) |
| 8 | 엑셀 내려받기 | 아무 목록 [엑셀] | 파일 받아짐 |
| 9 | 바코드 스캔 이동 | 공정흐름표 QR · 바코드 | 해당 화면으로 이동 |
| 10 | 오류 번호 | ( 선택 ) 응답 머리 | `X-Request-Id: r-…` 있음 |
| 11 | 로그 | `src/storage/logs/날짜/sql.log` | 줄이 계속 쌓임 |
| 12 | artisan | `docker exec laravel_php php artisan about` | 정상 출력 |

---

## 6. 문제 해결

| 증상 | 원인 | 해결 |
|---|---|---|
| `localhost:8080` 이 응답 없이 계속 로딩 · `127.0.0.1:8080` 은 됨 | Docker Desktop 은 WSL2 위에서 돈다. Windows 의 `wslrelay`( WSL 포워더 )가 IPv6 localhost( `[::1]:8080` )를 Docker 내부 WSL 로 넘기는데, 컨테이너를 짧은 간격으로 여러 번 다시 만들면 이 길이 멈출 때가 있다 ( 작성자 PC 12-03 · DB 3305 는 정상이었음 ) — Docker Desktop 재시작 · Ubuntu 만 멈추기로는 안 풀렸다 ( wslrelay 는 WSL 프로세스라 그대로 남음 ) | ① PowerShell `wsl --shutdown` ( WSL 전체 · Docker 도 멈춤 ) ② `docker desktop restart` ( 또는 트레이 → Restart ) ③ 프로젝트 폴더에서 `docker compose up -d` — PC 재부팅도 같은 효과 · 급하면 `http://127.0.0.1:8080` · 확인 : `netstat -ano \| findstr :8080` 의 `[::1]:8080` PID( wslrelay )가 바뀌고 접속되면 해결 |
| `port is already allocated` ( 8080 ) | 옛 `laravel_nginx` 가 남아 있음 · 다른 프로그램이 8080 사용 | `docker rm -f laravel_nginx` 후 다시 `up` · 다른 프로그램이면 그 프로그램을 끄거나 compose 의 `8080:80` 앞 숫자를 바꿈( 그 경우 접속 주소도 바뀜 ) |
| 첫 화면은 되는데 다른 주소가 전부 404 | `mod_rewrite` 꺼짐 · `AllowOverride` 가 None | 단계 2 `a2enmod rewrite` · 단계 1 `AllowOverride All` 확인 후 `up -d --build` |
| 403 Forbidden | 웹 루트 · 폴더 허용 설정 | `000-default.conf` 의 `DocumentRoot` · `<Directory /var/www/html/public>` · `Require all granted` 확인 |
| 500 · 로그에 `Permission denied` ( storage ) | storage 를 root 로 만든 파일 | `docker exec laravel_php chown -R www-data:www-data storage bootstrap/cache` |
| 로그인 뒤 하얀 화면 | `public/hot` 이 남아 있는데 Vite 가 꺼져 있음 | `cd src && npm run dev:off` ( 또는 `npm run dev` 켜기 ) — nginx 때와 같음 |
| 첨부 업로드가 413 · 실패 | 한도 | `LimitRequestBody 62914560` · `php/uploads.ini` 확인 |
| `apache2: Could not reliably determine the server's fully qualified domain name` 경고 | 서버 이름 미설정 | 동작에는 영향 없음 ( 설정에 `ServerName localhost` 를 넣어 두면 사라진다 ) |
| 빌드가 `composer`·`npm` 단계에서 실패 | 네트워크 | 회사 네트워크 · 프록시 확인 후 다시 `--build` |

로그 보는 곳
- Apache · PHP 오류 : `docker compose logs php`
- 앱 로그 : `src/storage/logs/날짜/` ( `error.log` · `sql.log` · `app.log` )

---

## 7. 되돌리기 ( nginx 로 돌아가기 )

전환 커밋 바로 앞으로 돌아가 다시 빌드하면 된다. DB 는 그대로다.

```bash
git log --oneline -5                 # 전환 커밋 확인
git checkout <전환 직전 커밋> -- Dockerfile docker-compose.yml nginx
docker compose down --remove-orphans
docker compose up -d --build --remove-orphans
```

---

## 8. 참고 — 운영 배포와의 관계

- 운영 배포( 이미지 방식 · `docs/운영배포-가이드.md` 예정 )도 같은 `php:8.2-apache` 를 쓴다
  - 운영은 코드 · vendor · 빌드된 화면을 **이미지 안에** 넣고, `.env` · storage 만 바깥 폴더로 연결
  - 개발은 지금처럼 `src` · `packages` 를 연결( 고치면 바로 반영 )
- Apache 보안 패치 : 기본 이미지 태그를 고정해 두고, 패치가 나오면 태그를 올려 다시 빌드한다 ( 개발 · 운영 같이 )
