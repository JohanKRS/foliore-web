#!/bin/sh
# SPDX-License-Identifier: GPL-3.0-or-later
# Starts Foliore Web: makes the library's volume writable by the web server and,
# behind a reverse proxy, takes the visitor's address from the proxies named in
# FOLIORE_TRUSTED_PROXIES, so wrong passwords are slowed down per visitor.
set -eu

dir="${FOLIORE_CONFIG_DIR:-/var/lib/foliore}"
mkdir -p "$dir"
# A new bind mount belongs to root; only the folder itself changes owner.
if [ "$(stat -c %U "$dir")" = root ]; then
  chown www-data:www-data "$dir"
fi

proxy_conf=/etc/apache2/conf-enabled/foliore-proxies.conf
if [ -n "${FOLIORE_TRUSTED_PROXIES:-}" ]; then
  printf 'RemoteIPHeader X-Forwarded-For\nRemoteIPInternalProxy %s\n' "$FOLIORE_TRUSTED_PROXIES" > "$proxy_conf"
else
  rm -f "$proxy_conf"
fi

exec docker-php-entrypoint "$@"
