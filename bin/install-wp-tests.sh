#!/usr/bin/env bash

set -euo pipefail

if [ $# -lt 3 ]; then
	echo "usage: $0 <db-name> <db-user> <db-pass> [db-host] [wp-version] [skip-database-creation]"
	exit 1
fi

DB_NAME=$1
DB_USER=$2
DB_PASS=$3
DB_HOST=${4-127.0.0.1}
WP_VERSION=${5-latest}
SKIP_DB_CREATE=${6-false}

TMPDIR=${TMPDIR-/tmp}
TMPDIR=$(echo "$TMPDIR" | sed -e "s/\/$//")
WP_TESTS_DIR=${WP_TESTS_DIR-$TMPDIR/wordpress-tests-lib}
WP_CORE_DIR=${WP_CORE_DIR-$TMPDIR/wordpress}

download() {
	if [ "$(which curl)" ]; then
		curl -sSL "$1" > "$2"
	elif [ "$(which wget)" ]; then
		wget -nv -O "$2" "$1"
	else
		echo "Neither curl nor wget is available." >&2
		exit 1
	fi
}

if [[ $WP_VERSION =~ ^[0-9]+\.[0-9]+$ ]]; then
	WP_TESTS_TAG="branches/$WP_VERSION"
elif [[ $WP_VERSION =~ [0-9]+\.[0-9]+\.[0-9]+ ]]; then
	if [[ $WP_VERSION =~ [0-9]+\.[0-9]+\.[0] ]]; then
		WP_TESTS_TAG="tags/${WP_VERSION%??}"
	else
		WP_TESTS_TAG="tags/$WP_VERSION"
	fi
elif [[ $WP_VERSION == 'nightly' || $WP_VERSION == 'trunk' ]]; then
	WP_TESTS_TAG="trunk"
else
	download https://api.wordpress.org/core/version-check/1.7/ /tmp/wp-latest.json
	LATEST_VERSION=$(php -r '$data = json_decode(file_get_contents("/tmp/wp-latest.json"), true); echo $data["offers"][0]["version"] ?? "";')
	rm -f /tmp/wp-latest.json
	if [ -z "$LATEST_VERSION" ]; then
		echo "Unable to determine latest WordPress version." >&2
		exit 1
	fi
	WP_TESTS_TAG="tags/$LATEST_VERSION"
fi

install_wp() {
	if [ -d "$WP_CORE_DIR/wp-includes" ]; then
		return
	fi

	mkdir -p "$WP_CORE_DIR"

	local archive_url
	if [[ $WP_VERSION == 'nightly' || $WP_VERSION == 'trunk' ]]; then
		archive_url="https://wordpress.org/nightly-builds/wordpress-latest.zip"
		download "$archive_url" "$TMPDIR/wordpress.zip"
		unzip -q "$TMPDIR/wordpress.zip" -d "$TMPDIR"
		rm -f "$TMPDIR/wordpress.zip"
	else
		if [ "$WP_VERSION" == "latest" ]; then
			archive_url="https://wordpress.org/latest.tar.gz"
		else
			archive_url="https://wordpress.org/wordpress-${WP_VERSION}.tar.gz"
		fi
		download "$archive_url" "$TMPDIR/wordpress.tar.gz"
		tar --strip-components=1 -zxmf "$TMPDIR/wordpress.tar.gz" -C "$WP_CORE_DIR"
		rm -f "$TMPDIR/wordpress.tar.gz"
	fi
}

install_test_suite() {
	if [ ! -d "$WP_TESTS_DIR/includes" ]; then
		mkdir -p "$WP_TESTS_DIR"
		local repo_ref
		if [[ $WP_TESTS_TAG == "trunk" ]]; then
			repo_ref="trunk"
		elif [[ $WP_TESTS_TAG == branches/* ]]; then
			repo_ref="${WP_TESTS_TAG#branches/}"
		else
			repo_ref="${WP_TESTS_TAG#tags/}"
		fi
		download "https://github.com/WordPress/wordpress-develop/archive/refs/tags/${repo_ref}.tar.gz" "$TMPDIR/wp-develop.tar.gz" || \
			download "https://github.com/WordPress/wordpress-develop/archive/refs/heads/${repo_ref}.tar.gz" "$TMPDIR/wp-develop.tar.gz"
		mkdir -p "$TMPDIR/wp-develop-extract"
		tar --strip-components=1 -zxmf "$TMPDIR/wp-develop.tar.gz" -C "$TMPDIR/wp-develop-extract"
		cp -R "$TMPDIR/wp-develop-extract/tests/phpunit/includes" "$WP_TESTS_DIR/"
		cp -R "$TMPDIR/wp-develop-extract/tests/phpunit/data" "$WP_TESTS_DIR/"
		rm -rf "$TMPDIR/wp-develop-extract" "$TMPDIR/wp-develop.tar.gz"
	fi

	if [ ! -f "$WP_TESTS_DIR/wp-tests-config.php" ]; then
		cat > "$WP_TESTS_DIR/wp-tests-config.php" <<EOF
<?php
define( 'ABSPATH', '${WP_CORE_DIR}/' );
define( 'WP_DEBUG', true );
define( 'DB_NAME', '${DB_NAME}' );
define( 'DB_USER', '${DB_USER}' );
define( 'DB_PASSWORD', '${DB_PASS}' );
define( 'DB_HOST', '${DB_HOST}' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
\$table_prefix = 'wptests_';
define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'Test Blog' );
define( 'WP_PHP_BINARY', 'php' );
define( 'WPLANG', '' );
EOF
	fi
}

install_db() {
	if [ "$SKIP_DB_CREATE" = "true" ]; then
		return 0
	fi

	local db_host_part="$DB_HOST"
	local db_port_part="3306"
	if [[ "$DB_HOST" == *:* ]]; then
		db_host_part="${DB_HOST%%:*}"
		db_port_part="${DB_HOST##*:}"
	fi

	mysql --protocol=TCP -h "$db_host_part" -P "$db_port_part" -u "$DB_USER" -p"$DB_PASS" -e "CREATE DATABASE IF NOT EXISTS \`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
}

install_wp
install_test_suite
install_db
