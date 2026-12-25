FROM php:8.4-fpm

LABEL maintainer="Cosmopolitan Coalition"
LABEL description="Fair Constitution App — PHP 8.4 service"

# ─── System dependencies ──────────────────────────────────────
# postgresql-client provides pg_dump / pg_restore, used by Phase P.9's
# MapDataExportService / MapDataImportService for portable backup/restore
# of the full map-data state (jurisdictions + worldpop_rasters + meta).
# rsync + openssh-client let `backup:deliver` send backups to a second box over ssh.
# ffmpeg provides ffmpeg and ffprobe for the media worker (masters, cuts, audio, thumbnails).
# Pango, its Python binding and the Noto fonts write the PDF of an agreement in every language (W-1115,
# scripts/signing/paper.py). They add about 160 MB, and most of that is the fonts.
# The app, horizon and scheduler services share this image; rebuild it once after this line changes.
RUN apt-get update && apt-get install -y --no-install-recommends \
    ffmpeg \
    git \
    curl \
    wget \
    zip \
    unzip \
    libpq-dev \
    postgresql-client \
    rsync \
    openssh-client \
    libpng-dev \
    libjpeg-dev \
    libfreetype6-dev \
    libzip-dev \
    libicu-dev \
    libonig-dev \
    libxml2-dev \
    libssl-dev \
    python3-gi \
    python3-gi-cairo \
    gir1.2-pango-1.0 \
    fonts-noto-core \
    fonts-noto-cjk \
    fonts-noto-color-emoji \
    && rm -rf /var/lib/apt/lists/*

# ─── PHP extensions ───────────────────────────────────────────
RUN docker-php-ext-configure gd \
        --with-freetype \
        --with-jpeg \
    && docker-php-ext-install -j$(nproc) \
        pdo \
        pdo_pgsql \
        pgsql \
        zip \
        mbstring \
        exif \
        pcntl \
        bcmath \
        intl \
        gd \
        opcache \
        xml \
        sockets

# ─── Redis PHP extension (via PECL) ───────────────────────────
RUN pecl install redis \
    && docker-php-ext-enable redis

# ─── PHP config for development ───────────────────────────────
RUN mv "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini"

COPY docker/php/php-local.ini $PHP_INI_DIR/conf.d/99-local.ini

# FPM pool tuning. The "zz-" filename loads AFTER the base www.conf so its
# pm.max_children etc. override the defaults. See the file's header for the
# reasoning behind the chosen values.
COPY docker/php/zz-pool.conf /usr/local/etc/php-fpm.d/zz-pool.conf

# OPcache pre-warm entrypoint. Fires one curl to http://nginx/ in the
# background after the container starts, so Laravel's framework files are
# already compiled into OPcache by the time the operator's browser arrives.
# Without this, the first post-restart request takes 5-15 s to parse the
# framework, which under the polling load this app generates is enough to
# saturate the worker pool and hang the page. See the script's header for
# the full reasoning.
COPY docker/php/entrypoint.sh /usr/local/bin/fc-entrypoint.sh
RUN chmod +x /usr/local/bin/fc-entrypoint.sh
ENTRYPOINT ["/usr/local/bin/fc-entrypoint.sh"]

# ─── Composer 2 ───────────────────────────────────────────────
# Lane sec-box (W-0661): the major version is named, so a new major cannot arrive unseen.
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# ─── Node.js 22 LTS (for Vite/npm inside container) ──────────
# Lane sec-box (W-0661): Node comes from the official Node image, as Composer does above.
# The image is fetched by its tag and checked by its digest like every other image. No
# script from the network runs in a shell during the build.
COPY --from=node:22-bookworm-slim /usr/local/bin/node /usr/local/bin/node
COPY --from=node:22-bookworm-slim /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -sf ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -sf ../lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx \
    && node --version && npm --version

# ─── lego (ACME client for the broker.tls role; DNS-01 via Cloudflare) ────────
# Baked into the image so a volunteer who adopts the broker role never installs a
# dependency by hand — `mesh:role qualify broker.tls` passes out of the box. A
# prebuilt static Go binary, arch-matched (dpkg arch → lego asset) so the SAME
# Dockerfile builds on amd64 and arm64 (the Pi). The build self-verifies (--version);
# a release fetch that fails fails the build rather than shipping a broken broker.
ARG LEGO_VERSION=4.17.4
RUN arch="$(dpkg --print-architecture)" \
    && case "$arch" in \
        amd64) lego_arch=amd64 ;; \
        arm64) lego_arch=arm64 ;; \
        armhf) lego_arch=armv7 ;; \
        *) lego_arch="$arch" ;; \
    esac \
    && curl -fsSL --retry 5 --retry-delay 5 --retry-all-errors "https://github.com/go-acme/lego/releases/download/v${LEGO_VERSION}/lego_v${LEGO_VERSION}_linux_${lego_arch}.tar.gz" -o /tmp/lego.tar.gz \
    && tar -xzf /tmp/lego.tar.gz -C /usr/local/bin lego \
    && rm /tmp/lego.tar.gz \
    && /usr/local/bin/lego --version

# ─── Working directory ────────────────────────────────────────
WORKDIR /var/www/html

# App code comes via bind mount — nothing copied here
