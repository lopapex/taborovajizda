<?php

declare(strict_types=1);

namespace TaborovaJizda\Theme;

/**
 * Passwords typed in the administration (Pošta, databáze přihlášek) are stored only encrypted:
 * sodium secretbox (WordPress ships sodium_compat when PHP has no sodium), the key derived from the
 * WordPress salts in wp-config.php, so a copy of the database alone cannot open them.
 * New salts make them unreadable: the page then asks to connect again.
 */
final class Secret
{
    public static function key(string $context): string
    {
        return sodium_crypto_generichash($context . '|' . wp_salt('auth') . wp_salt('secure_auth'), '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }

    public static function encrypt(string $plain, string $key): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $key));
    }

    public static function decrypt(string $secret, string $key): ?string
    {
        $raw = base64_decode($secret, true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        try {
            $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $key);
        } catch (\Throwable) {
            return null;
        }

        return is_string($plain) ? $plain : null;
    }
}
