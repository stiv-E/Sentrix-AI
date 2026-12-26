
FROM php:8.2-apache

# Install PHP extensions required by SENTRIX AI
RUN apt-get update && apt-get install -y --no-install-recommends \
    libcurl4-openssl-dev \
    libonig-dev \
    && docker-php-ext-install pdo_mysql curl mbstring \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

RUN printf 'upload_max_filesize=10M\npost_max_size=12M\nmax_execution_time=120\n' \
    > /usr/local/etc/php/conf.d/sentrix.ini

# Expose only the public routing entry point through Apache.
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public

# Allow the application's .htaccess rules to work
RUN sed -ri 's!/var/www/html!/var/www/html/public!g' /etc/apache2/sites-available/*.conf /etc/apache2/apache2.conf \
    && printf '<Directory /var/www/html/public>\n\
    AllowOverride All\n\
    Require all granted\n\
    DirectoryIndex router.php\n\
</Directory>\n' > /etc/apache2/conf-available/sentrix.conf \
    && a2enconf sentrix

# Copy the application into the web server
WORKDIR /var/www/html
COPY . /var/www/html/

# Apache listens on port 80
EXPOSE 80
