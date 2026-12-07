FROM php:8.3-cli-alpine

WORKDIR /app

COPY AquaRelay.phar .
COPY docker/start.sh /start.sh

RUN chmod +x /start.sh

VOLUME ["/app/data"]

EXPOSE 19132/udp
EXPOSE 19132/tcp
EXPOSE 7551/udp

ENTRYPOINT ["/start.sh"]
