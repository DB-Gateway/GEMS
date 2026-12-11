<?php

namespace Getms;

final class PortalHandoff
{
    private const LIFETIME_SECONDS = 60;

    private const MAX_LIFETIME_SECONDS = 180;

    public static function issue(string $source, string|int $userId, string $passwordDigest, int $lifetimeSeconds = self::LIFETIME_SECONDS): string
    {
        if ($lifetimeSeconds < 1 || $lifetimeSeconds > self::MAX_LIFETIME_SECONDS) {
            throw new \InvalidArgumentException('Invalid portal handoff lifetime.');
        }
        $directory = self::directory();
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new \RuntimeException('Unable to create the portal handoff directory.');
        }

        $token = bin2hex(random_bytes(32));
        $path = $directory.DIRECTORY_SEPARATOR.$token.'.json';
        $payload = json_encode([
            'source' => $source,
            'user_id' => (string) $userId,
            'password_digest' => $passwordDigest,
            'expires_at' => time() + $lifetimeSeconds,
        ], JSON_THROW_ON_ERROR);

        $file = fopen($path, 'x');
        if ($file === false) {
            throw new \RuntimeException('Unable to create a portal handoff ticket.');
        }
        try {
            if (fwrite($file, $payload) !== strlen($payload)) {
                throw new \RuntimeException('Unable to save a portal handoff ticket.');
            }
        } finally {
            fclose($file);
        }
        @chmod($path, 0600);

        if (random_int(1, 20) === 1) {
            self::cleanExpired($directory);
        }

        return $token;
    }

    public static function consume(string $token, string $source): ?array
    {
        if (! preg_match('/\A[a-f0-9]{64}\z/D', $token)) {
            return null;
        }
        $path = self::directory().DIRECTORY_SEPARATOR.$token.'.json';
        $claimed = self::directory().DIRECTORY_SEPARATOR.$token.'.claimed.'.bin2hex(random_bytes(8));
        // Only one request can rename the original path, so replay attempts fail closed.
        if (! is_file($path) || ! @rename($path, $claimed)) {
            return null;
        }
        try {
            $contents = file_get_contents($claimed);
            $payload = $contents === false ? null : json_decode($contents, true);
        } finally {
            @unlink($claimed);
        }
        if (! is_array($payload)
            || ($payload['source'] ?? null) !== $source
            || ! is_string($payload['user_id'] ?? null)
            || ! is_string($payload['password_digest'] ?? null)
            || ! preg_match('/\A[a-f0-9]{64}\z/D', $payload['password_digest'])
            || ! is_int($payload['expires_at'] ?? null)
            || $payload['expires_at'] < time()) {
            return null;
        }

        return $payload;
    }

    private static function directory(): string
    {
        return dirname(__DIR__).'/storage/app/portal-handoff';
    }

    private static function cleanExpired(string $directory): void
    {
        foreach (glob($directory.DIRECTORY_SEPARATOR.'*') ?: [] as $path) {
            if (preg_match('/\A[a-f0-9]{64}\.json\z/D', basename($path))
                && is_file($path)
                && filemtime($path) < time() - self::MAX_LIFETIME_SECONDS - 60) {
                @unlink($path);
            }
        }
    }
}
