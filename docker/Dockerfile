FROM debian:bookworm-slim AS php-builder

ARG PHP_VERSION=8.3
ARG PHP_BINARIES_TAG=pm5-php-8.3-latest
ARG EXT_DATACHANNEL_REF=0.1.1

RUN apt-get update && apt-get install -y --no-install-recommends \
	autoconf \
	automake \
	build-essential \
	ca-certificates \
	cmake \
	curl \
	git \
	libssl-dev \
	libtool \
	ninja-build \
	pkg-config \
	xz-utils \
	&& rm -rf /var/lib/apt/lists/*

RUN mkdir -p /opt/php \
	&& curl -fsSL "https://github.com/altayofficial/PHP-Binaries/releases/download/${PHP_BINARIES_TAG}/PHP-${PHP_VERSION}-Linux-x86_64-PM5.tar.gz" \
	| tar -xz -C /opt/php --strip-components=2

RUN OLD_PREFIX=$(sed -n 's/^prefix="\([^"]*\)"/\1/p' /opt/php/bin/php-config) \
	&& sed -i "s|${OLD_PREFIX}|/opt/php|g" /opt/php/bin/php-config /opt/php/bin/phpize \
	&& EXT_DIR=$(find /opt/php/lib/php/extensions -maxdepth 1 -mindepth 1 -type d -name 'no-debug-zts-*' | head -n 1) \
	&& echo "extension_dir=\"${EXT_DIR}\"" >> /opt/php/bin/php.ini

RUN PHP_FULL_VERSION=$(/opt/php/bin/php-config --version) \
	&& mkdir -p /tmp/php-src \
	&& curl -fsSL "https://www.php.net/distributions/php-${PHP_FULL_VERSION}.tar.xz" \
		| tar -xJ -C /tmp/php-src --strip-components=1 \
	&& cd /tmp/php-src \
	&& ./configure --prefix=/opt/php --enable-zts --disable-all --disable-cgi --disable-phpdbg --enable-cli \
	&& make install-headers \
	&& rm -rf /tmp/php-src

RUN git clone --depth 1 --branch "${EXT_DATACHANNEL_REF}" --recurse-submodules --shallow-submodules \
	https://github.com/altayofficial/ext-datachannel.git /tmp/ext-datachannel \
	&& cmake -S /tmp/ext-datachannel/deps/libdatachannel -B /tmp/libdatachannel-build -G Ninja \
		-DCMAKE_BUILD_TYPE=Release \
		-DBUILD_SHARED_LIBS=OFF \
		-DCMAKE_POSITION_INDEPENDENT_CODE=ON \
		-DNO_MEDIA=ON \
		-DNO_WEBSOCKET=ON \
		-DNO_EXAMPLES=ON \
		-DNO_TESTS=ON \
		-DUSE_NICE=OFF \
		-DUSE_NETTLE=OFF \
		-DCMAKE_INSTALL_PREFIX=/tmp/libdatachannel \
	&& ninja -C /tmp/libdatachannel-build install \
	&& cd /tmp/ext-datachannel \
	&& /opt/php/bin/phpize \
	&& ./configure --with-php-config=/opt/php/bin/php-config --with-datachannel=/tmp/libdatachannel \
	&& make -j"$(nproc)" \
	&& make install \
	&& echo "extension=datachannel.so" >> /opt/php/bin/php.ini \
	&& rm -rf /tmp/ext-datachannel /tmp/libdatachannel-build /tmp/libdatachannel /opt/php/include /opt/php/lib/php/build /opt/php/share

FROM debian:bookworm-slim

RUN apt-get update && apt-get install -y --no-install-recommends \
	ca-certificates \
	libssl3 \
	libstdc++6 \
	&& rm -rf /var/lib/apt/lists/*

COPY --from=php-builder /opt/php /opt/php

ENV PATH="/opt/php/bin:${PATH}"

RUN php -r ' \
	if (!PHP_ZTS) { fwrite(STDERR, "ZTS is required\n"); exit(1); } \
	$required = ["pmmpthread", "encoding", "igbinary", "crypto", "gmp", "sockets", "yaml", "zlib", "openssl", "zip", "datachannel", "Phar"]; \
	$missing = array_filter($required, static fn(string $ext): bool => !extension_loaded($ext)); \
	if ($missing !== []) { fwrite(STDERR, "Missing extensions: " . implode(", ", $missing) . "\n"); exit(1); } \
'

RUN groupadd -r -g 1000 aquarelay \
	&& useradd -r -u 1000 -g aquarelay -d /app -s /sbin/nologin aquarelay \
	&& mkdir -p /app/data \
	&& chown -R aquarelay:aquarelay /app

COPY --chown=aquarelay:aquarelay AquaRelay.phar /app/AquaRelay.phar
COPY --chown=aquarelay:aquarelay docker/start.sh /start.sh
RUN chmod 0755 /start.sh

USER aquarelay
WORKDIR /app/data

VOLUME ["/app/data"]

EXPOSE 19132/udp
EXPOSE 19132/tcp
EXPOSE 7551/udp

ENTRYPOINT ["/start.sh"]
