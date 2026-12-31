<?php

declare(strict_types=1);

namespace Distill\Tests;

use Distill\Distill;
use Distill\Entry;
use Distill\Exception\InvalidArgumentException;
use Distill\Exception\IO\Exception as IOException;
use Distill\Exception\IO\Input\ChecksumException;
use Distill\Exception\IO\Input\FileCorruptedException;
use Distill\Exception\IO\Input\FileNotFoundException;
use Distill\Exception\IO\Input\LimitExceededException;
use Distill\Exception\IO\Input\PasswordException;
use Distill\Exception\Method\OperationNotSupportedException;
use Distill\ExtractOptions;
use Distill\Extractor\LimitGuard;
use Distill\Format;
use Distill\Format\ComposedFormatInterface;
use Distill\Method;
use Distill\Method\ListMethodInterface;
use Distill\Method\OptionsMethodInterface;
use PHPUnit\Framework\Attributes\DataProvider;

class OptionsTest extends TestCase
{
    private const PASSWORD = 'it\'s a "password"';

    private const FILES = [
        '1.txt' => 11,
        '2.txt' => 11,
        '3.txt' => 11,
        'level2/4.txt' => 11,
        'level2/level3/5.txt' => 11,
    ];

    protected Distill $distill;

    protected string $target;

    public function setUp(): void
    {
        parent::setUp();

        $this->distill = new Distill();
        $this->target = $this->getTemporaryPath().'/target';
    }

    public function testInvalidOptions()
    {
        foreach (['maxSize', 'maxFiles', 'maxRatio'] as $name) {
            foreach ([0, -1] as $value) {
                try {
                    new ExtractOptions(...[$name => $value]);
                    $this->fail('The option should not be valid');
                } catch (InvalidArgumentException) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    public function testMaxExtractedSize()
    {
        $this->assertNull((new ExtractOptions())->getMaxExtractedSize(100));
        $this->assertSame(50, (new ExtractOptions(maxSize: 50))->getMaxExtractedSize(100));
        $this->assertSame(150, (new ExtractOptions(maxRatio: 1.5))->getMaxExtractedSize(100));
        $this->assertSame(50, (new ExtractOptions(maxSize: 50, maxRatio: 1.5))->getMaxExtractedSize(100));
        $this->assertSame(PHP_INT_MAX, (new ExtractOptions(maxRatio: PHP_INT_MAX))->getMaxExtractedSize(100));
    }

    #[DataProvider('getChecksumFiles')]
    public function testChecksum(string $name)
    {
        $file = $this->filesPath.$name;
        $checksum = hash_file('sha256', $file);

        // formats without support for other options are also valid
        foreach ([$checksum, strtoupper($checksum)] as $sha256) {
            $this->assertTrue($this->distill->extract($file, $this->target, null, new ExtractOptions(sha256: $sha256)));
            $this->assertUncompressed($this->target, $name);
            $this->filesystem->remove($this->target);
        }
    }

    public static function getChecksumFiles(): array
    {
        return ['zip' => ['file_ok.zip'], 'tar.gz' => ['file_ok.tar.gz'], 'phar' => ['file_ok.phar']];
    }

    public function testFilesWithOtherChecksumAreRejected()
    {
        // the checksum is checked first, even if the format is unknown
        $files = [$this->filesPath.'file_ok.zip', $this->createFile('unknown', 'other contents')];
        $expected = hash('sha256', 'expected');
        $options = new ExtractOptions(sha256: $expected);
        $this->createFile('target/original', 'original');

        foreach ($files as $file) {
            foreach ([
                fn() => $this->distill->extract($file, $this->target, null, $options),
                fn() => $this->distill->extractWithoutRootDirectory($file, $this->target, null, $options),
                fn() => $this->distill->listEntries($file, null, $options),
            ] as $operation) {
                try {
                    $operation();
                    $this->fail('The checksum is not valid');
                } catch (ChecksumException $e) {
                    $this->assertSame($file, $e->getFilename());
                    $this->assertSame($expected, $e->getExpectedChecksum());
                    $this->assertSame(hash_file('sha256', $file), $e->getActualChecksum());
                    $this->assertSame(['.', '..', 'original'], scandir($this->target));
                }
            }
        }
    }

    public function testChecksumWithOtherOptions()
    {
        $file = $this->filesPath.'file_ok.zip';
        $options = new ExtractOptions(maxSize: 1000, include: ['1.txt'], sha256: hash_file('sha256', $file));

        $this->assertFalse($options->isEmpty());
        $this->assertSame($options->sha256, $options->withoutFilters()->sha256);
        $this->assertCount(1, $this->distill->listEntries($file, null, $options));
        $this->assertTrue($this->distill->extract($file, $this->target, null, $options));
        $this->assertSame(['.', '..', '1.txt'], scandir($this->target));
    }

    public function testChecksumOfMissingFiles()
    {
        $this->expectException(FileNotFoundException::class);

        $this->distill->extract($this->target, $this->target, null, new ExtractOptions(sha256: hash('sha256', '')));
    }

    public function testInvalidChecksums()
    {
        foreach (['', 'abc', str_repeat('g', 64), str_repeat('a', 40), str_repeat('a', 64)."\n"] as $checksum) {
            try {
                new ExtractOptions(sha256: $checksum);
                $this->fail('The checksum should not be valid');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * The methods must respect the limits by themselves, while they extract the files.
     */
    public function testAllMethodsCheckTheLimits()
    {
        $tested = [];
        foreach ($this->getMethods() as $method) {
            if (!$method instanceof OptionsMethodInterface || !$method->isSupported()) {
                continue;
            }

            foreach ($this->allFormats as $format) {
                $file = $this->filesPath.'file_ok.'.$format->getExtensions()[0];
                if (!file_exists($file) || !$method->isFormatSupported($format)
                    || !$method->supportsOptions($format, new ExtractOptions(maxSize: 1))) {
                    continue;
                }

                $case = $method->getName().' '.$format->getName();
                $tested[] = $method->getName();

                $target = $this->getTemporaryPath().'/'.count($tested);
                $this->assertTrue($method->extractWithOptions($file, $target, $format, new ExtractOptions(), new LimitGuard($file, $target, 4000000, 100)), $case);

                try {
                    $method->extractWithOptions($file, $target.'b', $format, new ExtractOptions(), new LimitGuard($file, $target.'b', 10, null));
                    $this->fail('The size should be limited: '.$case);
                } catch (LimitExceededException $e) {
                    $this->assertSame(['bytes', 10, $file], [$e->getUnit(), $e->getLimit(), $e->getFilename()], $case);
                }
            }
        }

        foreach ([new Method\Extension\Zip(), new Method\Extension\Zlib(), new Method\Native\TarExtractor(), new Method\Native\GzipExtractor(), new Method\Native\ZipExtractor(), new Method\Native\XzExtractor()] as $method) {
            if ($method->isSupported()) {
                $this->assertContains($method->getName(), $tested);
            }
        }
    }

    #[DataProvider('filesProvider')]
    public function testLimits(string $extension, Format\FormatInterface $format)
    {
        $this->requireOptions($format);
        $file = $this->filesPath.'file_ok.'.$extension;

        foreach ([[new ExtractOptions(maxSize: 54), 'bytes'], [new ExtractOptions(maxFiles: 4), 'files']] as [$options, $unit]) {
            try {
                $this->distill->extract($file, $this->target, null, $options);
                $this->fail('The limit should be exceeded');
            } catch (LimitExceededException $e) {
                $this->assertSame($unit, $e->getUnit());
                $this->assertSame($file, $e->getFilename());
                $this->assertFileDoesNotExist($this->target);
            }
        }

        // the exact values: 5 files of 11 bytes and 2 directories
        $this->assertTrue($this->distill->extract($file, $this->target, null, new ExtractOptions(maxSize: 55, maxFiles: 7)));
        $this->assertUncompressed($this->target, 'file_ok.'.$extension);
        $this->assertSame(['.', '..', '1.txt', '2.txt', '3.txt', 'level2'], scandir($this->target));
    }

    public static function filesProvider(): array
    {
        $files = [];
        foreach ([
            new Format\Simple\Zip(), new Format\Simple\Tar(), new Format\Composed\TarGz(), new Format\Composed\TarBz2(),
            new Format\Composed\TarXz(), new Format\Composed\TarZst(), new Format\Composed\TarLz(), new Format\Composed\TarZ(),
            new Format\Simple\X7z(), new Format\Simple\Rar(), new Format\Simple\Cpio(), new Format\Simple\Iso(),
        ] as $format) {
            $extension = $format instanceof ComposedFormatInterface ? $format->getCanonicalExtension() : $format->getExtensions()[0];
            $files[$extension] = [$extension, $format];
        }
        $files['zip.xz'] = ['zip.xz', new Format\Simple\Xz()];

        return $files;
    }

    #[DataProvider('bombsProvider')]
    public function testBombsAreRejected(string $name, ExtractOptions $options, array $disabledMethods = [], ?Format\FormatInterface $format = null)
    {
        foreach ($disabledMethods as $method) {
            $this->distill->disableMethod($method::getName());
        }
        $format ??= new Format\Simple\Gz();
        $this->requireOptions($format);
        if (!$this->distill->isFormatSupported($format)) {
            $this->markTestSkipped('There are no other methods');
        }

        $zeros = str_repeat("\0", 5000000);
        $contents = match ($name) {
            'data.gz' => gzencode($zeros),
            'data.zip' => $this->createZip(['a' => $zeros]),
            // it says that it has 10 bytes
            'false.zip' => str_replace(pack('V', 5000000), pack('V', 10), $this->createZip(['a' => $zeros])),
            'nested.zip.gz' => gzencode($this->createZip(['a' => $zeros])),
            'nested.gz.gz.gz' => gzencode(gzencode(gzencode($zeros))),
            'data.tar.gz' => gzencode($this->createTar('a', $zeros)),
            'upload' => gzencode($this->createTar('a', $zeros)),
        };
        $file = $this->createFile($name, $contents);

        try {
            $this->distill->extract($file, $this->target, null, $options);
            $this->fail('The file should be rejected');
        } catch (LimitExceededException|FileCorruptedException $e) {
            // false sizes may also be detected as an error of the file
            if ('false.zip' !== $name) {
                $this->assertInstanceOf(LimitExceededException::class, $e);
            }
            $this->assertSame($file, $e->getFilename());
            $this->assertFileDoesNotExist($this->target);
        }
    }

    public static function bombsProvider(): array
    {
        $size = new ExtractOptions(maxSize: 100000);
        $ratio = new ExtractOptions(maxRatio: 100);
        $extensions = [Method\Extension\Zip::class, Method\Extension\Zlib::class];

        return [
            'gz' => ['data.gz', $size],
            'gz ratio' => ['data.gz', $ratio],
            'gz with commands' => ['data.gz', $size, $extensions],
            'gz in PHP' => ['data.gz', $size, [...$extensions, Method\Command\GnuGzip::class, Method\Command\X7Zip::class]],
            'zip' => ['data.zip', $size, [], new Format\Simple\Zip()],
            'zip ratio' => ['data.zip', $ratio, [], new Format\Simple\Zip()],
            'false size' => ['false.zip', $size, [], new Format\Simple\Zip()],
            'false size with 7zip' => ['false.zip', $size, [...$extensions, Method\Command\Unzip::class], new Format\Simple\Zip()],
            'false size with unzip' => ['false.zip', $size, [...$extensions, Method\Command\X7Zip::class], new Format\Simple\Zip()],
            'nested zip' => ['nested.zip.gz', $size, [], new Format\Simple\Zip()],
            'nested gz' => ['nested.gz.gz.gz', $size],
            'tar.gz' => ['data.tar.gz', $size],
            'tar.gz ratio' => ['data.tar.gz', $ratio],
            'detected tar.gz' => ['upload', $size],
        ];
    }

    public function testFilesInTheTargetAreKept()
    {
        $this->createFile('target/other.txt', 'other');
        $this->createFile('target/level2/other.txt', 'other');
        $this->createFile('target/1.txt', 'old');
        $file = $this->filesPath.'file_ok.tar';

        try {
            $this->distill->extract($file, $this->target, null, new ExtractOptions(maxSize: 20));
            $this->fail('The limit should be exceeded');
        } catch (LimitExceededException) {
            $this->assertStringEqualsFile($this->target.'/1.txt', 'old');
            $this->assertSame(['.', '..', '1.txt', 'level2', 'other.txt'], scandir($this->target));
        }

        $this->distill->extract($file, $this->target, null, new ExtractOptions(maxSize: 2000));
        $this->assertStringEqualsFile($this->target.'/1.txt', "1.txt file\n");
        $this->assertStringEqualsFile($this->target.'/level2/4.txt', "4.txt file\n");
        $this->assertStringEqualsFile($this->target.'/other.txt', 'other');
        $this->assertStringEqualsFile($this->target.'/level2/other.txt', 'other');
    }

    public function testLinksInTheTargetAreNotFollowed()
    {
        $this->createFile('outside/file', 'original');
        $this->filesystem->mkdir($this->target);
        symlink($this->getTemporaryPath().'/outside', $this->target.'/level2');
        symlink($this->getTemporaryPath().'/outside/file', $this->target.'/1.txt');

        $this->distill->extract($this->filesPath.'file_ok.tar', $this->target, null, new ExtractOptions(maxSize: 2000));

        $this->assertUncompressed($this->target, 'file_ok.tar');
        $this->assertSame(['.', '..', 'file'], scandir($this->getTemporaryPath().'/outside'));
        $this->assertStringEqualsFile($this->getTemporaryPath().'/outside/file', 'original');
    }

    public function testPermissionsAndDatesAreKept()
    {
        $this->skipOnWindows('there are not Unix permissions');

        $file = $this->createFile('data.tar', $this->createTar('dir/', '', '5', '0000555').$this->createTar('dir/run.sh', 'echo', '0', '0000755'));

        $this->assertTrue($this->distill->extract($file, $this->target, null, new ExtractOptions(maxSize: 100)));
        $this->assertSame(0o555, fileperms($this->target.'/dir') & 0o777);
        $this->assertSame(0o755, fileperms($this->target.'/dir/run.sh') & 0o777);
        $this->assertSame(1000000000, filemtime($this->target.'/dir'));
        $this->assertSame(1000000000, filemtime($this->target.'/dir/run.sh'));
        chmod($this->target.'/dir', 0o755);

        // the temporary files must be deleted without permissions too
        try {
            $file = $this->createFile('big.tar', $this->createTar('dir/', '', '5', '0000555').$this->createTar('dir/a', 'a').$this->createTar('b', str_repeat('a', 200)));
            $this->distill->extract($file, $this->target.'2', null, new ExtractOptions(maxSize: 100));
            $this->fail('The limit should be exceeded');
        } catch (LimitExceededException) {
            $this->assertFileDoesNotExist($this->target.'2');
        }
    }

    public function testExtractWithoutRootDirectory()
    {
        $file = $this->filesPath.'file_ok_dir.tar.gz';

        $this->assertTrue($this->distill->extractWithoutRootDirectory($file, $this->target, null, new ExtractOptions(maxSize: 55)));
        $this->assertStringEqualsFile($this->target.'/1.txt', "1.txt file\n");

        $this->expectException(LimitExceededException::class);
        $this->distill->extractWithoutRootDirectory($file, $this->target, null, new ExtractOptions(maxSize: 54));
    }

    public function testOptionsAreNotIgnoredWhenThereIsNoMethodForThem()
    {
        $this->skipOnWindows('there is no shell');

        $this->distill->enableMethod(Method\Command\Unshar::getName());

        try {
            $this->distill->extract($this->filesPath.'file_ok.shar', $this->target, null, new ExtractOptions(maxSize: 1000));
            $this->fail('The option is not supported');
        } catch (OperationNotSupportedException $e) {
            $this->assertInstanceOf(Format\Simple\Shar::class, $e->getFormat());
            $this->assertFileDoesNotExist($this->target);
        }

        // without any option it is the same as null
        $this->assertTrue($this->distill->extract($this->filesPath.'file_ok.shar', $this->target, null, new ExtractOptions()));
    }

    #[DataProvider('filesProvider')]
    public function testListEntries(string $extension, Format\FormatInterface $format)
    {
        $this->requireList($format);

        $files = [];
        foreach ($this->distill->listEntries($this->filesPath.'file_ok.'.$extension) as $entry) {
            $this->assertContains($entry->type, [Entry::TYPE_FILE, Entry::TYPE_DIRECTORY], $entry->name);
            $this->assertFalse($entry->isEncrypted);
            if (Entry::TYPE_FILE === $entry->type) {
                $files[preg_replace('#^\./#', '', $entry->name)] = $entry->size;
                // on Windows the dates of the commands are unknown
                if ('\\' !== DIRECTORY_SEPARATOR || null !== $entry->modificationDate) {
                    $this->assertGreaterThan(2013, (int) $entry->modificationDate->format('Y'));
                }
            }
        }

        ksort($files);
        $this->assertSame(self::FILES, $files);
    }

    public function testFilesAreNotExtractedOutsideTheTarget()
    {
        $name = 'distill'.uniqid().'.txt';
        $absolute = sys_get_temp_dir().DIRECTORY_SEPARATOR.$name;
        $names = ['..\\'.$name, '../'.$name, 'a\\..\\..\\'.$name, $absolute, str_replace('\\', '/', $absolute)];

        $tested = 0;
        foreach ($names as $i => $memberName) {
            $file = $this->createFile($i.'/data.tar', $this->createTar($memberName, 'evil').str_repeat("\0", 1024));
            foreach ($this->getMethods() as $method) {
                if (!$method->isSupported() || !$method->isFormatSupported(new Format\Simple\Tar())) {
                    continue;
                }

                $tested++;
                try {
                    $method->extract($file, dirname($file).'/target', new Format\Simple\Tar());
                } catch (\Exception) {
                    // rejecting the file is also right
                }
                $message = $method->getName().' '.$memberName;
                $this->assertSame([], array_diff(scandir(dirname($file)), ['.', '..', 'data.tar', 'target']), $message);
                $this->assertFileDoesNotExist($absolute, $message);
                $this->filesystem->remove(dirname($file).'/target');
            }
        }
        $this->assertGreaterThan(0, $tested);
    }

    public function testAllMethodsListTheSame()
    {
        $file = $this->createFile('data.tar', $this->createTar('dir/', '', '5').$this->createTar("dir/it's a \"t\303\251st\" \$x.txt", 'hello')
            .$this->createTar('-rf', 'hello').$this->createTar('Path = a', '1').$this->createTar('link', '', '2', '0000777', '-rf').str_repeat("\0", 1024));
        $expected = [
            ['dir', 'directory', 0, 1000000000],
            ["dir/it's a \"t\303\251st\" \$x.txt", 'file', 5, 1000000000],
            ['-rf', 'file', 5, 1000000000],
            ['Path = a', 'file', 1, 1000000000],
            ['link', 'link', null, 1000000000],
        ];

        sort($expected);

        $tested = 0;
        foreach ($this->getMethods() as $method) {
            if (!$method instanceof ListMethodInterface || !$method->isSupported() || !$method->isFormatSupported(new Format\Simple\Tar())) {
                continue;
            }

            $tested++;
            $entries = array_map(fn(Entry $entry): array => [
                rtrim($entry->name, '/'),
                $entry->type,
                // 7zip uses the length of the path
                Entry::TYPE_LINK === $entry->type ? null : $entry->size,
                '\\' === DIRECTORY_SEPARATOR && null === $entry->modificationDate ? 1000000000 : $entry->modificationDate->getTimestamp(),
            ], $method->listEntries($file, new Format\Simple\Tar()));
            // bsdtar sorts them
            sort($entries);
            $this->assertSame($expected, $entries, $method->getName());
        }
        $this->assertGreaterThan(0, $tested);
    }

    public function testListZipDetails()
    {
        $this->requireList(new Format\Simple\Zip());

        foreach ([[], [Method\Extension\Zip::class]] as $disabledMethods) {
            foreach ($disabledMethods as $method) {
                $this->distill->disableMethod($method::getName());
            }
            if ([] !== $disabledMethods && !(new Method\Command\X7Zip())->isSupported()) {
                continue;
            }

            $entries = $this->distill->listEntries($this->filesPath.'file_ok_encrypted.zip');
            $this->assertTrue(end($entries)->isEncrypted);

            $file = $this->createFile('data.zip', $this->createZip(['a' => str_repeat('a', 1000)]));
            [$entry] = $this->distill->listEntries($file);
            $this->assertSame(['a', 'file', 1000, false], [$entry->name, $entry->type, $entry->size, $entry->isEncrypted]);
            $this->assertLessThan(100, $entry->compressedSize);
        }
    }

    public function testListCompressedFile()
    {
        $file = $this->createFile('data.txt.gz', gzencode('contents'));
        [$entry] = $this->distill->listEntries($file);
        $this->assertSame(['data.txt', 'file', null, filesize($file)], [$entry->name, $entry->type, $entry->size, $entry->compressedSize]);

        // it has to be extracted to know that it is not a tar file, so the size is known
        [$entry] = $this->distill->listEntries($this->createFile('upload', gzencode('contents')));
        $this->assertSame(['upload', 8], [$entry->name, $entry->size]);

        $entries = $this->distill->listEntries($this->createFile('upload', gzencode($this->createTar('a', 'b'))));
        $this->assertSame(['a'], array_column($entries, 'name'));
    }

    public function testListLimits()
    {
        $file = $this->createFile('data.tar.gz', gzencode($this->createTar('a', str_repeat("\0", 5000000))));

        $this->assertCount(1, $this->distill->listEntries($file));

        $this->expectException(LimitExceededException::class);
        $this->distill->listEntries($file, null, new ExtractOptions(maxSize: 1000));
    }

    public function testListErrors()
    {
        try {
            $this->distill->listEntries($this->filesPath.'file_fake.tar.gz');
            $this->fail('The file should not be valid');
        } catch (FileCorruptedException $e) {
            $this->assertSame($this->filesPath.'file_fake.tar.gz', $e->getFilename());
        }

        $this->skipOnWindows('there is no shell');
        $this->distill->enableMethod(Method\Command\Unshar::getName());
        $this->expectException(OperationNotSupportedException::class);
        $this->distill->listEntries($this->filesPath.'file_ok.shar');
    }

    public function testListDoesNotLeaveTemporaryFiles()
    {
        $before = glob(sys_get_temp_dir().'/distill-*');
        $this->distill->listEntries($this->filesPath.'file_ok.tar.gz');

        $this->assertSame($before, glob(sys_get_temp_dir().'/distill-*'));
    }

    #[DataProvider('patternsProvider')]
    public function testPatterns(array $include, array $exclude, array $expected)
    {
        $options = new ExtractOptions(include: $include, exclude: $exclude);
        $names = ['a.txt', 'a.json', 'docs/', 'docs/a.json', 'docs/b.txt', 'docs/en/a.json', './x/a.txt', 'docs2/a.json', 'a+b.txt'];

        $this->assertSame($expected, array_values(array_filter($names, $options->matches(...))));
    }

    public static function patternsProvider(): array
    {
        return [
            'none' => [[], [], ['a.txt', 'a.json', 'docs/', 'docs/a.json', 'docs/b.txt', 'docs/en/a.json', './x/a.txt', 'docs2/a.json', 'a+b.txt']],
            'name' => [['a.txt'], [], ['a.txt']],
            'directory' => [['docs'], [], ['docs/', 'docs/a.json', 'docs/b.txt', 'docs/en/a.json']],
            'directory with bar' => [['/docs/'], [], ['docs/', 'docs/a.json', 'docs/b.txt', 'docs/en/a.json']],
            'one level' => [['docs/*.json'], [], ['docs/a.json']],
            'any level' => [['**/*.json'], [], ['a.json', 'docs/a.json', 'docs/en/a.json', 'docs2/a.json']],
            'question mark' => [['?.txt'], [], ['a.txt']],
            'special characters' => [['a+b.txt', '[a].txt'], [], ['a+b.txt']],
            'dot' => [['x'], [], ['./x/a.txt']],
            'exclude' => [[], ['**/*.json', 'x', 'docs'], ['a.txt', 'a+b.txt']],
            'both' => [['docs'], ['docs/en', '**/*.txt'], ['docs/', 'docs/a.json']],
        ];
    }

    public function testInvalidFiltersAndPasswords()
    {
        foreach ([['include' => ['']], ['exclude' => ['/']], ['include' => [1]], ['password' => ''], ['password' => "a\nb"]] as $options) {
            try {
                new ExtractOptions(...$options);
                $this->fail('The option should not be valid');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAllMethodsApplyTheFilters()
    {
        $tested = [];
        $filters = new ExtractOptions(include: ['level2', '1.txt'], exclude: ['level2/level3']);

        foreach ($this->getMethods() as $method) {
            foreach ($this->allFormats as $format) {
                $file = $this->filesPath.'file_ok.'.$format->getExtensions()[0];
                if (!$method instanceof OptionsMethodInterface || !file_exists($file) || !$method->isSupported()
                    || !$method->isFormatSupported($format) || !$method->supportsOptions($format, $filters)) {
                    continue;
                }

                $case = $method->getName().' '.$format->getName();
                $tested[] = $case;
                $target = $this->getTemporaryPath().'/'.count($tested);
                $isTree = $method->extract($file, $target.'all', $format)
                    && file_exists($target.'all/level2/level3/5.txt');

                $this->assertTrue($method->extractWithOptions($file, $target, $format, $filters, new LimitGuard($file, $target, null, null)), $case);
                if ($isTree) {
                    $this->assertSame(['1.txt', 'level2/4.txt'], $this->findFiles($target), $case);
                }

                // nothing selected
                $options = new ExtractOptions(include: ['missing']);
                $this->assertTrue($method->extractWithOptions($file, $target.'b', $format, $options, new LimitGuard($file, $target.'b', null, null)), $case);
                $this->assertSame([], $this->findFiles($target.'b'), $case);
            }
        }

        $this->assertContains('nativetarextractor simpletar', $tested);
        if ((new Method\Command\X7Zip())->isSupported()) {
            $this->assertContains('commandx7zip simplex7z', $tested);
        }
        if ((new Method\Command\Unrar())->isSupported()) {
            $this->assertContains('commandunrar simplerar', $tested);
        }
    }

    #[DataProvider('filesProvider')]
    public function testFilters(string $extension, Format\FormatInterface $format)
    {
        $this->requireList($format);
        $file = $this->filesPath.'file_ok.'.$extension;
        $options = new ExtractOptions(
            maxSize: $this->isOnlyBsdtar($format) ? null : 22,
            include: ['**/*.txt'],
            exclude: ['?.txt', './1.txt', 'level2/5.txt']
        );

        $this->assertTrue($this->distill->extract($file, $this->target, null, $options));
        $this->assertSame(['level2/4.txt', 'level2/level3/5.txt'], $this->findFiles($this->target));

        $entries = array_map(fn(Entry $entry): string => ltrim($entry->name, './'), $this->distill->listEntries($file, null, $options));
        sort($entries);
        $this->assertSame(['level2/4.txt', 'level2/level3/5.txt'], $entries);
    }

    public function testFiltersOfASingleFile()
    {
        foreach (['data.txt.gz', 'upload'] as $name) {
            $file = $this->createFile($name, gzencode('contents'));
            $expected = basename($name, '.gz');

            $this->assertTrue($this->distill->extract($file, $this->target, null, new ExtractOptions(exclude: ['*'])));
            $this->assertSame([], $this->findFiles($this->target));

            $this->assertTrue($this->distill->extract($file, $this->target, null, new ExtractOptions(include: [$expected])));
            $this->assertSame([$expected], $this->findFiles($this->target));
            unlink($this->target.'/'.$expected);
        }
    }

    public function testFiltersWithUnusualNames()
    {
        $this->skipOnWindows('these names are not valid');

        $names = ['-rf', '@list', "it's \"a\" \$x.txt", '[a].txt', "t\303\251st", ' space', 'c*.txt', 'cd.txt', '../evil', 'dir/-rf'];
        $tar = '';
        foreach ($names as $name) {
            $tar .= $this->createTar($name, 'contents');
        }
        $file = $this->createFile('data.tar', $tar.str_repeat("\0", 1024));
        $format = new Format\Simple\Tar();

        foreach ([new Method\Native\TarExtractor(), new Method\Command\X7Zip(), new Method\Command\Bsdtar()] as $method) {
            if (!$method->isSupported()) {
                continue;
            }

            $excluded = ['../evil', 'c*.txt'];
            if ('Darwin' === PHP_OS_FAMILY && $method instanceof Method\Command\X7Zip) {
                // it changes the way in which the accents are encoded
                $excluded[] = "t\303\251st";
            }
            foreach (array_diff($names, $excluded) as $name) {
                $target = $this->getTemporaryPath().'/'.uniqid('', true);
                $method->extractWithOptions($file, $target, $format, new ExtractOptions(include: [$name]), new LimitGuard($file, $target, null, null));
                $this->assertSame([$name], $this->findFiles($target), $method->getName());
            }

            // the "*" is part of the name of the first file
            $target = $this->getTemporaryPath().'/'.uniqid('', true);
            $method->extractWithOptions($file, $target, $format, new ExtractOptions(include: ['c*.txt'], exclude: ['cd.txt']), new LimitGuard($file, $target, null, null));
            $this->assertSame(['c*.txt'], $this->findFiles($target), $method->getName());

            // it must not be written outside the target
            try {
                $target = $this->getTemporaryPath().'/evil-target/target';
                $method->extractWithOptions($file, $target, $format, new ExtractOptions(include: ['..']), new LimitGuard($file, $target, null, null));
            } catch (FileCorruptedException) {
            }
            $this->assertFileDoesNotExist($this->getTemporaryPath().'/evil-target/evil');
        }
    }

    public function testFilesThatCannotBeSelectedAreNotIgnored()
    {
        $method = new Method\Command\X7Zip();
        if (!$method->isSupported()) {
            $this->markTestSkipped('The 7zip command is not installed');
        }

        $file = $this->createFile('data.tar', $this->createTar('"a"', 'contents').str_repeat("\0", 1024));

        $this->expectException(OperationNotSupportedException::class);
        $method->extractWithOptions($file, $this->target, new Format\Simple\Tar(), new ExtractOptions(include: ['"a"']), new LimitGuard($file, $this->target, null, null));
    }

    public function testLinksToFilesThatAreNotSelected()
    {
        $file = $this->createFile('data.tar', $this->createTar('a', 'contents').$this->createTar('b', 'other').$this->createTar('dir/link1', '', '1', '0000644', 'a')
            .$this->createTar('dir/link2', '', '1', '0000644', 'a').$this->createTar('dir/link3', '', '1', '0000644', 'dir/link1'));

        $this->assertTrue($this->distill->extract($file, $this->target, null, new ExtractOptions(include: ['dir'])));

        $this->assertSame(['dir/link1', 'dir/link2', 'dir/link3'], $this->findFiles($this->target));
        foreach (['link1', 'link2', 'link3'] as $link) {
            $this->assertStringEqualsFile($this->target.'/dir/'.$link, 'contents');
        }
    }

    #[DataProvider('encryptedFilesProvider')]
    public function testPasswords(string $name, Format\FormatInterface $format, bool $isListable, string $password = self::PASSWORD)
    {
        $isAnyMethod = false;
        foreach ($this->getMethods() as $method) {
            if (!$method->isSupported() || !$method->isFormatSupported($format)) {
                continue;
            }

            // use only this method
            $distill = new Distill();
            foreach ($this->getMethods() as $other) {
                if ($other->getName() !== $method->getName()) {
                    $distill->disableMethod($other->getName());
                }
            }

            $case = $method->getName();
            $file = $this->filesPath.$name;
            if ($method instanceof Method\Command\Bsdtar) {
                // it does not support passwords, and does not always know that they are the problem
                foreach ([[null, IOException::class], [new ExtractOptions(password: $password), OperationNotSupportedException::class]] as [$options, $exception]) {
                    try {
                        $distill->extract($file, $this->target.'missing', null, $options);
                        $this->fail('The method does not support passwords: '.$case);
                    } catch (IOException|OperationNotSupportedException $e) {
                        $this->assertInstanceOf($exception, $e);
                    }
                }
                continue;
            }

            if ('commandunzip' === $case && 'file_encrypted_aes.zip' === $name) {
                // it does not support this encryption
                $this->assertFalse($distill->extract($file, $this->target.'missing'));
            } else {
                $this->assertPasswordError(true, $file, fn() => $distill->extract($file, $this->target.'missing'), $case);
            }

            if (!$method instanceof ListMethodInterface || $method instanceof Method\Native\ZipExtractor) {
                try {
                    $distill->extract($file, $this->target, null, new ExtractOptions(password: $password));
                    $this->fail('The method does not support passwords: '.$case);
                } catch (OperationNotSupportedException) {
                    continue;
                }
            }

            $isAnyMethod = true;
            $options = new ExtractOptions(password: $password);
            $wrongOptions = new ExtractOptions(password: 'wrong');
            $target = $this->target.$case;

            $this->assertPasswordError(false, $file, fn() => $distill->extract($file, $target, null, $wrongOptions), $case);
            $this->assertFileDoesNotExist($target);

            $this->assertTrue($distill->extract($file, $target, null, $options), $case);
            $this->assertSame(array_keys(self::FILES), $this->findFiles($target), $case);
            $this->assertStringEqualsFile($target.'/level2/4.txt', "4.txt file\n");

            $options = new ExtractOptions(maxSize: 11, include: ['level2/*.txt'], password: $password);
            $this->assertTrue($distill->extract($file, $target.'filtered', null, $options), $case);
            $this->assertSame(['level2/4.txt'], $this->findFiles($target.'filtered'), $case);

            // list
            $entries = $distill->listEntries($file, null, $options);
            $this->assertSame([['level2/4.txt', true]], array_map(fn(Entry $entry): array => [$entry->name, $entry->isEncrypted], $entries), $case);
            if ($isListable) {
                $this->assertGreaterThanOrEqual(5, count($distill->listEntries($file)), $case);
            } else {
                $this->assertPasswordError(true, $file, fn() => $distill->listEntries($file), $case);
                $this->assertPasswordError(false, $file, fn() => $distill->listEntries($file, null, $wrongOptions), $case);
            }
        }

        if (!$isAnyMethod) {
            $this->markTestSkipped('There are no methods with passwords for this format');
        }
    }

    public static function encryptedFilesProvider(): array
    {
        return [
            'zip' => ['file_encrypted.zip', new Format\Simple\Zip(), true],
            'old zip' => ['file_ok_encrypted.zip', new Format\Simple\Zip(), true, '123456'],
            'zip with AES' => ['file_encrypted_aes.zip', new Format\Simple\Zip(), true],
            '7z' => ['file_encrypted.7z', new Format\Simple\X7z(), true],
            '7z with names' => ['file_encrypted_names.7z', new Format\Simple\X7z(), false],
            'rar' => ['file_encrypted.rar', new Format\Simple\Rar(), true],
            'rar with names' => ['file_encrypted_names.rar', new Format\Simple\Rar(), false],
        ];
    }

    public function testPasswordsAreIgnoredByFilesThatAreNotEncrypted()
    {
        $options = new ExtractOptions(password: 'password');

        foreach (['zip' => new Format\Simple\Zip(), '7z' => new Format\Simple\X7z(), 'rar' => new Format\Simple\Rar(), 'tar.gz' => new Format\Composed\TarGz()] as $extension => $format) {
            if (!$this->distill->isFormatSupported($format) || $this->isOnlyBsdtar($format)) {
                continue;
            }
            $this->assertTrue($this->distill->extract($this->filesPath.'file_ok.'.$extension, $this->target.$extension, null, $options), $extension);
            $this->assertUncompressed($this->target.$extension, 'file_ok.'.$extension);
        }
    }

    public function testEncryptedFileInsideAnother()
    {
        $this->requireOptions(new Format\Simple\Zip());
        $file = $this->createFile('data.zip.gz', gzencode(file_get_contents($this->filesPath.'file_encrypted.zip')));

        $this->assertPasswordError(true, $file, fn() => $this->distill->extract($file, $this->target));
        $this->assertTrue($this->distill->extract($file, $this->target, null, new ExtractOptions(password: self::PASSWORD)));
        $this->assertStringEqualsFile($this->target.'/1.txt', "1.txt file\n");
    }

    public function testPasswordsAreNotVisibleInTheCommands()
    {
        $method = new class extends Method\Command\X7Zip {
            public array $commands = [];

            protected function executeCommand(string|array $command, & $output = null, ?string $directory = null): int
            {
                $this->commands[] = implode(' ', (array) $command);

                return parent::executeCommand($command, $output, $directory);
            }

            protected function captureToFile(string|array $command, ?string $input = null): array
            {
                $this->commands[] = implode(' ', (array) $command);

                return parent::captureToFile($command, $input);
            }
        };
        if (!$method->isSupported()) {
            $this->markTestSkipped('The 7zip command is not installed');
        }

        $file = $this->filesPath.'file_encrypted.7z';
        $options = new ExtractOptions(include: ['1.txt'], password: self::PASSWORD);
        $this->assertTrue($method->extractWithOptions($file, $this->target, new Format\Simple\X7z(), $options, new LimitGuard($file, $this->target, null, null)));

        $this->assertGreaterThan(2, count($method->commands));
        $this->assertStringNotContainsString('password', implode("\n", $method->commands));
    }

    protected function assertPasswordError(bool $isMissing, string $file, \Closure $function, string $message = ''): void
    {
        try {
            $function();
        } catch (PasswordException $e) {
            $this->assertSame([$isMissing, $file], [$e->isMissing(), $e->getFilename()], $message);

            return;
        }

        $this->fail('The password should not be valid: '.$message);
    }

    /**
     * Finds all the files and links of a directory, without the directories.
     */
    protected function findFiles(string $directory): array
    {
        $files = [];
        if (is_dir($directory)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
                $files[] = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($directory) + 1));
            }
        }
        sort($files);

        return $files;
    }

    /**
     * @return Method\MethodInterface[]
     */
    protected function getMethods(): array
    {
        $methods = [];
        $path = __DIR__.'/../src/Method';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $class = 'Distill\Method'.str_replace('/', '\\', substr($file->getPathname(), strlen($path), -4));
            if (class_exists($class) && is_subclass_of($class, Method\MethodInterface::class) && !(new \ReflectionClass($class))->isAbstract()) {
                $methods[] = new $class();
            }
        }

        return $methods;
    }

    protected function requireOptions(Format\FormatInterface $format): void
    {
        $this->requireInterface($format, OptionsMethodInterface::class);
    }

    /**
     * Checks whether only bsdtar supports a format. It has neither passwords nor filters with limits.
     */
    private function isOnlyBsdtar(Format\FormatInterface $format): bool
    {
        if ($format instanceof ComposedFormatInterface) {
            return false;
        }

        $methods = array_filter($this->getMethods(), fn(Method\MethodInterface $method): bool => $method->isSupported() && $method->isFormatSupported($format));

        return [] === array_filter($methods, fn(Method\MethodInterface $method): bool => !$method instanceof Method\Command\Bsdtar);
    }

    protected function requireList(Format\FormatInterface $format): void
    {
        $this->requireInterface($format, ListMethodInterface::class);
    }

    protected function requireInterface(Format\FormatInterface $format, string $interface): void
    {
        foreach ($format instanceof ComposedFormatInterface ? $format->getComposedFormats() : [$format] as $part) {
            // compressed files are listed without any method
            $isCompressor = $part instanceof Format\Simple\Gz || $format !== $part && !$part instanceof Format\Simple\Tar;
            $partInterface = $isCompressor ? OptionsMethodInterface::class : $interface;

            foreach ($this->getMethods() as $method) {
                if ($method instanceof $partInterface && $method->isSupported() && $method->isFormatSupported($part)) {
                    continue 2;
                }
            }
            $this->markTestSkipped($part->getName().' files are not supported');
        }
    }

    protected function createZip(array $files): string
    {
        if (!extension_loaded('zip')) {
            $this->markTestSkipped('The zip extension is not available');
        }

        $this->filesystem->mkdir($this->getTemporaryPath());
        $path = $this->getTemporaryPath().'/created.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($files as $name => $contents) {
            $zip->addFromString($name, $contents);
        }
        $zip->close();
        $contents = file_get_contents($path);
        unlink($path);

        return $contents;
    }

    protected function createTar(string $name, string $contents, string $type = '0', string $mode = '0000644', string $link = ''): string
    {
        $header = str_pad($name, 100, "\0").$mode."\0"."0000000\0"."0000000\0".sprintf('%011o', strlen($contents))."\0"
            .sprintf('%011o', 1000000000)."\0".'        '.$type.str_pad($link, 100, "\0")."ustar\0"."00";
        $header = str_pad($header, 512, "\0");
        $header = substr_replace($header, sprintf('%06o', array_sum(unpack('C*', $header)))."\0 ", 148, 8);

        return $header.str_pad($contents, 512 * (int) ceil(strlen($contents) / 512), "\0");
    }
}
