<?php
declare(strict_types=1);
namespace App\Core;

/** AES-256-GCM authenticated encryption for provider credentials. */
final class Crypto
{
    private static function key(): string
    {
        $k = base64_decode((string) Env::get('APP_KEY', ''), true);
        if ($k === false || strlen($k) !== 32) {
            throw new \RuntimeException('APP_KEY must be 32 random bytes, base64-encoded.');
        }
        return $k;
    }

    public static function encrypt(string $plain): string
    {
        $iv = random_bytes(12); $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($ct === false) { throw new \RuntimeException('Encryption failed.'); }
        return base64_encode($iv . $tag . $ct);
    }

    public static function decrypt(string $blob): string
    {
        $raw = base64_decode($blob, true);
        if ($raw === false || strlen($raw) < 29) { throw new \RuntimeException('Invalid ciphertext.'); }
        $pt = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        if ($pt === false) { throw new \RuntimeException('Decryption failed or data tampered.'); }
        return $pt;
    }

    public static function mask(string $secret): string
    {
        return '••••' . substr($secret, -4);
    }
}
