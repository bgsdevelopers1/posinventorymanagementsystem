FROM php:8.2-apache

# Enable Apache mod_rewrite
RUN a2enmod rewrite

# Configure PHP for legacy app compatibility on PHP 8.2 (prevent warnings from breaking redirects)
RUN { \
    echo "display_errors = Off"; \
    echo "log_errors = On"; \
    echo "error_reporting = E_ALL & ~E_DEPRECATED & ~E_NOTICE & ~E_WARNING"; \
    echo "upload_max_filesize = 10M"; \
    echo "post_max_size = 12M"; \
} > /usr/local/etc/php/conf.d/app.ini

# Copy application files to Apache document root
COPY ["POS-Inventory-PHP/POS Inventory PHP/POS_inventory/", "/var/www/html/"]

# Ensure upload directory exists and is writable by Apache
RUN mkdir -p /var/www/html/upload \
    && chown -R www-data:www-data /var/www/html/upload \
    && chmod -R 755 /var/www/html

# Render sets $PORT dynamically (usually 10000); configure Apache to bind to it at startup
CMD ["sh", "-c", "PORT=${PORT:-80}; sed -i \"s/Listen 80/Listen ${PORT}/g\" /etc/apache2/ports.conf && sed -i \"s/:80/:${PORT}/g\" /etc/apache2/sites-available/000-default.conf && apache2-foreground"]
