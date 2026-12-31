FROM ubuntu:24.04

RUN apt-get update \
    && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
        apache2 ca-certificates fonts-dejavu-core tzdata libapache2-mod-php8.3 \
        php8.3-apcu php8.3-bcmath php8.3-curl php8.3-gd php8.3-imagick \
        php8.3-imap php8.3-intl php8.3-mbstring php8.3-mysql php8.3-opcache \
        php8.3-soap php8.3-sqlite3 php8.3-xml php8.3-zip \
    && a2enmod rewrite headers remoteip expires \
    && a2dissite 000-default \
    && rm -rf /var/lib/apt/lists/*

COPY apache.conf /etc/apache2/sites-enabled/lms.conf
COPY php.ini /etc/php/8.3/apache2/conf.d/99-nwc-lms.ini

ENV APACHE_RUN_DIR=/tmp \
    APACHE_LOCK_DIR=/tmp \
    APACHE_LOG_DIR=/tmp \
    APACHE_PID_FILE=/tmp/lms-apache.pid \
    APACHE_RUN_USER=www-data \
    APACHE_RUN_GROUP=www-data

RUN printf 'Listen 127.0.0.1:18083\n' > /etc/apache2/ports.conf \
    && sed -i -E 's/(StartServers)[[:space:]]+[0-9]+/\1 2/; s/(MinSpareServers)[[:space:]]+[0-9]+/\1 1/; s/(MaxSpareServers)[[:space:]]+[0-9]+/\1 3/; s/(MaxRequestWorkers)[[:space:]]+[0-9]+/\1 8/; s/(MaxConnectionsPerChild)[[:space:]]+[0-9]+/\1 2000/' /etc/apache2/mods-enabled/mpm_prefork.conf

CMD ["apache2", "-D", "FOREGROUND"]
