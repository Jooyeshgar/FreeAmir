# Installation Guide

## Table of Contents

1. [Windows Executable (.exe)](#windows-executable-exe)
2. [Production — Docker Compose (Recommended)](#option-1-production--docker-compose-recommended)
3. [All-in-One — Single Docker Command (Testing only)](#option-2-all-in-one--single-docker-command-testing-only)
4. [Standard Installation — PHP + MariaDB](#option-3-standard-installation--php--mariadb)


## Windows Executable (.exe)

> ⚠️ **Not recommended for production.** This option is designed for quick testing on Windows.

### Steps

**1. Download the file:**

Download the Windows executable from the [Releases](https://github.com/Jooyeshgar/FreeAmir/releases/) page.

**2. Installation:**

Execute the downloaded `.exe` file. The application will be installed on your computer.


## Option 1: Production — Docker Compose (Recommended)

Uses pre-built images from GitHub Container Registry. No source code or build tools required — just Docker and a `.env` file.

### Prerequisites
- Docker >= 24
- Docker Compose >= 2.20

### Steps

**1. Download the Docker Compose file and environment template:**
```bash
mkdir freeamir && cd freeamir
curl -O https://raw.githubusercontent.com/Jooyeshgar/FreeAmir/main/docker/production/docker-compose.prebuilt.yml
curl -O https://raw.githubusercontent.com/Jooyeshgar/FreeAmir/main/docker/production/.env.example
cp docker-compose.prebuilt.yml docker-compose.yml
cp .env.example .env
```

**2. Edit `.env` and set your passwords and URL:**

| Variable | Description | Default |
|---|---|---|
| `APP_URL` | Public URL of the application | `http://localhost` |
| `APP_PORT` | Host port to expose the app | `80` |
| `DB_PASSWORD` | MariaDB application user password | `change_me_strong_password` |
| `DB_ROOT_PASSWORD` | MariaDB root password | `change_me_root_password` |
| `DB_DATABASE` | Database name | `freeamir` |
| `DB_USERNAME` | Database user | `freeamir` |
| `PMA_PORT` | phpMyAdmin host port (optional) | `8080` |

**3. Pull images and start the containers:**
```bash
docker compose up -d
```

**4. Check startup logs:**
```bash
docker compose logs -f php-fpm
```

Access the application at the `APP_URL` you configured (default: http://localhost).

The PHP container starts the Laravel scheduler after migrations. Every five minutes it runs `health:check` and stores the results. Check the PHP container logs after a five-minute boundary for the scheduled command. Failed checks and warnings are recorded in the Laravel log.

> 💡 **(Optional) Seed demo data** after the containers are running:
> ```bash
> docker compose exec php-fpm php artisan db:seed --class DemoSeeder
> ```

**5. (Optional) Start phpMyAdmin for database management:**
```bash
docker compose --profile tools up -d
```
Access phpMyAdmin at http://localhost:8080.

**6. Stop the containers:**
```bash
docker compose down
```


## Option 2: All-in-One — Single Docker Command (Testing only)

> ⚠️ **Not recommended for production.** This image bundles PHP-FPM, Nginx, and MariaDB in a single container for quick evaluation. Data is lost when the container is removed unless a volume is mounted.

### Prerequisites
- Docker >= 24

### Steps

**Pull and run:**
```bash
docker run -d --name freeamir -p 80:80 -v freeamir-data:/var/lib/mysql ghcr.io/jooyeshgar/freeamir-all-in-one:latest
```

Access the application at http://localhost once startup completes.

The all-in-one container also starts the Laravel scheduler and runs the same five-minute health checks.

> 💡 **(Optional) Seed demo data** after startup:
> ```bash
> docker exec freeamir php artisan db:seed --class DemoSeeder
> ```

> 💡 To customise the URL or database credentials, pass environment variables:
> ```bash
> docker run -d --name freeamir -p 80:80 \
>   -e APP_URL=http://your-domain.com \
>   -e DB_PASSWORD=secret \
>   -v freeamir-data:/var/lib/mysql \
>   ghcr.io/jooyeshgar/freeamir-all-in-one:latest
> ```

**Check startup progress:**
```bash
docker logs -f freeamir
```

**Stop and remove:**
```bash
docker stop freeamir && docker rm freeamir
```


## Option 3: Standard Installation — PHP + MariaDB

Install directly on your server or workstation with PHP, Composer, Node.js, and MariaDB.

### Prerequisites
- PHP >= 8.3 with extensions: `pdo_mysql`, `gd`, `intl`, `zip`, `bcmath`, `mbstring`, `xml`, `opcache`
- Composer
- MariaDB >= 10.6 (or MySQL >= 8.0)
- Node.js >= 18.0.0

### Steps

**1. Clone the repository:**
```bash
git clone https://github.com/Jooyeshgar/FreeAmir.git
cd FreeAmir
```

**2. Install PHP dependencies:**
```bash
composer install --no-dev --optimize-autoloader
```

**3. Configure environment:**
```bash
cp .env.example .env
```
Edit `.env` and set `DB_HOST`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, and `APP_URL` to match your environment.

**4. Generate application key:**
```bash
php artisan key:generate
```

**5. Run database migrations:**
```bash
php artisan migrate
```

**6. Seed the database:**
```bash
php artisan db:seed
```
Optional — seed with demo data:
```bash
php artisan db:seed --class DemoSeeder
```

**7. Optimize application caches:**
```bash
php artisan optimize
```

**8. Installing and building frontend packages:**
```bash
npm install
npm run build
```

**9. Configure your web server** to serve the `public/` directory and point the document root there. For a quick local test:
```bash
php artisan serve
```
Access the application at http://localhost:8000.

**10. Start the Laravel scheduler.** Add this entry to the crontab of the user that runs the application. Replace the PHP binary and application directory with the paths on your server. For release-based deployments, point to the `current` symlink.

```cron
* * * * * cd /path/to/freeamir && /usr/bin/php artisan schedule:run
```

Set `HEALTH_EXPECTED_ENVIRONMENT=production` in the production application's `.env` and rebuild its configuration cache. Use `php artisan schedule:list` to confirm that `health:check` is scheduled every five minutes.


## Default Login

After seeding, all users share the password **`password`**. Available accounts:

| Email | Roles |
|---|---|
| `admin@example.com` | Super-Admin, Employee |
| `accountant@example.com` | Accountant, Employee |
| `seller@example.com` | Seller, Employee |
| `warehouse@example.com` | Warehousekeeper, Employee |
| `seller-warehouse@example.com` | Seller, Warehousekeeper, Employee |
| `accountant-seller-warehouse@example.com` | Accountant, Seller, Warehousekeeper, Employee |
| `employee@example.com` | Employee |


## Database Migration from Older Version

See [Database Migration Guide](https://github.com/Jooyeshgar/FreeAmir/tree/main/script) for migrating from the older SQLite-based version.

## Links from the documentation site to the application

The documentation site's application base URL comes from `app_url` in `docs/_config.yml`. Its default is `https://freeamir.ir`. For another deployment, override this value in that deployment's Jekyll configuration and rebuild the documentation site. Guide links such as `/management/companies` and `/invoices/moadian-histories` are built relative to this base URL.
