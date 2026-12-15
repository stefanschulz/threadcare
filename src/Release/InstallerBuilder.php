<?php

declare(strict_types=1);

namespace ThreadCare\Release;

/**
 * Builds `threadcare-install.php`: one file that is a PHP program in front and the release as a ZIP behind it. The program is the
 * classes the installer needs, copied from `src/Release/` with their own namespace blocks (so that no autoloader is needed),
 * and a call of {@see Installer::main()}; it ends at `__halt_compiler()`, so the ZIP is never parsed as PHP. The offsets of the ZIP
 * are written for the length of that program (docs/PHASE4.md section 8, point 3). The program does not depend on the version.
 */
final class InstallerBuilder
{
    /** What the installer needs, in the order it is declared. */
    private const array CLASSES = ['PackageException', 'ZipEntry', 'ZipReader', 'Manifest', 'Check', 'Preflight', 'Home', 'Installer'];

    public function __construct(private readonly string $root)
    {
    }

    public function phpPart(): string
    {
        $code = "<?php\n\n// The web installer of ThreadCare: this file is a PHP program and, behind it, the release as a ZIP archive.\n"
            . "// It needs PHP 8.4 or newer (older versions stop with a syntax error before this file can say so).\n"
            . "// Upload it to an empty directory that is a document root, open it, and follow the pages. It removes itself at the end.\n"
            . "declare(strict_types=1);\n\n";
        foreach (self::CLASSES as $class) {
            $path = $this->root . '/src/Release/' . $class . '.php';
            $source = @file_get_contents($path);
            if ($source === false) {
                throw new PackageException("Cannot read $path");
            }
            $source = (string) preg_replace('/^<\?php\s*/', '', $source, 1);
            $source = (string) preg_replace('/^declare\(strict_types=1\);\s*/m', '', $source, 1);
            $count = 0;
            $source = (string) preg_replace('/^namespace ([^;]+);/m', 'namespace $1 {', $source, 1, $count);
            if ($count !== 1) {
                throw new PackageException("No namespace in $path");
            }
            $code .= rtrim($source) . "\n}\n\n";
        }

        return $code . "namespace {\n    exit(\\ThreadCare\\Release\\Installer::main(__FILE__));\n}\n\n__halt_compiler();";
    }

    /** The installer file for a version: the program and the release behind it. */
    public function build(ReleaseBuilder $releases, string $version): string
    {
        $php = $this->phpPart();

        return $php . $releases->build($version, strlen($php))->bytes;
    }
}
