# 운영 이미지 ( 12-04 · docs/운영배포-가이드.md Part 1 ) — 배포할 때만 쓴다 · 개발은 루트 Dockerfile
#   빌드 : 프로젝트 루트에서  docker build -f deploy/Dockerfile -t mes-app:<버전> .
#          ( 제외 목록은 같은 폴더의 Dockerfile.dockerignore — 루트 .dockerignore 는 개발용 )
#   base → vendor( composer ) → assets( 화면 빌드 ) → production( mes-app )
#   새 PC 에서도 그대로 빌드되게 ( 기반 이미지는 Docker Hub 에서 받는다 ) · 버전 고정 — 보안 패치 때 태그를 올린다

# ---------- base : PHP 8.2 + Apache + 확장 ----------
FROM php:8.2.36-apache AS base
RUN apt-get update && apt-get install -y \
    git unzip zip libpng-dev libjpeg62-turbo-dev libwebp-dev libonig-dev libxml2-dev curl \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install pdo_mysql mbstring exif pcntl bcmath gd \
    && rm -rf /var/lib/apt/lists/*
RUN a2enmod rewrite headers deflate
#   운영 설정 ( 12-07 · 4단계 ) : PHP 는 php.ini-production 위에 production.ini 를 덮는다
COPY deploy/apache/000-default.prod.conf /etc/apache2/sites-available/000-default.conf
RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY deploy/php/production.ini /usr/local/etc/php/conf.d/zz-production.ini

# ---------- vendor : composer — vendor 만 남긴다 ----------
FROM base AS vendor
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
#   mes-core 는 경로 저장소( /var/www/packages/mes-core ) → 링크가 아니라 복사로 넣는다
ENV COMPOSER_MIRROR_PATH_REPOS=1 COMPOSER_ALLOW_SUPERUSER=1
COPY packages/mes-core /var/www/packages/mes-core
WORKDIR /var/www/html
COPY src/ ./
RUN composer install --no-dev --optimize-autoloader --no-interaction --no-progress

# ---------- assets : 화면 빌드 — public/build 만 남긴다 ----------
FROM node:20-bookworm AS assets
WORKDIR /app/src
COPY src/package.json src/package-lock.json ./
#   xlsx 대체( file:./vendor-stubs/xlsx )가 npm ci 때 있어야 한다 — 실제 연결은 vite.config.js 별칭이 맡는다 ( 12-04 )
COPY src/vendor-stubs ./vendor-stubs
RUN npm ci
COPY packages/mes-core /app/packages/mes-core
COPY src/ ./
#   tailwind 가 vendor 의 화면 파일( 페이지 나누기 )도 훑는다 — 개발 PC 와 같은 CSS 가 나오게
COPY --from=vendor /var/www/html/vendor ./vendor
RUN npm run build

# ---------- production : 코드 · vendor · 화면을 이미지 안에 — mes-app ----------
FROM base AS production
WORKDIR /var/www/html
COPY --from=vendor /var/www/html /var/www/html
COPY --from=assets /app/src/public/build /var/www/html/public/build
RUN mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views \
             storage/logs storage/app/public storage/app/private bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache     && ln -s /var/www/html/storage/app/public public/storage
#   시작 스크립트 ( 12-07 ) : 설정 확인 → 캐시 → Apache
COPY --chmod=755 deploy/docker-entrypoint.prod.sh /usr/local/bin/docker-entrypoint.prod.sh
ENTRYPOINT ["docker-entrypoint.prod.sh"]
CMD ["apache2-foreground"]
