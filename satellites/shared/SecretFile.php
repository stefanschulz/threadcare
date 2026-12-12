<?php

/* Part of ThreadCare, GPL-3.0-or-later. PHP 7.4 syntax only. */

declare(strict_types=1);

namespace ThreadCare\Protocol;

use RuntimeException;

/** The secret of a connector, in a PHP file that shows nothing when it is fetched over the web. */
final class SecretFile
{
    /** @var string */
    private $file;

    public function __construct(string $file)
    {
        $this->file = $file;
    }

    /** Null if there is none. */
    public function read(): ?string
    {
        $content = is_file($this->file) ? file_get_contents($this->file) : false;

        return $content !== false && preg_match('/^\/\/ ([0-9a-f]{64})$/m', $content, $match) === 1 ? $match[1] : null;
    }

    public function readOrCreate(): string
    {
        $secret = $this->read();
        if ($secret !== null) {
            return $secret;
        }
        $directory = dirname($this->file);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('The connector cannot make its data directory.');
        }
        $secret = Pairing::secret();
        if (file_put_contents($this->file, "<?php exit;\n// $secret\n", LOCK_EX) === false) {
            throw new RuntimeException('The connector cannot write its secret.');
        }
        @chmod($this->file, 0600);

        return $secret;
    }

    public function delete(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
    }
}
