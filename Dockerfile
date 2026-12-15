# PHP + Apache ( 12-03 · nginx + php-fpm 에서 바꿈 — docs/개발환경-Apache-전환-가이드.md )
#   버전 고정 : 팀 모두 같은 환경 · 보안 패치가 나오면 이 태그를 올리고 다시 빌드( docker compose up -d --build )
FROM php:8.2.36-apache

# 시스템 패키지 + PHP 확장 ( 전과 같음 — mbstring · opcache 는 기본 이미지에 들어 있다 )
RUN apt-get update && apt-get install -y \
    git unzip zip libpng-dev libjpeg62-turbo-dev libwebp-dev libonig-dev libxml2-dev curl \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install pdo_mysql mbstring exif pcntl bcmath gd \
    && rm -rf /var/lib/apt/lists/*

# Node.js 20.x · npm ( 전과 같음 )
RUN curl -fsSL https://deb.nodesource.com/setup_20.x | bash - \
    && apt-get install -y nodejs \
    && rm -rf /var/lib/apt/lists/*

# Composer ( 전과 같음 )
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Apache : 주소 넘기기( public/.htaccess ) · 응답 머리 모듈 켜기 + 사이트 설정 ( 웹 루트 public · 업로드 60MB · 버전 숨김 )
#   개발은 docker-compose.yml 이 같은 파일을 덮어 연결한다 ( 고치면 컨테이너 재시작만으로 반영 )
RUN a2enmod rewrite headers
COPY apache/000-default.conf /etc/apache2/sites-available/000-default.conf

# Entrypoint 스크립트 복사 ( 전과 같음 )
COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN chmod +x /usr/local/bin/docker-entrypoint.sh

ENTRYPOINT ["docker-entrypoint.sh"]
CMD ["apache2-foreground"]
