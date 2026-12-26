#!/bin/sh
# Run Infection in a PHP 8.6 container with pcov (Infection needs PHP 8.3+),
# so nothing has to be installed on the host. Extra arguments go to Infection:
#   composer mutation -- --filter=class-policy.php
set -e
cd "$(dirname "$0")/.."
exec docker run --rm -v "$PWD":/app -w /app php:8.6-cli sh -c '
	set -e
	apt-get update -qq >/dev/null && apt-get install -y -qq unzip libzip-dev libonig-dev >/dev/null
	php -m | grep -qi mbstring || docker-php-ext-install -j"$(nproc)" mbstring >/dev/null 2>&1
	docker-php-ext-install -j"$(nproc)" zip >/dev/null 2>&1
	# PHP 8.6 images have no pecl, and the last pcov release predates 8.6.
	cd /tmp && curl -sSL https://github.com/krakjoe/pcov/archive/refs/heads/develop.tar.gz | tar xz
	cd pcov-develop && phpize >/dev/null && ./configure >/dev/null && make -j"$(nproc)" >/dev/null 2>&1 && make install >/dev/null
	docker-php-ext-enable pcov && cd /app
	curl -sSL -o /tmp/infection.phar https://github.com/infection/infection/releases/latest/download/infection.phar
	php -d memory_limit=2G /tmp/infection.phar --threads=max --no-progress --show-mutations=0 "$@"
' infection "$@"
