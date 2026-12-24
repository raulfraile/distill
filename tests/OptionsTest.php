<?php

namespace Distill\Tests;

use Distill\Distill;
use Distill\Entry;
use Distill\Exception\InvalidArgumentException;
use Distill\Exception\IO\Input\FileCorruptedException;
use Distill\Exception\IO\Input\LimitExceededException;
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

        foreach ([new Method\Extension\Zip(), new Method\Extension\Zlib(), new Method\Native\TarExtractor(), new Method\Native\GzipExtractor()] as $method) {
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
        $file = $this->createFile('data.tar', $this->createTar('dir/', '', '5', '0000555').$this->createTar('dir/run.sh', 'echo', '0', '0000755'));

        $this->assertTrue($this->distill->extract($file, $this->target, null, new ExtractOptions(maxSize: 100)));
        $this->assertSame(0555, fileperms($this->target.'/dir') & 0777);
        $this->assertSame(0755, fileperms($this->target.'/dir/run.sh') & 0777);
        $this->assertSame(1000000000, filemtime($this->target.'/dir'));
        $this->assertSame(1000000000, filemtime($this->target.'/dir/run.sh'));
        chmod($this->target.'/dir', 0755);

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
                $this->assertGreaterThan(2013, (int) $entry->modificationDate->format('Y'));
            }
        }

        ksort($files);
        $this->assertSame(self::FILES, $files);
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

        $tested = 0;
        foreach ($this->getMethods() as $method) {
            if (!$method instanceof ListMethodInterface || !$method->isSupported() || !$method->isFormatSupported(new Format\Simple\Tar())) {
                continue;
            }

            $tested++;
            $entries = array_map(fn (Entry $entry): array => [
                rtrim($entry->name, '/'),
                $entry->type,
                // 7zip uses the length of the path
                Entry::TYPE_LINK === $entry->type ? null : $entry->size,
                $entry->modificationDate->getTimestamp(),
            ], $method->listEntries($file, new Format\Simple\Tar()));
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
