FROM php:8.2-apache

# Install PostgreSQL PDO driver
RUN apt-get update && apt-get install -y --no-install-recommends \
    libpq-dev \
    && docker-php-ext-install pdo_pgsql pgsql \
    && rm -rf /var/lib/apt/lists/*

# Enable Apache rewrite, headers, and .htaccess overrides inside /var/www/html
RUN a2enmod rewrite headers \
    && printf '<Directory /var/www/html>\n    Options -Indexes +FollowSymLinks\n    AllowOverride All\n    Require all granted\n</Directory>\n' > /etc/apache2/conf-available/verdant-security.conf \
    && a2enconf verdant-security

WORKDIR /var/www/html
COPY . /var/www/html

# Ensure Apache reads files cleanly
RUN chown -R www-data:www-data /var/www/html

# Render injects $PORT (default 10000); update Apache to listen on it
CMD ["sh", "-c", "PORT=${PORT:-8000}; sed -i \"s/Listen 80/Listen ${PORT}/g\" /etc/apache2/ports.conf && sed -i \"s/:80>/:${PORT}>/g\" /etc/apache2/sites-available/000-default.conf && apache2-foreground"]
