FROM php:8.5-apache-bookworm AS build
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
RUN apt-get update && apt-get install -y --no-install-recommends libseccomp-dev unzip \
    && rm -rf /var/lib/apt/lists/*
WORKDIR /app
COPY composer.json ./
COPY src ./src
RUN composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
COPY web/deploy/worker-network.c /tmp/worker-network.c
RUN cc -Wall -Wextra -Werror -O2 /tmp/worker-network.c -lseccomp -o /tmp/phpry-worker

FROM php:8.5-apache-bookworm
RUN apt-get update && apt-get install -y --no-install-recommends libseccomp2 \
    && rm -rf /var/lib/apt/lists/* \
    && printf 'Listen 8080\n' > /etc/apache2/ports.conf \
    && a2dissite 000-default \
    && install -d -o www-data -g www-data /var/run/apache2 /var/lock/apache2
COPY web/deploy/apache.conf /etc/apache2/sites-available/phpry.conf
RUN a2ensite phpry \
    && printf 'output_buffering=0\nzlib.output_compression=0\ndisplay_errors=0\n' > /usr/local/etc/php/conf.d/phpry.ini
WORKDIR /app
COPY --from=build /app/src ./src
COPY --from=build /app/vendor ./vendor
COPY --from=build /tmp/phpry-worker /usr/local/bin/phpry-worker
COPY web/worker.php web/analyze-source.php web/report.php ./web/
COPY web/public/analyze.php ./web/public/analyze.php
RUN printf 'ok\n' > /app/web/public/health.txt
ENV PHPRY_WORKER_LAUNCHER=/usr/local/bin/phpry-worker
USER www-data
EXPOSE 8080
