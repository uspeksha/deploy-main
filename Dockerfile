
FROM node:22-alpine AS assets
WORKDIR /app
COPY package*.json ./
RUN npm ci
COPY . .
RUN npm run build
FROM php:8.3-apache

RUN apt-get update && apt-get install -y \
      ca-certificates curl mariadb-client unzip libcurl4-openssl-dev libicu-dev libpq-dev libzip-dev libpng-dev libonig-dev libxml2-dev \
      python3 python3-venv libglib2.0-0 libgl1 \
    && docker-php-ext-install bcmath curl dom gd intl mbstring pdo_mysql pdo_pgsql simplexml xml zip \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

RUN python3 -m venv /opt/followme-face \
    && /opt/followme-face/bin/pip install --no-cache-dir --only-binary=:all: numpy==2.2.6 opencv-contrib-python-headless==4.12.0.88 \
    && mkdir -p /opt/followme-face/models \
    && curl --fail --location --silent --show-error \
        https://media.githubusercontent.com/media/opencv/opencv_zoo/48b10fa505aeb51fbd127fc60a5c660040e823b7/models/face_detection_yunet/face_detection_yunet_2023mar.onnx \
        --output /opt/followme-face/models/face_detection_yunet_2023mar.onnx \
    && echo '8f2383e4dd3cfbb4553ea8718107fc0423210dc964f9f4280604804ed2552fa4  /opt/followme-face/models/face_detection_yunet_2023mar.onnx' | sha256sum --check \
    && curl --fail --location --silent --show-error \
        https://media.githubusercontent.com/media/opencv/opencv_zoo/48b10fa505aeb51fbd127fc60a5c660040e823b7/models/face_recognition_sface/face_recognition_sface_2021dec.onnx \
        --output /opt/followme-face/models/face_recognition_sface_2021dec.onnx \
    && echo '0ba9fbfa01b5270c96627c4ef784da859931e02f04419c829e83484087c34e79  /opt/followme-face/models/face_recognition_sface_2021dec.onnx' | sha256sum --check \
    && curl --fail --location --silent --show-error \
        https://raw.githubusercontent.com/opencv/opencv_zoo/48b10fa505aeb51fbd127fc60a5c660040e823b7/models/face_detection_yunet/LICENSE \
        --output /opt/followme-face/models/LICENSE-yunet \
    && curl --fail --location --silent --show-error \
        https://raw.githubusercontent.com/opencv/opencv_zoo/48b10fa505aeb51fbd127fc60a5c660040e823b7/models/face_recognition_sface/LICENSE \
        --output /opt/followme-face/models/LICENSE-sface \
    && /opt/followme-face/bin/python -c 'import cv2, numpy; assert hasattr(cv2, "FaceDetectorYN") and hasattr(cv2, "FaceRecognizerSF")'

ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' \
    /etc/apache2/sites-available/*.conf \
    /etc/apache2/apache2.conf \
    /etc/apache2/conf-available/*.conf

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction

COPY . .
COPY --from=assets /app/public/build ./public/build

RUN mkdir -p bootstrap/cache storage/app/private storage/app/public \
        storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs \
    && composer dump-autoload --optimize --no-dev \
    && composer check-platform-reqs --no-dev \
    && php artisan storage:link \
    && chown -R www-data:www-data storage bootstrap/cache

EXPOSE 80
