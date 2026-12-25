FROM serversideup/php:8.4-fpm-nginx
USER root
RUN install-php-extensions gd zip intl bcmath exif pcntl pdo_mysql redis \
 && apt-get update && apt-get install -y --no-install-recommends ffmpeg && rm -rf /var/lib/apt/lists/*
# same user id as "ubuntu" so files stay editable from code-server
RUN docker-php-serversideup-set-id www-data 1000:1000 \
 && docker-php-serversideup-set-file-permissions --owner 1000:1000 --service nginx
USER www-data
