<?php

declare(strict_types=1);

namespace ThreadCare\Release;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Builds the package of a release: the program, the autoloader of a `composer install --no-dev`, the connectors for the sites and
 * `release.json`. The same sources give the same bytes: sorted names, one fixed time, fixed modes, the version stamped into
 * `Version::CURRENT`. Nothing here runs the program or Composer; the tool `tools/build-release.php` makes the vendor directory.
 */
final class ReleaseBuilder
{
    /** 2026-01-01 00:00:00 UTC, the time of every file in a package. */
    public const int TIME = 1767225600;

    /** What of the repository goes into a release: directories and single files. */
    private const array PROGRAM = ['bin', 'public', 'satellites', 'src', 'stub'];
    private const array FILES = ['.htaccess', 'composer.json', 'LICENSE', 'README.md', 'INSTALL.md', 'CHANGELOG.md', 'docs/WEB.md', 'docs/CONNECTOR.md'];
    private const array EXECUTABLE = ['bin/threadcare'];

    /** @param string $vendor a directory made by `composer install --no-dev` */
    public function __construct(
        private readonly string $root,
        private readonly string $vendor,
        private readonly int $dataFormat,
        private readonly int $time = self::TIME,
    ) {
    }

    /** @param int $base the length of what the ZIP lies behind (the program of the installer), for the offsets */
    public function build(string $version, int $base = 0): Package
    {
        if (!Manifest::isVersion($version)) {
            throw new PackageException("Not a version: $version");
        }
        $files = [];
        foreach (self::PROGRAM as $directory) {
            foreach ($this->tree("$this->root/$directory", $directory) as $name => $path) {
                $files[$name] = $this->read($path);
            }
        }
        // the file that opens public/ of a checkout would open a release that lies under a web root: in a package it is only the
        // template for the .htaccess of the document root
        $files['stub/htaccess'] = $files['public/.htaccess'] ?? throw new PackageException('public/.htaccess is missing.');
        unset($files['public/.htaccess']);
        foreach (self::FILES as $name) {
            $files[$name] = $this->read("$this->root/$name");
        }
        foreach ($this->tree($this->vendor, 'vendor') as $name => $path) {
            $files[$name] = $this->read($path);
        }
        foreach ($this->connectors() as $name => $zip) {
            $files["connectors/$name"] = $zip;
        }
        $files['src/Core/Version.php'] = $this->stamp($files['src/Core/Version.php'] ?? '', $version);

        ksort($files, SORT_STRING);
        $list = [];
        $zip = new ZipWriter($this->time, $base);
        foreach ($files as $name => $data) {
            $mode = in_array($name, self::EXECUTABLE, true) ? 0755 : 0644;
            $list[$name] = ['sha256' => hash('sha256', $data), 'size' => strlen($data), 'mode' => $mode];
            $zip->addFile($name, $data, $mode);
        }
        $manifest = new Manifest($version, $this->dataFormat, $list);
        $zip->addFile(Manifest::FILE, $manifest->toJson());
        $bytes = $zip->bytes();

        return new Package($manifest, $bytes, hash('sha256', $bytes));
    }

    /**
     * extendant.json, an attachment of the release beside the archives: it tells the website which of them is which, so that
     * it can offer the connectors to the sites as updates.
     */
    public function extendant(): string
    {
        $packages = [];
        foreach (array_keys($this->connectors()) as $name) {
            if (preg_match('/^threadcare-connector-(joomla|wordpress)-(.+)\.zip$/D', $name, $match) !== 1) {
                throw new PackageException("Not the archive of a connector: $name");
            }
            [, $system, $version] = $match;
            $packages[] = ['type' => $system, 'element' => $system === 'joomla' ? 'threadcare' : 'threadcare-connector', 'version' => $version, 'zip' => $name]
                + ($system === 'joomla' ? ['targetplatform' => '[56]\\..*'] : [])
                + $this->words($system);
        }

        return json_encode(['type' => 'download', 'element' => 'threadcare', 'name' => 'ThreadCare', 'packages' => $packages], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * What people are to read about a connector, in plain words: a system's list of updates shows what the update file says,
     * and the website cannot resolve the language keys of a manifest.
     *
     * @return array{name?: string, description?: string} what the connector's own files say
     */
    private function words(string $system): array
    {
        if ($system === 'joomla') {
            $file = "$this->root/satellites/joomla/plg_system_threadcare/language/en-GB/plg_system_threadcare.sys.ini";
            $strings = is_file($file) ? (parse_ini_string($this->read($file), false, INI_SCANNER_RAW) ?: []) : [];
            $found = ['name' => $strings['PLG_SYSTEM_THREADCARE'] ?? null, 'description' => $strings['PLG_SYSTEM_THREADCARE_DESCRIPTION'] ?? null];
        } else {
            $php = $this->read("$this->root/satellites/wordpress/threadcare-connector/threadcare-connector.php");
            $found = [
                'name' => preg_match('/^ \* Plugin Name: (.+?)\s*$/m', $php, $m) === 1 ? $m[1] : null,
                'description' => preg_match('/^ \* Description: (.+?)\s*$/m', $php, $m) === 1 ? $m[1] : null,
            ];
        }

        // INI_SCANNER_RAW keeps the quotes of a value
        return array_filter(array_map(static fn (mixed $value): string => is_string($value) ? trim($value, '"') : '', $found), static fn (string $value): bool => $value !== '');
    }

    /** @return array<string, string> the installable archives of the two connectors, by name */
    private function connectors(): array
    {
        $out = [];
        $joomla = "$this->root/satellites/joomla/plg_system_threadcare";
        $xml = $this->read("$joomla/threadcare.xml");
        $wordpress = "$this->root/satellites/wordpress/threadcare-connector";
        $php = $this->read("$wordpress/threadcare-connector.php");
        $systems = [
            ['threadcare-connector-joomla-%s', '', $joomla, preg_match('#<version>([^<]+)</version>#', $xml, $m1) === 1 ? $m1[1] : ''],
            ['threadcare-connector-wordpress-%s', 'threadcare-connector/', $wordpress, preg_match('#^ \* Version: (\S+)#m', $php, $m2) === 1 ? $m2[1] : ''],
        ];
        foreach ($systems as [$pattern, $folder, $source, $version]) {
            if ($version === '') {
                throw new PackageException("A connector has no version: $source");
            }
            $zip = new ZipWriter($this->time);
            $files = [];
            foreach ([$source => '', "$this->root/satellites/shared" => 'shared/'] as $directory => $prefix) {
                foreach ($this->tree((string) $directory, rtrim($prefix, '/')) as $name => $path) {
                    $files[$folder . $name] = $path;
                }
            }
            ksort($files, SORT_STRING);
            foreach ($files as $name => $path) {
                $zip->addFile($name, $this->read($path));
            }
            $out[sprintf($pattern, $version) . '.zip'] = $zip->bytes();
        }

        return $out;
    }

    /** @return array<string, string> name inside the package => path, the files below a directory, sorted */
    private function tree(string $directory, string $prefix): array
    {
        if (!is_dir($directory)) {
            throw new PackageException("Missing: $directory");
        }
        $out = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (!$file->isFile() || $file->isLink()) {
                continue;
            }
            $inside = str_replace('\\', '/', substr($file->getPathname(), strlen($directory) + 1));
            $out[($prefix === '' ? '' : $prefix . '/') . $inside] = $file->getPathname();
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    private function read(string $path): string
    {
        $data = @file_get_contents($path);
        if ($data === false) {
            throw new PackageException("Cannot read: $path");
        }

        return $data;
    }

    private function stamp(string $source, string $version): string
    {
        $count = 0;
        $stamped = preg_replace("/(const string CURRENT = ')[^']*(';)/", '${1}' . $version . '${2}', $source, 1, $count);
        if ($stamped === null || $count !== 1) {
            throw new PackageException('src/Core/Version.php has no CURRENT to stamp.');
        }

        return $stamped;
    }
}
