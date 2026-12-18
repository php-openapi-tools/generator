<?php

declare(strict_types=1);

namespace OpenAPITools\Tests\Generator;

use OpenAPITools\Generator\PathResolver;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use WyriHaximus\TestUtilities\TestCase;

use function chdir;
use function getcwd;
use function mkdir;
use function str_replace;
use function touch;

final class PathResolverTest extends TestCase
{
    private const string CWD = '{cwd}';

    private const string NOT_A_DIRECTORY = 'Configuration location does not exist or is not a directory: ';

    private const string MISSING_AT_ROOT = 'openapi-tools-generator-missing-configuration';

    private string $workingDirectory;

    #[Before]
    public function rememberWorkingDirectory(): void
    {
        $this->workingDirectory = getcwd();
    }

    #[After]
    public function restoreWorkingDirectory(): void
    {
        chdir($this->workingDirectory);
    }

    #[Test]
    #[DataProvider('configurationLocationProvider')]
    public function configurationLocationResolvesDirectories(string $location): void
    {
        $cwd = $this->enterTmpDir();
        mkdir($cwd . '/config/nested', 0777, true);

        self::assertSame($cwd . '/config/', PathResolver::configurationLocation(str_replace(self::CWD, $cwd, $location)));
    }

    /** @return iterable<string, array{string}> */
    public static function configurationLocationProvider(): iterable
    {
        yield 'absolute' => [self::CWD . '/config'];

        yield 'absolute with trailing separator' => [self::CWD . '/config/'];

        yield 'absolute with dot segments' => [self::CWD . '/config/nested/../.'];

        yield 'relative' => ['config'];

        yield 'relative with trailing separator' => ['config/'];

        yield 'relative with current directory prefix' => ['./config'];

        yield 'relative with backslashes' => ['config\\nested\\..'];
    }

    #[Test]
    public function configurationLocationKeepsBackslashesInWorkingDirectory(): void
    {
        $cwd = $this->getTmpDir() . 'back\\slash';
        mkdir($cwd . '/config', 0777, true);
        chdir($cwd);

        self::assertSame(getcwd() . '/config/', PathResolver::configurationLocation('config'));
    }

    #[Test]
    public function configurationLocationResolvesFilesystemRoot(): void
    {
        self::assertSame('/', PathResolver::configurationLocation('/'));
    }

    #[Test]
    public function configurationLocationResolvesRelativeToFilesystemRoot(): void
    {
        chdir('/');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs(self::NOT_A_DIRECTORY . '/' . self::MISSING_AT_ROOT);

        PathResolver::configurationLocation(self::MISSING_AT_ROOT);
    }

    #[Test]
    #[DataProvider('invalidConfigurationLocationProvider')]
    public function configurationLocationRejectsInvalidLocations(string $location, string $message): void
    {
        $cwd = $this->enterTmpDir();
        touch($cwd . '/file');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains(str_replace(self::CWD, $cwd, $message));

        PathResolver::configurationLocation(str_replace(self::CWD, $cwd, $location));
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidConfigurationLocationProvider(): iterable
    {
        yield 'empty' => ['', 'Configuration location must not be empty.'];

        yield 'missing absolute directory' => [self::CWD . '/missing', self::NOT_A_DIRECTORY . self::CWD . '/missing'];

        yield 'missing relative directory' => ['missing', self::NOT_A_DIRECTORY . self::CWD . '/missing'];

        yield 'missing relative directory with backslashes' => ['missing\\nested', self::NOT_A_DIRECTORY . self::CWD . '/missing/nested'];

        yield 'missing relative directory with drive-like segment' => ['missing/c:/nested', self::NOT_A_DIRECTORY . self::CWD . '/missing/c:/nested'];

        yield 'file instead of directory' => ['file', self::NOT_A_DIRECTORY . self::CWD . '/file'];

        yield 'windows drive letter is absolute' => ['C:\\missing', self::NOT_A_DIRECTORY . 'C:/missing'];
    }

    #[Test]
    #[DataProvider('normalizeProvider')]
    public function normalize(string $path, string $expected): void
    {
        self::assertSame($expected, PathResolver::normalize($path));
        self::assertSame($expected, PathResolver::normalize($expected));
    }

    /** @return iterable<string, array{string, string}> */
    public static function normalizeProvider(): iterable
    {
        yield 'empty' => ['', ''];

        yield 'root' => ['/', '/'];

        yield 'current directory' => ['.', ''];

        yield 'absolute' => ['/a/b', '/a/b'];

        yield 'relative' => ['a/b', 'a/b'];

        yield 'trailing separator' => ['/a/b/', '/a/b'];

        yield 'duplicate separators' => ['//a///b', '/a/b'];

        yield 'current directory segments' => ['/a/./b/.', '/a/b'];

        yield 'parent directory segment' => ['/a/b/../c', '/a/c'];

        yield 'leading parent directory' => ['../a', '../a'];

        yield 'consecutive leading parent directories' => ['../../a', '../../a'];

        yield 'parent directories beyond the start' => ['a/../../b', '../b'];

        yield 'backslashes' => ['a\\b\\..\\c', 'a/c'];

        yield 'windows drive' => ['C:\\a\\..\\b', 'C:/b'];

        yield 'windows drive with forward slashes' => ['c:/a/./b/', 'c:/a/b'];

        yield 'windows drive with duplicate separators' => ['C://a', 'C:/a'];

        yield 'windows drive only' => ['C:', 'C:/'];

        yield 'colon inside a segment' => ['/a/b:c', '/a/b:c'];

        yield 'line break after a windows drive' => ["C:/a\n/b", "C:/a\n/b"];
    }

    #[Test]
    #[DataProvider('isWithinProvider')]
    public function isWithin(string $root, string $path, bool $expected): void
    {
        self::assertSame($expected, PathResolver::isWithin($root, $path));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function isWithinProvider(): iterable
    {
        yield 'direct child' => ['/a/b', '/a/b/c', true];

        yield 'nested child' => ['/a/b', '/a/b/c/d', true];

        yield 'root with trailing separator' => ['/a/b/', '/a/b/c', true];

        yield 'unnormalized root' => ['/a/./x/../b', '/a/b/c', true];

        yield 'parent segment staying inside' => ['/a/b', '/a/b/c/../d', true];

        yield 'relative paths' => ['a', 'a/b', true];

        yield 'windows paths' => ['C:\\a', 'C:\\a\\b', true];

        yield 'filesystem root' => ['/', '/a', true];

        yield 'windows drive root' => ['C:\\', 'C:\\a', true];

        yield 'root itself' => ['/a/b', '/a/b', false];

        yield 'parent' => ['/a/b', '/a', false];

        yield 'sibling sharing a prefix' => ['/a/b', '/a/bc', false];

        yield 'parent segment escaping' => ['/a/b', '/a/b/../c', false];

        yield 'different case' => ['/a/B', '/a/b/c', false];

        yield 'other windows drive' => ['C:\\a', 'D:\\a\\b', false];
    }

    /** Switch to a fresh temporary directory and return its resolved path without a trailing separator. */
    private function enterTmpDir(): string
    {
        chdir($this->getTmpDir());

        return getcwd();
    }
}
