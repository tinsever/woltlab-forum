#!/usr/bin/env bash
# Build the current sources and test two disposable WSC installations.
set -euo pipefail
TMPDIR="$(cd "${TMPDIR:-/tmp}" && pwd)"
cd "$(dirname "$0")/.."
work="$(mktemp -d "$TMPDIR/plenum-check.XXXXXXXX")"
network='' db='' web=''
cleanup() {
	if [ -n "$web" ]; then docker rm -fv "$web" >/dev/null || true; fi
	if [ -n "$db" ]; then docker rm -fv "$db" >/dev/null || true; fi
	if [ -n "$network" ]; then docker network rm "$network" >/dev/null || true; fi
	rm -rf "$work"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM HUP

# Copy the working sources, including uncommitted changes. Never reuse build/ or dev/.
cp -R scripts forum account-switcher patches "$work/"
cd "$work"
echo "Building the PHP 8.4 integration image..."
image="$(docker build --load -q - < scripts/integration.Dockerfile)"
./scripts/fetch-vendor.sh
./scripts/build-importer.sh
WCF_DIR="$work/vendor-ref/WCF" ./scripts/build-setup.sh

mkdir -p app/build app/dev/www
mv scripts app/
curl -fsSL --retry 3 https://raw.githubusercontent.com/WoltLab/WCF/5.2.21/wcfsetup/setup/db/install.sql \
	-o app/build/install-5.2.sql
cat > app/dev/www/wsc-dev-config-55.json <<'JSON'
{
	"setup": {
		"database": { "auto": true, "host": "db", "username": "root", "password": "fixture" },
		"useDefaultInstallPath": true,
		"forceStaticCookiePrefix": true
	},
	"configuration": { "option": { "enable_debug_mode": "1", "enable_developer_tools": "1" } },
	"user": [
		{ "username": "alice", "password": "alice", "email": "alice@example.test" },
		{ "username": "bob", "password": "bob", "email": "bob@example.test" }
	]
}
JSON

# WSC derives each database name from its install directory.
for site in unreadcheck importcheck; do
	mkdir "app/dev/www/$site"
	cp build/WCFSetup.tar.gz build/install.php build/test.php "app/dev/www/$site/"
done

network="$(docker network create --internal "${work##*/}")"
db="$(docker create --network "$network" --network-alias db -e MARIADB_ROOT_PASSWORD=fixture mariadb:11.4)"
web="$(docker create --network "$network" "$image")"
docker cp app/. "$web:/app"
docker start "$db" "$web" >/dev/null
deadline=$((SECONDS + 60))
until docker exec "$db" healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1; do
	if (( SECONDS >= deadline )); then
		docker logs "$db" >&2
		exit 1
	fi
	sleep 1
done

for site in unreadcheck importcheck; do
	docker exec "$web" python3 scripts/dev_install.py "http://localhost/$site/"
done
docker exec "$web" php scripts/check-unread.php dev/www/unreadcheck
docker exec "$web" php scripts/check-importer-labels.php dev/www/importcheck
docker exec "$web" php scripts/check-import.php dev/www/importcheck /app/build/install-5.2.sql
