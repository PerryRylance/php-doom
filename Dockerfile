# Builds the PHP-DOOM translation environment: PHP 8.5, a pinned clang, and the
# AST dumps for the (patched) linuxdoom source, targeting i386 (see docs/CONVENTIONS.md).
#
# Prerequisite: the linuxdoom submodule must be checked out in the build context,
# because a Docker build has no .git to clone it with:
#
#     git submodule update --init --recursive
#     docker build -t php-doom .
#
# To play, the game needs an X server to show itself on (yours: see docs/PLAYING.md for Windows, macOS and Linux). Your own DOOM.WAD is
# yours to supply and is never in the image; mount it. With none mounted, the game plays the shareware episode that the build fetched
# (see below). For example, with an X server on the host listening for TCP:
#
#     docker run --rm -e DISPLAY=host.docker.internal:0 -v "$PWD/DOOM.WAD:/app/DOOM.WAD:ro" php-doom
#     docker run --rm -e DISPLAY=host.docker.internal:0 php-doom
#
# Anything else is run by naming it: docker run --rm php-doom composer check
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
        php${PHP_VERSION}-cli php${PHP_VERSION}-xml php${PHP_VERSION}-mbstring \
        clang-${CLANG_VERSION} \
        gcc-multilib \
        libx11-dev libxext-dev \
        xvfb \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# OPcache and the JIT for the CLI, which PHP has off: about twice the speed (see the file for what it is and why)
COPY docker/php-doom.ini /etc/php/${PHP_VERSION}/cli/conf.d/99-php-doom.ini

WORKDIR /app

# Dependencies first, so source edits don't bust the composer layer
COPY composer.json composer.lock ./
RUN composer install --no-interaction --no-scripts --no-autoloader

COPY . .
RUN composer dump-autoload --no-interaction

# Fail early, and clearly, if the submodule was not checked out
RUN test -f external/doom/linuxdoom-1.10/doomdef.h \
    || (echo "linuxdoom submodule missing: run 'git submodule update --init --recursive' before building" >&2; exit 1)

RUN bash scripts/prep-doom.sh \
    && bash scripts/generate-asts.sh

# The game itself: translated from those ASTs, so that starting it is instant. (It needs no WAD to be built, only to be played.)
RUN composer build

# The shareware IWAD (Doom v1.9, the first episode, free to share), for when no DOOM.WAD is mounted. It is downloaded here, and the
# build fails if it isn't exactly the file whose size and hashes are in the script.
RUN bash scripts/fetch-shareware.sh shareware

CMD ["php", "-d", "memory_limit=2G", "play.php", "--display"]
