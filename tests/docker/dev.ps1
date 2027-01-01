<#
.SYNOPSIS
  One WordPress (latest) container with a published port, for looking at the
  plugin in a browser: http://localhost:8085 (admin / password).
  trunk/ is mounted live. Needs the image of combo c (matrix.ps1 -Only c -Setup).

.EXAMPLE
  .\tests\docker\dev.ps1         # (re)create
  .\tests\docker\dev.ps1 -Down   # remove
#>
param([switch]$Down, [int]$Port = 8085, [string]$Image = 'erdo-matrix:php83-apache-im1')

$ErrorActionPreference = 'Continue'
$tests = Split-Path $PSScriptRoot -Parent
$trunk = Join-Path (Split-Path $tests -Parent) 'trunk'
$name  = 'erdo-m-dev'
docker rm -f $name 2>$null | Out-Null
if ($Down) { return }

docker start erdo-m-db | Out-Null
docker exec -e MYSQL_PWD=erdo erdo-m-db mysql -uroot -e "DROP DATABASE IF EXISTS wp_dev; CREATE DATABASE wp_dev;" 2>$null | Out-Null
docker run -d --name $name --network erdo-matrix -p "127.0.0.1:${Port}:80" `
    -v "${trunk}:/var/www/html/wp-content/plugins/erdo-image-optimizer:ro" -v "${tests}:/erdo-tests:ro" $Image | Out-Null
docker exec $name sh -c 'chown www-data:www-data /var/www/html /var/www/html/wp-content /var/www/html/wp-content/plugins'
$steps = @(
    'wp core download --skip-content',
    'mkdir -p wp-content/themes wp-content/uploads',
    'wp config create --dbname=wp_dev --dbuser=root --dbpass=erdo --dbhost=erdo-m-db --skip-check',
    'wp config set WP_DEBUG true --raw', 'wp config set WP_DEBUG_LOG true --raw', 'wp config set WP_DEBUG_DISPLAY false --raw',
    "wp core install --url=http://localhost:$Port --title='Erdo Dev' --admin_user=admin --admin_password=password --admin_email=admin@example.test --skip-email",
    'wp theme install twentytwentyfive --activate',
    "wp rewrite structure '/%postname%/'",
    "sed 's/\r`$//' /erdo-tests/docker/htaccess-single > .htaccess",
    'wp plugin activate erdo-image-optimizer'
)
foreach ($s in $steps) {
    $out = docker exec -u www-data -e HOME=/tmp -w /var/www/html $name sh -c $s 2>&1
    if ($LASTEXITCODE -ne 0) { Write-Host "FAILED: $s`n$out" -ForegroundColor Red; return }
}
Write-Host "ready: http://localhost:$Port/wp-admin/ (admin / password)"
