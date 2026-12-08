FROM php:8.2-apache

# Install PostgreSQL PDO driver
RUN apt-get update && apt-get install -y --no-install-recommends \
    libpq-dev \
    && docker-php-ext-install pdo_pgsql pgsql \
    && rm -rf /var/lib/apt/lists/*

# Hide directory listings and allow .htaccess overrides if needed
RUN a2enmod headers

WORKDIR /var/www/html
COPY . /var/www/html

# Render injects $PORT (default 10000); update Apache to listen on it
CMD ["sh", "-c", "PORT=${PORT:-8000}; sed -i \"s/Listen 80/Listen ${PORT}/g\" /etc/apache2/ports.conf && sed -i \"s/:80>/:${PORT}>/g\" /etc/apache2/sites-available/000-default.conf && apache2-foreground"]
