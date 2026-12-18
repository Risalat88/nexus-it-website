<?php

namespace Tests\Unit;

use App\Support\BackupCipher;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class BackupCipherTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/nxbk-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob("{$this->dir}/*") ?: []);
        rmdir($this->dir);
    }

    public function test_round_trip_across_multiple_chunks(): void
    {
        $plain = $this->file('plain.sql', random_bytes(2 * 1048576 + 123));
        $cipher = new BackupCipher(random_bytes(32));

        $sha = $cipher->encrypt($plain, "{$this->dir}/b.enc");
        $this->assertSame(hash_file('sha256', $plain), $sha);
        $this->assertSame($sha, $cipher->decrypt("{$this->dir}/b.enc", "{$this->dir}/out.sql"));
        $this->assertFileEquals($plain, "{$this->dir}/out.sql");
    }

    public function test_exact_chunk_multiple_round_trips(): void
    {
        $plain = $this->file('plain.sql', random_bytes(1048576));
        $cipher = new BackupCipher(random_bytes(32));

        $this->assertSame($cipher->encrypt($plain, "{$this->dir}/b.enc"), $cipher->decrypt("{$this->dir}/b.enc"));
    }

    public function test_tampered_truncated_or_wrong_key_files_are_rejected(): void
    {
        $key = random_bytes(32);
        $cipher = new BackupCipher($key);
        $cipher->encrypt($this->file('plain.sql', random_bytes(1048576 + 50)), "{$this->dir}/b.enc");
        $bytes = file_get_contents("{$this->dir}/b.enc");

        $flipped = $bytes;
        $flipped[100] = chr(ord($flipped[100]) ^ 1);
        $this->assertRejected($cipher, $this->file('flipped.enc', $flipped));
        // Cut after the first full chunk: every remaining chunk is authentic, but the final one is missing.
        $this->assertRejected($cipher, $this->file('cut.enc', substr($bytes, 0, 21 + 5 + 1048576 + 16)));
        $this->assertRejected(new BackupCipher(random_bytes(32)), "{$this->dir}/b.enc");
    }

    private function assertRejected(BackupCipher $cipher, string $path): void
    {
        try {
            $cipher->decrypt($path);
            $this->fail("{$path} decrypted.");
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }
    }

    private function file(string $name, string $bytes): string
    {
        file_put_contents("{$this->dir}/{$name}", $bytes);

        return "{$this->dir}/{$name}";
    }
}
