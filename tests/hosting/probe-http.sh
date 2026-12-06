#!/bin/sh
# HOST-001 platform probe — HTTP variant.
#
# Runs inside the Apache/mod_php image, where PHP executes as the web user rather
# than as root, and reports what an actual request can observe. This is the only
# way to answer the ownership questions honestly: a CLI run as root can write
# anywhere and would prove nothing.
#
# Reproduce with:
#   docker run --rm -v "$PWD:/work" -w /work php:8.5-apache \
#     sh tests/hosting/probe-http.sh

set -u

kv() { printf '%s=%s\n' "$1" "$2"; }

mkdir -p /srv/qa-storage
chown www-data:www-data /srv/qa-storage

cat > /var/www/html/probe.php <<'PHP'
<?php
$storage = '/srv/qa-storage';
$docroot = '/var/www/html';
$wrote = @file_put_contents($storage . '/probe.txt', 'ok');
$read = @file_get_contents($storage . '/probe.txt');
$inDocrootWritable = @file_put_contents($docroot . '/app-write.txt', 'ok');

header('Content-Type: text/plain');
echo 'sapi=', PHP_SAPI, "\n";
echo 'user=', (function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? 'unknown') : get_current_user()), "\n";
echo 'uid=', (function_exists('posix_geteuid') ? posix_geteuid() : 'n/a'), "\n";
echo 'docroot=', $_SERVER['DOCUMENT_ROOT'], "\n";
echo 'storage_write_bytes=', var_export($wrote, true), "\n";
echo 'storage_read=', var_export($read, true), "\n";
echo 'storage_is_under_docroot=', (str_starts_with(realpath($storage), realpath($docroot)) ? 'yes' : 'no'), "\n";
echo 'app_files_writable=', var_export($inDocrootWritable !== false, true), "\n";
echo 'fastcgi_finish_request=', (function_exists('fastcgi_finish_request') ? 'yes' : 'no'), "\n";
echo 'litespeed_finish_request=', (function_exists('litespeed_finish_request') ? 'yes' : 'no'), "\n";
echo 'memory_limit=', ini_get('memory_limit'), " max_execution_time=", ini_get('max_execution_time'), "\n";
echo 'opcache_enable=', ini_get('opcache.enable'), " opcache_memory=", ini_get('opcache.memory_consumption'), "\n";
PHP

apache2-foreground &
sleep 3
curl -sS --max-time 10 http://127.0.0.1/probe.php
kv probe_http_exit "$?"
rm -f /var/www/html/probe.php /var/www/html/app-write.txt 2>/dev/null || true
rm -rf /srv/qa-storage 2>/dev/null || true
