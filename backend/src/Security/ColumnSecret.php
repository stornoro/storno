<?php

namespace App\Security;

/**
 * Seals single secret values (ANAF tokens, TOTP secrets) before they reach a database column.
 *
 * A sealed value is "enc:v1:" + base64(nonce || ciphertext). The context, "table.column", is
 * authenticated with the value, so a ciphertext copied into another column does not open.
 *
 * Rows written before this existed are plain and stay readable: open() returns anything without
 * the prefix as it is. With no STORAGE_ENCRYPTION_KEY set, seal() stores plain text, so an
 * instance that never configured a key keeps working unchanged.
 */
final class ColumnSecret
{
    public const PREFIX = 'enc:v1:';

    private const KEY_DOMAIN = 'storno:column-secret:v1';

    private static ?string $key = null;

    public static function configure(?string $masterKey): void
    {
        if ($masterKey === null || $masterKey === '') {
            self::$key = null;

            return;
        }

        self::$key = sodium_crypto_generichash(
            self::KEY_DOMAIN,
            sodium_crypto_generichash($masterKey, '', SODIUM_CRYPTO_GENERICHASH_KEYBYTES),
            SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES,
        );
    }

    public static function isEnabled(): bool
    {
        return self::$key !== null;
    }

    public static function isSealed(?string $value): bool
    {
        return $value !== null && str_starts_with($value, self::PREFIX);
    }

    public static function seal(?string $plain, string $context): ?string
    {
        if ($plain === null || $plain === '' || self::$key === null || self::isSealed($plain)) {
            return $plain;
        }

        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, $context, $nonce, self::$key);

        return self::PREFIX . base64_encode($nonce . $ciphertext);
    }

    /**
     * @throws \RuntimeException when a sealed value cannot be opened (no key, wrong key, damaged value)
     */
    public static function open(?string $stored, string $context): ?string
    {
        if (!self::isSealed($stored)) {
            return $stored;
        }

        if (self::$key === null) {
            throw new \RuntimeException(sprintf('%s is encrypted but STORAGE_ENCRYPTION_KEY is not set.', $context));
        }

        $decoded = base64_decode(substr($stored, \strlen(self::PREFIX)), true);
        $nonceLength = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if ($decoded === false || \strlen($decoded) <= $nonceLength) {
            throw new \RuntimeException(sprintf('%s holds a damaged encrypted value.', $context));
        }

        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            substr($decoded, $nonceLength),
            $context,
            substr($decoded, 0, $nonceLength),
            self::$key,
        );
        if ($plain === false) {
            throw new \RuntimeException(sprintf('%s cannot be decrypted with the current STORAGE_ENCRYPTION_KEY.', $context));
        }

        return $plain;
    }
}
