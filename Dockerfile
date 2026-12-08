# TPT Government Platform - Multi-Stage Dockerfile
# Build targets: dev | app (production) | nginx | migrator
# Usage: docker build --target app -t tpt-government .

# Base stage with common dependencies
FROM php:8.2-apache AS base

# Install system dependencies
RUN apt-get update && apt-get install -y --no-install-recommends \
    git \
    curl \
    libpng-dev \
    libonig-dev \
    libxml2-dev \
    libzip-dev \
    libcurl4-openssl-dev \
    libssl-dev \
    zip \
    unzip \
    && docker-php-ext-install pdo_mysql mbstring exif pcntl bcmath gd zip curl \
    && rm -rf /var/lib/apt/lists/*

# Install Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Set working directory
WORKDIR /var/www/html

# Copy composer files first so the dependency layer is cached
COPY composer.json composer.lock ./

# Install PHP dependencies (production only)
RUN composer install --no-dev --optimize-autoloader --no-interaction --no-scripts

# Copy application code
COPY . .

# Runtime directories must exist before permissions are set
RUN mkdir -p cache sessions logs backups \
    && chown -R www-data:www-data /var/www/html \
    && chmod -R 755 /var/www/html \
    && chmod -R 775 cache sessions logs backups

# Configure Apache
RUN a2enmod rewrite headers ssl
COPY docker/apache/000-default.conf /etc/apache2/sites-available/000-default.conf

# Expose port
EXPOSE 80

# Health check (the /health route is registered in src/php/core/Application.php)
HEALTHCHECK --interval=30s --timeout=10s --start-period=5s --retries=3 \
    CMD curl -f http://localhost/health || exit 1

# ====================================================================================
# Development stage
FROM base AS dev

# Install development dependencies
RUN composer install --no-interaction

# Copy development configuration (errors shown in the browser)
COPY docker/apache/dev.conf /etc/apache2/sites-available/000-default.conf

# Development command
CMD ["apache2-foreground"]

# ====================================================================================
# Application stage (production-ready)
FROM base AS app

# Remove development files
RUN rm -rf tests docker .git .github

# Production Apache configuration
COPY docker/apache/prod.conf /etc/apache2/sites-available/000-default.conf

# Security hardening: remove Composer and git from the runtime image
RUN rm -f /usr/bin/composer \
    && apt-get remove -y git \
    && apt-get autoremove -y \
    && apt-get clean

# Production command
CMD ["apache2-foreground"]

# ====================================================================================
# Node stage: serves public/ with a live-reload dev server (used by docker-compose "node" service)
FROM node:20-alpine AS node

WORKDIR /app

COPY package*.json ./
RUN npm ci

COPY . .

EXPOSE 3000
CMD ["npm", "run", "dev"]

# ====================================================================================
# Nginx stage: TLS-terminating reverse proxy in front of the app stage (optional)
FROM nginx:alpine AS nginx

COPY docker/nginx/nginx.conf /etc/nginx/nginx.conf
COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY docker/nginx/ssl /etc/nginx/ssl

EXPOSE 80 443

HEALTHCHECK --interval=30s --timeout=10s --start-period=5s --retries=3 \
    CMD wget -q -O /dev/null http://localhost/health || exit 1

# ====================================================================================
# Database migration stage (optional): applies src/php/migrations/*.sql
FROM base AS migrator

COPY src/php/migrations /var/www/html/migrations
# migrate.php loads ../bootstrap/env.php relative to its own folder, so the bootstrap goes alongside it
COPY src/php/bootstrap /var/www/html/bootstrap

CMD ["php", "migrations/migrate.php"]
