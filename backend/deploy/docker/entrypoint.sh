#!/bin/sh
set -e

# Fix ownership of mounted volumes (they mount as root)
chown -R www-data:www-data /app/var /app/config/jwt /app/storage 2>/dev/null || true

# Generate JWT keys if missing, or regenerate if passphrase changed
if [ ! -f /app/config/jwt/private.pem ]; then
    php bin/console lexik:jwt:generate-keypair 2>/dev/null || true
elif ! php -r "openssl_pkey_get_private(file_get_contents('/app/config/jwt/private.pem'), getenv('JWT_PASSPHRASE')) or exit(1);" 2>/dev/null; then
    php bin/console lexik:jwt:generate-keypair --overwrite 2>/dev/null || true
fi

# Clear stale cache and warmup with real env vars
php bin/console cache:clear --no-warmup 2>/dev/null || true
php bin/console cache:warmup 2>/dev/null || true

# Encrypt ANAF tokens and TOTP secrets still stored in plain text by an older release. Rows
# already encrypted are skipped, so this is a no-op on every start after the first. It does
# nothing without STORAGE_ENCRYPTION_KEY, and never stops the container from starting.
# ENCRYPT_SECRETS_ON_START=0 turns it off, for instance before a rollback to an older release.
if [ "${ENCRYPT_SECRETS_ON_START:-1}" != "0" ]; then
    timeout 60 php bin/console app:security:encrypt-secrets --on-start 2>/dev/null || true
fi

# Reset OPcache so PHP-FPM picks up any new/changed source files
php -r "opcache_reset();" 2>/dev/null || true

# Fix ownership of freshly generated cache
chown -R www-data:www-data /app/var 2>/dev/null || true

exec "$@"
