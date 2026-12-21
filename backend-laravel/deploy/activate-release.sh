#!/bin/sh
set -eu
root=$1
tag=$2
digest=$3
health=$4
cd "$root"
test -L current
previous=$(readlink -f current)
test -f "$previous/.env"
test -d "$previous/storage"
test -f "$previous/public/.htaccess"
exec 9>".deploy.lock"
flock -n 9
archive="$root/$tag.zip"
trap 'rm -f "$archive"' EXIT
printf '%s  %s\n' "$digest" "$archive" | sha256sum -c -
mkdir -p releases
next="$root/releases/$tag"
mkdir "$next"
unzip -q "$archive" -d "$next"
ln -s "$(readlink -f "$previous/.env")" "$next/.env"
ln -s "$(readlink -f "$previous/storage")" "$next/storage"
cp "$previous/public/.htaccess" "$next/public/.htaccess"
if test -f "$previous/.htaccess"; then cp "$previous/.htaccess" "$next/.htaccess"; fi
if test -e "$previous/public/storage"; then ln -s "$(readlink -f "$previous/public/storage")" "$next/public/storage"; fi
if test -f "$previous/database/database.sqlite"; then ln -s "$(readlink -f "$previous/database/database.sqlite")" "$next/database/database.sqlite"; fi
if test -f "$previous/public/.user.ini"; then cp "$previous/public/.user.ini" "$next/public/.user.ini"; fi
mkdir -p "$next/bootstrap/cache"
cd "$next"
php artisan migrate --force
php artisan route:list >/dev/null
cd "$root"
ln -s "$next" ".next-$tag"
mv -Tf ".next-$tag" current
if ! curl --fail --silent --show-error --max-time 20 --output /dev/null "$health"; then
    ln -s "$previous" ".back-$tag"
    mv -Tf ".back-$tag" current
    echo "Health check failed. Previous code restored; database migrations were retained." >&2
    exit 1
fi
echo "Active release $tag"
