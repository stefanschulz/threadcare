<?php

declare(strict_types=1);

namespace ThreadCare\Release;

/**
 * `release.json`, the list of what a release holds: the version, the format of the data it works with, and the SHA-256, the size
 * and the mode of every file. The package is checked against it before a single file of it is used (docs/PHASE4.md 2.5).
 */
final readonly class Manifest
{
    public const string FILE = 'release.json';

    /** @param array<string, array{sha256: string, size: int, mode: int}> $files */
    public function __construct(
        public string $version,
        public int $dataFormat,
        public array $files,
    ) {
    }

    public static function isVersion(string $version): bool
    {
        return preg_match('/^\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?$/', $version) === 1;
    }

    public function toJson(): string
    {
        $files = $this->files;
        ksort($files, SORT_STRING);

        return json_encode(
            ['program' => 'threadcare', 'version' => $this->version, 'dataFormat' => $this->dataFormat, 'files' => $files],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ) . "\n";
    }

    public static function fromJson(string $json): self
    {
        $data = json_decode($json, true);
        if (!is_array($data) || ($data['program'] ?? null) !== 'threadcare') {
            throw new PackageException('Not a ThreadCare release: release.json is missing or says something else.');
        }
        $version = $data['version'] ?? null;
        $format = $data['dataFormat'] ?? null;
        $list = $data['files'] ?? null;
        if (!is_string($version) || !self::isVersion($version) || !is_int($format) || $format < 1 || !is_array($list) || $list === []) {
            throw new PackageException('release.json is not complete.');
        }
        $files = [];
        foreach ($list as $name => $f) {
            $name = (string) $name;
            if (!ZipReader::isSafeName($name) || !is_array($f) || !is_string($f['sha256'] ?? null)
                || preg_match('/^[0-9a-f]{64}$/', $f['sha256']) !== 1 || !is_int($f['size'] ?? null) || !is_int($f['mode'] ?? null)) {
                throw new PackageException('release.json lists a file wrongly: ' . addcslashes($name, "\0..\37"));
            }
            $files[$name] = ['sha256' => $f['sha256'], 'size' => $f['size'], 'mode' => $f['mode']];
        }

        return new self($version, $format, $files);
    }

    /** Reads the manifest of a package. */
    public static function of(ZipReader $zip): self
    {
        $entry = $zip->find(self::FILE);
        if ($entry === null) {
            throw new PackageException('Not a ThreadCare release: release.json is missing.');
        }

        return self::fromJson($zip->contents($entry));
    }

    /**
     * What is wrong with the package against this manifest: a listed file that is missing, different or of another size, and a
     * file that is not listed. Empty means the package is what the manifest says.
     *
     * @return list<string>
     */
    public function problems(ZipReader $zip): array
    {
        $problems = [];
        $files = $zip->files();
        foreach ($this->files as $name => $f) {
            $entry = $files[$name] ?? null;
            if ($entry === null) {
                $problems[] = "missing: $name";
                continue;
            }
            $contents = $zip->contents($entry);
            if (strlen($contents) !== $f['size'] || !hash_equals($f['sha256'], hash('sha256', $contents))) {
                $problems[] = "different: $name";
            }
        }
        foreach ($files as $name => $_) {
            if ($name !== self::FILE && !isset($this->files[$name])) {
                $problems[] = "not listed: $name";
            }
        }

        return $problems;
    }
}
