# ADYPU Payroll – secure test / staging server (PHP 8.3 + Apache)
FROM php:8.3-apache
RUN apt-get update \
 && apt-get install -y --no-install-recommends libzip-dev \
 && docker-php-ext-install zip pdo_mysql \
 && apt-get purge -y --auto-remove && rm -rf /var/lib/apt/lists/* \
 && a2enmod headers rewrite \
 && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY deploy/php.ini $PHP_INI_DIR/conf.d/zz-payroll.ini
COPY deploy/apache.conf /etc/apache2/conf-enabled/zz-payroll.conf
COPY deploy/entrypoint.sh /usr/local/bin/payroll-entrypoint
COPY administrator/payroll /var/www/html/administrator/payroll
RUN chmod 755 /usr/local/bin/payroll-entrypoint \
 && rm -f /var/www/html/administrator/payroll/data/*.sqlite /var/www/html/administrator/payroll/data/.installed* \
 && printf '<?php header("Location: /administrator/payroll/", true, 302);\n' > /var/www/html/index.php \
 && chown -R root:root /var/www/html && chown -R www-data:www-data /var/www/html/administrator/payroll/data
EXPOSE 10000
ENTRYPOINT ["payroll-entrypoint"]
