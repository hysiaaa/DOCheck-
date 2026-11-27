FROM php:8.3-cli
RUN apt-get update && apt-get install -y --no-install-recommends libcurl4-openssl-dev \
    && docker-php-ext-install pdo_sqlite curl \
    && rm -rf /var/lib/apt/lists/*
WORKDIR /app
COPY . /app
RUN mkdir -p /var/data/sessions && chown -R www-data:www-data /var/data
ENV DOCK_DB=/var/data/docheck.sqlite \
    DOCK_SECRET_FILE=/var/data/.secret \
    DOCK_SESSION_PATH=/var/data/sessions \
    DOCK_TIMEZONE=Asia/Manila
EXPOSE 10000
CMD ["sh", "-c", "php -S 0.0.0.0:${PORT:-10000} -t public public/router.php"]
