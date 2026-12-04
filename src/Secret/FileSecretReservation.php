<?php

declare(strict_types=1);

namespace Cohete\UseCase\Secret;

use Cohete\UseCase\Error\Conflict;
use Cohete\UseCase\Error\ValidationFailed;

/**
 * A file created BEFORE the use case runs, in `x` mode (never overwrites a secret) and with 0600 from the
 * first instant (umask 0077). If the use case fails, the file is removed: no entity without a known
 * password, and no password of an entity that does not exist.
 */
final class FileSecretReservation implements SecretReservation
{
    /** @var resource|null */
    private $handle;
    private bool $done = false;

    /** @param resource $handle */
    private function __construct(private readonly string $path, $handle)
    {
        $this->handle = $handle;
    }

    public static function reserve(string $path): self
    {
        $dir = dirname($path);
        $old = umask(0077);
        try {
            if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
                throw new ValidationFailed("Cannot create the directory $dir for the secrets file", ['secrets_file' => 'Directory cannot be created']);
            }
            $handle = @fopen($path, 'x');
        } finally {
            umask($old);
        }
        if ($handle === false) {
            throw new Conflict("The secrets file $path already exists (or cannot be created): it is never overwritten. Use another one.", ['secrets_file' => 'Already exists'], 'secrets_file_exists');
        }
        @chmod($path, 0600);

        return new self($path, $handle);
    }

    public function destination(): string
    {
        return (string) (realpath($this->path) ?: $this->path);
    }

    public function write(array $secrets): void
    {
        if ($this->handle === null || $this->done) {
            return;
        }
        $single = count($secrets) === 1;
        $body = '';
        foreach ($secrets as $name => $value) {
            $body .= ($single ? '' : "$name=") . $value . "\n";
        }
        fwrite($this->handle, $body);
        fclose($this->handle);
        $this->handle = null;
        $this->done = true;
        @chmod($this->path, 0600);
    }

    public function discard(): void
    {
        if ($this->done) {
            return;
        }
        if ($this->handle !== null) {
            fclose($this->handle);
            $this->handle = null;
        }
        @unlink($this->path);
        $this->done = true;
    }
}
