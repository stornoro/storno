# ── Stage 1: Composer dependencies ───────────────────────────────
FROM php:8.2-cli-alpine AS vendor
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
RUN apk add --no-cache git unzip

WORKDIR /app
COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --ignore-platform-reqs

COPY . .
RUN composer dump-autoload --optimize

# ── Stage 2: Compile unified Java service ────────────────────────
# eclipse-temurin:17-jdk-alpine is published amd64-only — switching to
# alpine:3.19 + apk's openjdk17 package, which is built for amd64 + arm64.
# Same Alpine family as every other stage, so cross-stage glibc / musl
# compatibility is preserved. javac/java come from /usr/lib/jvm.
FROM alpine:3.19 AS java-build
RUN apk add --no-cache openjdk17 curl

WORKDIR /build
COPY resources/validator/ROeFacturaValidator.jar validator/
COPY tools/pdf-generator/dist/ pdf/dist/
COPY tools/signature-verifier/verifsignature.jar signature/
COPY tools/duk-integrator/ duk-src/
COPY tools/java-services/JavaServiceServer.java .

# ANAF's DUKIntegrator toolchain (core jars + one validator/pdf jar pair per form)
# is downloaded from ANAF's own manifest so production validates declarations
# exactly like the ANAF portal. The build fails when ANAF cannot be reached:
# a backend without validators would silently accept broken declarations.
# Set DUK_JARS_OPTIONAL=1 to build without them (dev only).
ARG DUK_JARS_OPTIONAL=0
RUN mkdir -p duk && (cp duk-src/*.jar duk/ 2>/dev/null || true) \
    && for attempt in 1 2 3; do \
         DUK_JARS_DIR=/build/duk sh duk-src/update-jars.sh && break; \
         rc=$?; [ "$rc" -eq 3 ] && break; \
         echo "update-jars attempt $attempt failed (rc=$rc)"; sleep 10; \
       done; \
    ls duk/DUKIntegrator.jar duk/DecValidation.jar >/dev/null 2>&1 \
      || { [ "$DUK_JARS_OPTIONAL" = "1" ] && echo "WARNING: building without DUK validators"; } \
      || { echo "ERROR: DUKIntegrator jars missing"; exit 1; }

RUN javac -cp "validator/ROeFacturaValidator.jar:pdf/dist/generareFactura.jar:pdf/dist/lib/*:pdf/dist/:signature/verifsignature.jar:duk/*" \
    JavaServiceServer.java

# ── Stage 3: wkhtmltopdf (pre-built for Alpine) ──────────────────
FROM surnet/alpine-wkhtmltopdf:3.20.3-0.12.6-small AS wkhtmltopdf

# ── Stage 4: Production image ────────────────────────────────────
FROM php:8.2-fpm-alpine AS runtime

# System deps
RUN apk add --no-cache \
    nginx \
    supervisor \
    bash \
    icu-libs \
    libzip \
    libpng \
    libjpeg-turbo \
    freetype \
    oniguruma \
    openjdk17-jre \
    poppler-utils \
    curl \
    fontconfig \
    ttf-freefont \
    libstdc++ \
    libx11 \
    libxrender \
    libxext \
    && apk add --no-cache --virtual .build-deps \
    icu-dev \
    libzip-dev \
    libpng-dev \
    libjpeg-turbo-dev \
    freetype-dev \
    oniguruma-dev \
    linux-headers \
    $PHPIZE_DEPS \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) \
    pdo_mysql \
    intl \
    opcache \
    zip \
    gd \
    mbstring \
    bcmath \
    sockets \
    && pecl install redis apcu \
    && docker-php-ext-enable redis apcu \
    && apk del .build-deps

# wkhtmltopdf binary (for HTML→PDF via KnpSnappy)
COPY --from=wkhtmltopdf /bin/wkhtmltopdf /usr/bin/wkhtmltopdf

# PHP config
RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY deploy/docker/php.ini /usr/local/etc/php/conf.d/99-storno.ini
COPY deploy/docker/php-fpm.conf /usr/local/etc/php-fpm.d/zz-storno.conf
COPY deploy/docker/nginx.conf /etc/nginx/http.d/default.conf
COPY deploy/docker/supervisord.conf /etc/supervisord.conf
COPY deploy/docker/entrypoint.sh /entrypoint.sh
COPY deploy/docker/run-worker.sh /usr/local/bin/run-worker.sh
RUN chmod +x /entrypoint.sh /usr/local/bin/run-worker.sh

WORKDIR /app

# Copy app + vendor
COPY --from=vendor /app .

# Copy compiled unified Java service
COPY --from=java-build /build/JavaServiceServer*.class tools/java-services/
# Copy DUK Integrator JARs (may be empty if not yet downloaded)
COPY --from=java-build /build/duk/ tools/duk-integrator/

# Copy .env.example as .env defaults — Symfony needs all vars declared.
# Real values come from Docker environment and override these.
COPY .env.example .env
RUN sed -i 's/^APP_ENV=.*/APP_ENV=prod/' .env

# Ensure PHP-FPM (www-data) can read the app
RUN mkdir -p var/cache var/log var/jwt config/jwt storage tools/pdf-generator/tmp \
    && chown -R www-data:www-data var config/jwt storage tools/pdf-generator/tmp \
    && chmod -R o+r . \
    && find . -type d -exec chmod o+x {} \;

EXPOSE 80

ENTRYPOINT ["/entrypoint.sh"]
CMD ["/usr/bin/supervisord", "-c", "/etc/supervisord.conf"]
