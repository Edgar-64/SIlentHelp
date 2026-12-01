
FROM dunglas/frankenphp

RUN install-php-extensions mysqli pdo_mysql pdo_sqlite gd mbstring curl

WORKDIR /app/public

COPY . /app/public
