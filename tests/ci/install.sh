#!/usr/bin/env bash
# Creates a Silverstripe site with this module installed from the working copy.
# Usage: install.sh <site dir> <installer constraint, e.g. ^5> [fluent constraint, e.g. ^7]
# Database settings come from DB_HOST, DB_USER, DB_PASSWORD, DB_NAME.
set -euo pipefail
SITE=$1
INSTALLER=$2
FLUENT=${3:-}
MODULE=$(cd "$(dirname "$0")/../.." && pwd)
NAME=$(php -r 'echo json_decode(file_get_contents($argv[1]))->name;' "$MODULE/composer.json")

composer create-project silverstripe/installer "$SITE" "$INSTALLER" --no-interaction --no-progress --prefer-dist
cd "$SITE"
composer config repositories.module "{\"type\": \"path\", \"url\": \"$MODULE\", \"options\": {\"symlink\": false}}"
composer require "$NAME:*@dev" --no-interaction --no-progress --with-all-dependencies
if [ -n "$FLUENT" ]; then
  composer require "tractorcow/silverstripe-fluent:$FLUENT" --no-interaction --no-progress --with-all-dependencies
fi

mkdir -p app/src/LocalDataBlurrerCI app/_config
cp "$MODULE"/tests/ci/app/src/*.php app/src/LocalDataBlurrerCI/
cp "$MODULE"/tests/ci/app/_config/*.yml app/_config/

cat > .env <<ENV
SS_DATABASE_CLASS="MySQLDatabase"
SS_DATABASE_SERVER="${DB_HOST:-127.0.0.1}"
SS_DATABASE_USERNAME="${DB_USER:-root}"
SS_DATABASE_PASSWORD="${DB_PASSWORD:-root}"
SS_DATABASE_NAME="${DB_NAME:-ss_ci}"
SS_ENVIRONMENT_TYPE="dev"
SS_DEFAULT_ADMIN_USERNAME="admin"
SS_DEFAULT_ADMIN_PASSWORD="password"
LOCAL_DATA_BLURRER_ALLOWED=true
LOCAL_DATA_BLURRER_FIRST_NAME="Testy"
LOCAL_DATA_BLURRER_LAST_NAME="Example"
LOCAL_DATA_BLURRER_EMAIL="ci@example.com"
LOCAL_DATA_BLURRER_FILE_NAME="cifile"
LOCAL_DATA_BLURRER_PASSWORD="ci-pass-123"
ENV

# Create the database up front: some modules (Fluent) query it while booting, before dev/build.
php -r '$db = new mysqli($argv[1], $argv[2], $argv[3]); $db->query("CREATE DATABASE IF NOT EXISTS `" . $argv[4] . "`");' \
  "${DB_HOST:-127.0.0.1}" "${DB_USER:-root}" "${DB_PASSWORD:-root}" "${DB_NAME:-ss_ci}"
