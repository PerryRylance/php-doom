# Builds the PHP-DOOM translation environment: PHP 8.5, a pinned clang, and the
# AST dumps for the (patched) linuxdoom source, targeting i386 (see docs/CONVENTIONS.md).
#
# Prerequisite: the linuxdoom submodule must be checked out in the build context,
# because a Docker build has no .git to clone it with:
#
#     git submodule update --init --recursive
#     docker build -t php-doom .
#     docker run --rm -it php-doom
#
# Ubuntu 24.04 is used because its clang-18 is the version the AST pipeline was
# developed against. The JSON AST format changes between clang releases, so bump
# CLANG_VERSION deliberately, not by accident.

FROM ubuntu:24.04

ARG CLANG_VERSION=18
ARG PHP_VERSION=8.5

ENV DEBIAN_FRONTEND=noninteractive \
    CLANG=clang-${CLANG_VERSION}

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ca-certificates curl git gnupg patch unzip software-properties-common \
    && add-apt-repository -y ppa:ondrej/php \
    && apt-get update \
    && apt-get install -y --no-install-recommends \
        php${PHP_VERSION}-cli php${PHP_VERSION}-xml php${PHP_VERSION}-mbstring php${PHP_VERSION}-intl \
        clang-${CLANG_VERSION} \
        gcc-multilib \
        libx11-dev libxext-dev \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

# Dependencies first, so source edits don't bust the composer layer
COPY composer.json composer.lock ./
# NB: remorhaz/php-json-path (and its unilex/ucd deps) only declare support for PHP 8.1-8.3.
# They run fine on 8.5, so the php platform requirement is ignored for now. These libraries
# are slated for removal (see docs/WORKING-PLAN.md), at which point this flag can go.
RUN composer install --no-interaction --no-scripts --no-autoloader --ignore-platform-req=php

COPY . .
RUN composer dump-autoload --no-interaction

# Fail early, and clearly, if the submodule was not checked out
RUN test -f external/doom/linuxdoom-1.10/doomdef.h \
    || (echo "linuxdoom submodule missing: run 'git submodule update --init --recursive' before building" >&2; exit 1)

RUN bash scripts/prep-doom.sh \
    && bash scripts/generate-asts.sh

CMD ["php", "build.php"]
