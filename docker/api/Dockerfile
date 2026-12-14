FROM php:8.4-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev libonig-dev \
    && docker-php-ext-install pdo_pgsql \
    && if ! php -m | grep -qi '^mbstring$'; then docker-php-ext-install mbstring; fi \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app

COPY docker/api/php.ini /usr/local/etc/php/conf.d/enrolment-sync.ini
COPY bin ./bin
COPY public ./public
COPY src ./src
COPY tests ./tests
COPY sample ./sample
COPY schema.sql ./
COPY README.md DECISIONS.md AI_USAGE.md ./

RUN mkdir -p storage/imports storage/mcp \
    && chmod +x bin/sync bin/mcp-server

ENV APP_TIMEZONE=Pacific/Auckland
EXPOSE 8080

# create-schema is idempotent, so `docker compose up` is a one-step start.
CMD ["sh", "-c", "php bin/sync create-schema && exec php -S 0.0.0.0:8080 -t public public/router.php"]
