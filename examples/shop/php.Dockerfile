# One image for the shop, the receiver and the end-to-end test. The build context is
# the repository root, so the package is installed from this checkout.
FROM php:8.4-cli-alpine AS app
RUN apk add --no-cache postgresql-libs \
    && apk add --no-cache --virtual .build postgresql-dev \
    && docker-php-ext-install pdo_pgsql \
    && apk del .build
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY composer.json /package/composer.json
COPY src /package/src
COPY examples/shop/composer.json /app/composer.json
WORKDIR /app
RUN composer install --no-dev --no-progress --no-interaction
COPY examples/shop /app

# The end-to-end test also runs the relay's CLI, as an operator would, to rotate a secret.
FROM app AS e2e
COPY --from=relay /webhook-outbox-relay /usr/local/bin/webhook-outbox-relay
