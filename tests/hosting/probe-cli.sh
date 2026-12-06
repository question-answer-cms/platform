#!/bin/sh
# HOST-001 platform probe — CLI variant.
#
# Reports the platform facts the hosting baseline asserts, as KEY=value lines.
# It writes only under /srv/qa-probe and removes it afterwards; it needs no network
# beyond the optional SMTP reachability check at the end.
#
# Reproduce with:
#   docker run --rm -v "$PWD:/work" -w /work php:8.5-cli-alpine \
#     sh tests/hosting/probe-cli.sh
#   docker run --rm -v "$PWD:/work" -w /work php:8.5-apache \
#     sh tests/hosting/probe-cli.sh

set -u

kv() { printf '%s=%s\n' "$1" "$2"; }

kv os "$(sed -n 's/^PRETTY_NAME=\"\{0,1\}\([^\"]*\)\"\{0,1\}$/\1/p' /etc/os-release | head -1)"
kv image_php_version "$(php -r 'echo PHP_VERSION;')"
kv php_sapi "$(php -r 'echo PHP_SAPI;')"
kv modules "$(php -m | tr '\n' ' ')"
kv open_basedir "$(php -r 'echo ini_get("open_basedir");')"
kv disable_functions "$(php -r 'echo ini_get("disable_functions");')"
kv memory_limit "$(php -r 'echo ini_get("memory_limit");')"
kv max_execution_time "$(php -r 'echo ini_get("max_execution_time");')"
kv upload_max_filesize "$(php -r 'echo ini_get("upload_max_filesize");')"
kv post_max_size "$(php -r 'echo ini_get("post_max_size");')"
kv opcache_enable "$(php -r 'echo ini_get("opcache.enable");')"
kv opcache_enable_cli "$(php -r 'echo ini_get("opcache.enable_cli");')"
kv opcache_memory "$(php -r 'echo ini_get("opcache.memory_consumption");')"
kv opcache_files "$(php -r 'echo ini_get("opcache.max_accelerated_files");')"
kv opcache_interned "$(php -r 'echo ini_get("opcache.interned_strings_buffer");')"
kv opcache_validate "$(php -r 'echo ini_get("opcache.validate_timestamps");')"
kv opcache_jit "$(php -r 'echo ini_get("opcache.jit");')"
kv fastcgi_finish_request "$(php -r 'echo function_exists("fastcgi_finish_request") ? "yes" : "no";')"
kv litespeed_finish_request "$(php -r 'echo function_exists("litespeed_finish_request") ? "yes" : "no";')"
kv cron_binary "$(command -v crond >/dev/null 2>&1 && echo crond || (command -v cron >/dev/null 2>&1 && echo cron || echo none))"
kv crontab_binary "$(command -v crontab >/dev/null 2>&1 && echo yes || echo no)"
kv web_user "$(id www-data >/dev/null 2>&1 && echo www-data || (id nobody >/dev/null 2>&1 && echo nobody || echo none))"
kv docroot_env "${DOCUMENT_ROOT:-unset}"

# storage outside the web root: prove a directory that is not under the document
# root can be created and written by PHP, and report whether it is web-reachable.
mkdir -p /srv/qa-probe/storage 2>/dev/null || true
printf 'outside\n' > /srv/qa-probe/storage/probe.txt 2>/dev/null || true
kv storage_created "$([ -f /srv/qa-probe/storage/probe.txt ] && echo yes || echo no)"
kv storage_under_docroot "$(case "$(php -r 'echo realpath("/srv/qa-probe/storage");')" in /var/www/html/*) echo yes ;; *) echo no ;; esac)"

# required extensions the baseline demands, reported individually so a missing
# one is visible rather than inferred from the module dump.
for ext in pdo_mysql sodium openssl mbstring json ctype filter; do
  kv "ext_$ext" "$(php -r "echo extension_loaded('$ext') ? 'yes' : 'no';")"
done

# Optional extensions.
for ext in intl zip curl apcu gd; do
  kv "opt_$ext" "$(php -r "echo extension_loaded('$ext') ? 'yes' : 'no';")"
done

# Outbound SMTP ports: shared hosts frequently block these.
for p in 587 465; do
  if php -r "exit(@fsockopen('smtp.gmail.com', $p, \$e, \$s, 3) ? 0 : 1);" 2>/dev/null; then
    kv "outbound_$p" reachable
  else
    kv "outbound_$p" blocked-or-unavailable
  fi
done

rm -rf /srv/qa-probe 2>/dev/null || true
