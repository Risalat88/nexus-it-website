<?php

namespace App\Support;

use RuntimeException;

/**
 * Streaming AES-256-GCM in 1 MiB chunks, so large dumps never sit in memory.
 * File: MAGIC | salt(16) | { u32 length | u8 final | ciphertext | tag(16) }...
 * Each file gets its own key (HMAC of the master key and salt); every chunk's AAD binds its index
 * and final flag, so reordered, altered or truncated files fail to decrypt.
 */
final class BackupCipher
{
    private const MAGIC = 'NXBK1';

    private const CHUNK = 1048576;

    public function __construct(private string $masterKey)
    {
        if (strlen($masterKey) !== 32) {
            throw new RuntimeException('Backup key must be 32 bytes.');
        }
    }

    public static function fromConfig(): self
    {
        $key = base64_decode((string) config('backup.key'), true);
        if (! $key) {
            throw new RuntimeException('BACKUP_ENCRYPTION_KEY is not set (base64 of 32 random bytes).');
        }

        return new self($key);
    }

    /** @return string sha256 of the plaintext */
    public function encrypt(string $plainPath, string $encryptedPath): string
    {
        $in = $this->open($plainPath, 'rb');
        $out = $this->open($encryptedPath, 'wb');
        $hash = hash_init('sha256');
        $header = self::MAGIC.random_bytes(16);
        $key = $this->fileKey($header);
        fwrite($out, $header);

        try {
            $chunk = (string) fread($in, self::CHUNK);
            for ($i = 0; ; $i++) {
                $next = feof($in) ? '' : (string) fread($in, self::CHUNK);
                $final = $next === '' && feof($in);
                hash_update($hash, $chunk);
                $cipher = openssl_encrypt($chunk, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $this->nonce($i), $tag, $this->aad($header, $i, $final));
                if ($cipher === false) {
                    throw new RuntimeException('Encryption failed.');
                }
                fwrite($out, pack('N', strlen($cipher)).($final ? "\1" : "\0").$cipher.$tag);
                if ($final) {
                    break;
                }
                $chunk = $next;
            }
        } finally {
            fclose($in);
            fclose($out);
        }

        return hash_final($hash);
    }

    /** Decrypts and authenticates every chunk. $plainPath null = verify only. @return string sha256 of the plaintext */
    public function decrypt(string $encryptedPath, ?string $plainPath = null): string
    {
        $in = $this->open($encryptedPath, 'rb');
        $out = $plainPath ? $this->open($plainPath, 'wb') : null;
        $hash = hash_init('sha256');

        try {
            $header = (string) fread($in, strlen(self::MAGIC) + 16);
            if (strlen($header) !== strlen(self::MAGIC) + 16 || ! str_starts_with($header, self::MAGIC)) {
                throw new RuntimeException('Not a backup file.');
            }
            $key = $this->fileKey($header);

            for ($i = 0, $final = false; ! $final; $i++) {
                $meta = (string) fread($in, 5);
                if (strlen($meta) !== 5) {
                    throw new RuntimeException('Backup is truncated.');
                }
                $length = unpack('N', substr($meta, 0, 4))[1];
                $final = $meta[4] === "\1";
                $cipher = $length > 0 ? (string) fread($in, $length) : '';
                $tag = (string) fread($in, 16);
                $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $this->nonce($i), $tag, $this->aad($header, $i, $final));
                if ($plain === false) {
                    throw new RuntimeException("Backup failed authentication at chunk {$i}.");
                }
                hash_update($hash, $plain);
                $out && fwrite($out, $plain);
            }
            if (fread($in, 1) !== '') {
                throw new RuntimeException('Unexpected data after the final chunk.');
            }
        } finally {
            fclose($in);
            $out && fclose($out);
        }

        return hash_final($hash);
    }

    private function fileKey(string $header): string
    {
        return hash_hmac('sha256', $header, $this->masterKey, true);
    }

    private function nonce(int $index): string
    {
        return "\0\0\0\0".pack('J', $index);
    }

    private function aad(string $header, int $index, bool $final): string
    {
        return $header.pack('J', $index).($final ? "\1" : "\0");
    }

    /** @return resource */
    private function open(string $path, string $mode)
    {
        return fopen($path, $mode) ?: throw new RuntimeException("Cannot open {$path}.");
    }
}
