<?php

declare(strict_types=1);

namespace OpenAPITools\Tests\Generator;

use Closure;
use OpenAPITools\Configuration\Configuration;
use OpenAPITools\Configuration\Gathering;
use OpenAPITools\Configuration\Package;
use OpenAPITools\Contract\FileGenerator;
use OpenAPITools\Generator\Generator;
use OpenAPITools\Generator\StateManagement;
use OpenAPITools\Representation\Namespaced\Representation;
use OpenAPITools\Tests\Generator\Fixtures\NonPackage;
use OpenAPITools\Utils\File;
use OpenAPITools\Utils\Namespace_;
use OpenAPITools\Utils\State;
use PhpParser\BuilderFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use WyriHaximus\TestUtilities\TestCase;

use function class_exists;
use function copy;
use function file_get_contents;
use function file_put_contents;
use function fileperms;
use function glob;
use function hash;
use function md5;
use function mkdir;
use function preg_match;
use function restore_error_handler;
use function set_error_handler;
use function str_replace;
use function sys_get_temp_dir;
use function umask;
use function uniqid;
use function unlink;

use const DIRECTORY_SEPARATOR;
use const FILE_APPEND;
use const PHP_EOL;

final class GeneratorTest extends TestCase
{
    private const string STATE_FILE = 'etc/state.json';

    private const string FIXTURE_NAMESPACE = 'OpenAPITools\\Tests\\Generator\\Fixture';

    private const string LOADABLE_CLASS = self::FIXTURE_NAMESPACE . '\\LoadableExample';

    #[Test]
    #[DataProvider('generatedFileProvider')]
    public function generateWritesFiles(File $file, string $relativePath, bool $checkContent, string $expectedContent, bool $expectLoaded): void
    {
        $location = $this->location();
        $this->generate($location, [$file]);

        $path = $location . 'generated/' . $relativePath;
        self::assertFileExists($path);
        self::assertSame(md5((string) file_get_contents($path)), $this->state($location)->generatedFiles->get($path)->hash);

        if ($checkContent) {
            self::assertSame($expectedContent, (string) file_get_contents($path));
        }

        if (! $expectLoaded) {
            return;
        }

        self::assertTrue(class_exists(self::LOADABLE_CLASS, false));
    }

    /** @return iterable<string, array{File, string, bool, string, bool}> */
    public static function generatedFileProvider(): iterable
    {
        yield 'php with load' => [
            new File(
                'src',
                self::LOADABLE_CLASS,
                '<?php declare(strict_types=1); namespace OpenAPITools\\Tests\\Generator\\Fixture; final class LoadableExample {}',
                File::DO_LOAD_ON_WRITE,
            ),
            'src/OpenAPITools/Tests/Generator/Fixture/LoadableExample.php',
            false,
            '',
            true,
        ];

        yield 'json without php extension' => [
            new File('', 'composer.json', '{"name":"example/test"}', File::DO_NOT_LOAD_ON_WRITE),
            'composer.json',
            true,
            '{"name":"example/test"}' . PHP_EOL,
            false,
        ];

        $builderFactory = new BuilderFactory();

        yield 'ast contents' => [
            new File(
                'src',
                self::FIXTURE_NAMESPACE . '\\FromAst',
                $builderFactory->namespace('OpenAPITools\\Tests\\Generator\\Fixture')->addStmt(
                    $builderFactory->class('FromAst')->makeFinal()->getNode(),
                )->getNode(),
                File::DO_NOT_LOAD_ON_WRITE,
            ),
            'src/OpenAPITools/Tests/Generator/Fixture/FromAst.php',
            false,
            '',
            false,
        ];

        yield 'fqcn wrapped in namespace separators' => [
            new File(
                'src',
                '\\' . self::FIXTURE_NAMESPACE . '\\Wrapped\\',
                '<?php declare(strict_types=1); namespace OpenAPITools\\Tests\\Generator\\Fixture; final class Wrapped {}',
                File::DO_NOT_LOAD_ON_WRITE,
            ),
            'src/OpenAPITools/Tests/Generator/Fixture/Wrapped.php',
            false,
            '',
            false,
        ];
    }

    #[Test]
    public function generateWritesEveryFile(): void
    {
        $location = $this->location();
        $this->generate($location, [
            new File('', 'first.json', '{}', File::DO_NOT_LOAD_ON_WRITE),
            new File('', 'second.json', '{}', File::DO_NOT_LOAD_ON_WRITE),
        ]);

        self::assertFileExists($location . 'generated/first.json');
        self::assertFileExists($location . 'generated/second.json');
    }

    #[Test]
    public function generateCreatesMissingDirectories(): void
    {
        $location = $this->location();
        $umask    = umask(0);

        try {
            $this->generate($location, [new File('src', 'Nested\\Example', '{}', File::DO_NOT_LOAD_ON_WRITE)]);
        } finally {
            umask($umask);
        }

        self::assertSame(0744, (int) fileperms($location . 'generated/src/Nested') & 0777);
    }

    #[Test]
    #[DataProvider('additionalFileProvider')]
    public function generateTracksAdditionalFiles(string $fileName, bool $createFile, string $contents, string $expectedHash): void
    {
        $location = $this->location();

        if ($createFile) {
            mkdir($location . 'generated', 0777, true);
            file_put_contents($location . 'generated/' . $fileName, $contents);
        }

        $this->generate($location, [], [$fileName]);

        self::assertSame($expectedHash, $this->state($location)->additionalFiles->get($fileName)->hash);
    }

    /** @return iterable<string, array{string, bool, string, string}> */
    public static function additionalFileProvider(): iterable
    {
        yield 'existing file' => [
            'composer.json',
            true,
            '{"name":"tracked/example"}',
            hash('sha3-512', '{"name":"tracked/example"}'),
        ];

        yield 'missing file' => [
            'composer.lock',
            false,
            '',
            '',
        ];
    }

    #[Test]
    public function generateReadsFileUrlSpec(): void
    {
        $location = $this->location();
        $specPath = $location . 'spec.yaml';
        $this->generateWithConfiguration($location, new Configuration(
            new \OpenAPITools\Configuration\State(self::STATE_FILE),
            new Gathering($this->fileUrl($specPath), null, new Gathering\Schemas(true, true)),
            [$this->package([])],
        ));

        self::assertSame(
            hash('sha3-512', (string) file_get_contents($specPath)),
            $this->state($location)->specHash,
        );
    }

    #[Test]
    public function generateRemovesTemporarySpecFile(): void
    {
        $location = $this->location();
        $marker   = uniqid('# temporary spec marker ', true);
        file_put_contents($location . 'spec.yaml', PHP_EOL . $marker . PHP_EOL, FILE_APPEND);

        $this->generate($location, []);

        $files = glob(sys_get_temp_dir() . DIRECTORY_SEPARATOR . '*');
        self::assertIsArray($files);

        // Parallel test runs share the temporary directory, so their files can vanish during this scan
        set_error_handler(static fn (): bool => true);

        try {
            foreach ($files as $file) {
                self::assertStringNotContainsString($marker, (string) file_get_contents($file));
            }
        } finally {
            restore_error_handler();
        }
    }

    #[Test]
    public function generateSkipsNonPackageEntries(): void
    {
        $location = $this->location();
        Generator::generate(new Configuration(
            new \OpenAPITools\Configuration\State(self::STATE_FILE),
            new Gathering('spec.yaml', null, new Gathering\Schemas(true, true)),
            [
                new NonPackage(),
                $this->package([new File('', 'only.json', '{}', File::DO_NOT_LOAD_ON_WRITE)]),
            ],
        ), $location);

        self::assertFileExists($location . 'generated/only.json');
    }

    /** @param Closure(string): mixed $tamper */
    #[Test]
    #[DataProvider('regenerationProvider')]
    public function generateWritesChangedAndMissingFiles(string $contents, Closure $tamper, string $expectedContents): void
    {
        $location = $this->location();
        $path     = $location . 'generated/README.md';

        $this->generate($location, [new File('', 'README.md', '# Example', File::DO_NOT_LOAD_ON_WRITE)]);
        $tamper($path);
        $this->generate($location, [new File('', 'README.md', $contents, File::DO_NOT_LOAD_ON_WRITE)]);

        self::assertSame($expectedContents, (string) file_get_contents($path));
    }

    /** @return iterable<string, array{string, Closure(string): mixed, string}> */
    public static function regenerationProvider(): iterable
    {
        $edit = static fn (string $path): int|false => file_put_contents($path, 'edited');

        yield 'unchanged contents leave the file on disk alone' => ['# Example', $edit, 'edited'];

        yield 'changed contents overwrite the file' => ['# Changed', $edit, '# Changed' . PHP_EOL];

        yield 'deleted file is written again' => ['# Example', unlink(...), '# Example' . PHP_EOL];
    }

    #[Test]
    public function generateRemovesStaleGeneratedFiles(): void
    {
        $location = $this->location();
        $files    = [
            new File(
                'src',
                self::FIXTURE_NAMESPACE . '\\Current',
                '<?php declare(strict_types=1); namespace OpenAPITools\\Tests\\Generator\\Fixture; final class Current {}',
                File::DO_NOT_LOAD_ON_WRITE,
            ),
        ];

        $this->generate($location, $files);

        $keepFile  = $location . 'generated/src/OpenAPITools/Tests/Generator/Fixture/Current.php';
        $staleFile = $location . 'generated/src/OpenAPITools/Tests/Generator/Fixture/Stale.php';
        copy($keepFile, $staleFile);

        $this->saveState($location, static function (State $state) use ($keepFile, $staleFile, $location): void {
            $state->generatedFiles->upsert($keepFile, md5((string) file_get_contents($keepFile)));
            $state->generatedFiles->upsert(
                $location . 'generated/src/./OpenAPITools/Tests/Generator/Fixture/../Fixture/Stale.php',
                md5((string) file_get_contents($staleFile)),
            );
        });

        $this->generate($location, $files);

        self::assertFileDoesNotExist($staleFile);
        self::assertFileExists($keepFile);
    }

    #[Test]
    public function generateRemovesStaleFilesAfterSkippingMissingOnes(): void
    {
        $location  = $this->location();
        $missing   = $location . 'generated/missing-stale.json';
        $staleFile = $location . 'generated/stale.json';

        $this->saveState($location, static function (State $state) use ($missing, $staleFile): void {
            $state->generatedFiles->upsert($missing, md5('stale'));
            $state->generatedFiles->upsert($staleFile, md5('stale'));
        });
        file_put_contents($staleFile, 'stale');

        $this->generate($location, [new File('', 'keep.json', '{}', File::DO_NOT_LOAD_ON_WRITE)]);

        self::assertFileDoesNotExist($staleFile);
        self::assertFalse($this->state($location)->generatedFiles->has($missing));
        self::assertFalse($this->state($location)->generatedFiles->has($staleFile));
    }

    #[Test]
    public function generateClearsPersistedAdditionalFiles(): void
    {
        $location = $this->location();

        $this->saveState($location, static function (State $state): void {
            $state->additionalFiles->upsert('composer.json', 'previous-hash');
        });

        $this->generate($location, []);

        self::assertFalse($this->state($location)->additionalFiles->has('composer.json'));
    }

    #[Test]
    #[DataProvider('blankFqcnProvider')]
    public function generateThrowsWhenFqcnIsBlank(string $fqcn): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Generated file FQCN must not be empty.');

        $this->generate($this->location(), [new File('', $fqcn, '{}', File::DO_NOT_LOAD_ON_WRITE)]);
    }

    /** @return iterable<string, array{string}> */
    public static function blankFqcnProvider(): iterable
    {
        yield 'empty' => [''];

        yield 'whitespace' => [" \t\n"];
    }

    #[Test]
    public function generateThrowsWhenFilePathEscapesOutputDirectory(): void
    {
        $location = $this->location();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('File path escapes package output directory: ' . $location . 'outside');

        $this->generate($location, [
            new File('..', 'outside', '{}', File::DO_NOT_LOAD_ON_WRITE),
        ]);
    }

    #[Test]
    public function generateThrowsWhenConfigurationLocationDoesNotExist(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Configuration location does not exist or is not a directory:');

        Generator::generate($this->configuration([]), $this->location() . 'missing/');
    }

    #[Test]
    public function generateThrowsWhenSpecIsUnreadable(): void
    {
        set_error_handler(static fn (): bool => true);

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessageIs('Could not read spec: file:///does-not-exist/spec.yaml');

            Generator::generate(
                new Configuration(
                    new \OpenAPITools\Configuration\State(self::STATE_FILE),
                    new Gathering('file:///does-not-exist/spec.yaml', null, new Gathering\Schemas(true, true)),
                    [$this->package([])],
                ),
                $this->location(),
            );
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @param list<File>   $files
     * @param list<string> $additionalFiles
     */
    private function generate(string $location, array $files, array $additionalFiles = []): void
    {
        Generator::generate($this->configuration($files, $additionalFiles), $location);
    }

    private function generateWithConfiguration(string $location, Configuration $configuration): void
    {
        Generator::generate($configuration, $location);
    }

    /**
     * @param list<File>   $files
     * @param list<string> $additionalFiles
     */
    private function configuration(array $files, array $additionalFiles = []): Configuration
    {
        return new Configuration(
            new \OpenAPITools\Configuration\State(self::STATE_FILE),
            new Gathering('spec.yaml', null, new Gathering\Schemas(true, true)),
            [$this->package($files, $additionalFiles)],
        );
    }

    /**
     * @param list<File>   $files
     * @param list<string> $additionalFiles
     */
    private function package(array $files, array $additionalFiles = []): Package
    {
        return new Package(
            new Package\Metadata('Example', 'Generated example package', []),
            'api-clients',
            'example',
            null,
            null,
            null,
            new Package\Templates(__DIR__ . '/templates', []),
            new Package\Destination('generated', 'src', 'tests'),
            new Namespace_(self::FIXTURE_NAMESPACE, self::FIXTURE_NAMESPACE . '\\Tests'),
            new Package\QA(
                phpcs: new Package\QA\Tool(true, null),
                phpstan: new Package\QA\Tool(true, null),
                psalm: new Package\QA\Tool(false, null),
            ),
            new Package\State($additionalFiles),
            [$this->generator($files)],
        );
    }

    /** @param list<File> $files */
    private function generator(array $files): FileGenerator
    {
        return new readonly class ($files) implements FileGenerator {
            /** @param list<File> $files */
            public function __construct(
                private array $files,
            ) {
            }

            /** @return iterable<File> */
            public function generate(\OpenAPITools\Contract\Package $package, Representation $representation): iterable
            {
                unset($package, $representation);

                yield from $this->files;
            }
        };
    }

    private function location(): string
    {
        $location = $this->getTmpDir();
        copy(__DIR__ . '/fixtures/spec.yaml', $location . 'spec.yaml');

        return $location;
    }

    private function fileUrl(string $path): string
    {
        $path = str_replace('\\', '/', $path);

        if (preg_match('#^[A-Za-z]:/#', $path) === 1) {
            return 'file:///' . $path;
        }

        return 'file://' . $path;
    }

    private function state(string $location): State
    {
        return State::deserialize((string) file_get_contents($location . 'generated/' . self::STATE_FILE));
    }

    private function saveState(string $location, callable $configure): void
    {
        $configuration = $this->configuration([]);
        $package       = $configuration->packages[0];
        self::assertInstanceOf(Package::class, $package);

        $state = State::initialize();
        $configure($state);

        new StateManagement($location, $configuration)->save($package, new State(
            hash('sha3-512', (string) file_get_contents($location . 'spec.yaml')),
            $state->generatedFiles,
            $state->additionalFiles,
        ));
    }
}
