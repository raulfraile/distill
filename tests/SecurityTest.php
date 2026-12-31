<?php

declare(strict_types=1);

namespace Distill\Tests;

use Distill\Distill;
use Distill\Exception\IO\Input\FileCorruptedException;
use Distill\Exception\IO\Input\LimitExceededException;
use Distill\ExtractOptions;
use Distill\Extractor\Extractor;
use Distill\Format;
use Distill\Format\FormatChain;
use Distill\Format\FormatInterface;
use Distill\Format\Simple\Tar;
use Distill\Method\Native\TarExtractor;
use Distill\SupportChecker;

class SecurityTest extends TestCase
{
    private string $target;

    public function setUp(): void
    {
        parent::setUp();

        $this->target = $this->getTemporaryPath().'/target';
    }

    /**
     * A previous file could have created links to any place.
     */
    public function testLinksInTheTargetAreNotFollowed()
    {
        $this->skipOnWindows('PHP may not be able to create links');
        $tested = 0;
        foreach (['tar', 'zip', 'gz', 'bz2', 'xz', 'zst', 'lz', 'cpio', '7z', 'cab', 'ar'] as $extension) {
            foreach ($this->getDistills($extension) as $name => $distill) {
                $tested++;
                $path = $this->getTemporaryPath().'/'.$tested;
                $this->createFile($tested.'/outside/file', 'original');
                $this->filesystem->mkdir($path.'/target');
                // names of the files, and of the directory
                foreach (['1.txt', 'file_ok', '2.txt', 'level2/4.txt'] as $file) {
                    @symlink($path.'/outside/file', $path.'/target/'.$file);
                }
                symlink($path.'/outside', $path.'/target/level2');

                $this->assertTrue($distill->extract($this->filesPath.'file_ok.'.$extension, $path.'/target'));

                $this->assertSame(['.', '..', 'file'], scandir($path.'/outside'), $extension.' '.$name);
                $this->assertStringEqualsFile($path.'/outside/file', 'original', $extension.' '.$name);
            }
        }
        $this->assertGreaterThan(0, $tested);
    }

    /**
     * escapeshellarg() removes these bytes, so the commands would use the other file.
     */
    public function testNamesWithInvalidCharacters()
    {
        $this->createFile('source/file.tar', $this->createTarContents(['wrong' => 'wrong']));
        $file = $this->getTemporaryPath()."/source/file\xe9.tar";
        if (false === @file_put_contents($file, $this->createTarContents(['right' => 'right'])) || !in_array("file\xe9.tar", scandir(dirname($file)), true)) {
            $this->markTestSkipped('The file system does not support this name');
        }

        $options = new ExtractOptions(sha256: hash_file('sha256', $file));
        foreach ($this->getDistills('tar') as $name => $distill) {
            $target = $this->target.$name;
            try {
                $distill->extract($file, $target, null, $options);
                $this->assertSame(['.', '..', 'right'], scandir($target), $name);
            } catch (FileCorruptedException) {
                // some commands cannot open it
                $this->assertFileDoesNotExist($target.'/wrong', $name);
            }
        }
    }

    public function testFiltersWithEquivalentNames()
    {
        $names = ['a//evil.php', 'a/./evil.php', './/a/evil.php', 'a/b/../evil.php', '/a/evil.php', 'a/evil.php/'];
        $options = new ExtractOptions(exclude: ['a/*.php']);
        $files = [];
        foreach ($names as $i => $name) {
            $this->assertFalse($options->matches($name), $name);
            $files[] = $this->createFile($i.'.tar', $this->createTarContents(['ok' => 'ok', $name => 'evil']));

            if (extension_loaded('zip') && !str_ends_with($name, '/')) {
                $zip = new \ZipArchive();
                $zip->open($files[] = $this->getTemporaryPath().'/'.$i.'.zip', \ZipArchive::CREATE);
                $zip->addFromString('ok', 'ok');
                $zip->addFromString($name, 'evil');
                $zip->close();
            }
        }
        $this->assertTrue($options->matches('a/b/evil.php'));
        $this->assertFalse((new ExtractOptions(exclude: ['./a//b/']))->matches('a/b/c'));

        foreach ($files as $file) {
            foreach ($this->getDistills(pathinfo($file, PATHINFO_EXTENSION)) as $name => $distill) {
                $target = $file.$name;
                try {
                    $distill->extract($file, $target, null, $options);
                } catch (\Exception) {
                    // rejecting the file is also right
                }
                $this->assertFileDoesNotExist($target.'/a/evil.php', $file.' '.$name);
            }
        }
    }

    public function testExtractedFilesAreSecured()
    {
        $this->skipOnWindows('there are not Unix permissions');
        $directory = dirname($this->createFile('directory/setuid', 'program'));
        chmod($directory.'/setuid', 0o6755);
        $this->createFile('directory/closed/setuid', 'program');
        chmod($directory.'/closed/setuid', 0o4711);
        $this->createFile('directory/closed/excluded', '');
        chmod($directory.'/closed', 0o500);
        touch($directory.'/closed', 1000000000);
        symlink('missing', $directory.'/link');
        if (function_exists('posix_mkfifo')) {
            posix_mkfifo($directory.'/pipe', 0o666);
        }

        $this->filesystem->secureContents($directory, fn(string $name): bool => 'closed/excluded' === $name);

        clearstatcache();
        $files = array_values(array_diff(scandir($directory), ['.', '..']));
        $this->assertSame(['closed', 'link', 'setuid'], $files);
        $this->assertSame(0o755, fileperms($directory.'/setuid') & 0o7777);
        $this->assertSame(0o500, fileperms($directory.'/closed') & 0o7777);
        $this->assertSame(1000000000, filemtime($directory.'/closed'));
        $this->assertSame(['.', '..', 'setuid'], scandir($directory.'/closed'));
        $this->assertSame(0o711, fileperms($directory.'/closed/setuid') & 0o7777);
        chmod($directory.'/closed', 0o700);
    }

    /**
     * With this mode only Cpio keeps it, so it has to be tested with the whole process.
     */
    public function testSetuidFilesAreNotExtracted()
    {
        $this->skipOnWindows('there are not Unix permissions');
        $fields = [1, 0o106755, 0, 0, 1, 1000000000, 4, 0, 0, 0, 0, 5, 0];
        $end = [0, 0, 0, 0, 1, 0, 0, 0, 0, 0, 0, 11, 0];
        $file = $this->createFile('data.cpio', '070701'.vsprintf(str_repeat('%08X', 13), $fields)."file\0\0evil"
            .'070701'.vsprintf(str_repeat('%08X', 13), $end)."TRAILER!!!\0\0\0\0");

        $tested = 0;
        foreach ($this->getDistills('cpio') as $name => $distill) {
            $tested++;
            $this->assertTrue($distill->extract($file, $this->target.$name), $name);
            $this->assertSame(0, fileperms($this->target.$name.'/file') & 0o7000, $name);
        }
        if (0 === $tested) {
            $this->markTestSkipped('There are no methods for cpio files');
        }
    }

    /**
     * The list must stop when there are too many files, instead of keeping all of them in memory.
     */
    public function testListsAreLimited()
    {
        $file = $this->createFile('data.tar', $this->createTarContents(array_fill_keys(array_map(fn(int $i): string => 'file'.$i, range(1, 500)), '')));
        $options = new ExtractOptions(maxFiles: 10);

        foreach ($this->getDistills('tar') as $name => $distill) {
            foreach (['extract', 'listEntries'] as $operation) {
                try {
                    'extract' === $operation
                        ? $distill->extract($file, $this->target, null, $options)
                        : $distill->listEntries($file, null, $options);
                    $this->fail('There are too many files: '.$name);
                } catch (LimitExceededException $e) {
                    $this->assertSame(10, $e->getLimit(), $name);
                } catch (\Distill\Exception\Method\OperationNotSupportedException) {
                    $this->addToAssertionCount(1);
                }
            }
        }

        $read = 0;
        $method = new TarExtractor();
        $method->setEntryFilter(function () use (&$read): bool {
            if (++$read > 10) {
                throw new \OverflowException();
            }

            return true;
        });
        try {
            $method->listEntries($file, new Format\Simple\Tar());
            $this->fail('It should stop');
        } catch (\OverflowException) {
            $this->assertSame(11, $read);
        }

        // the limit is only for the selected files
        $this->assertCount(1, (new Distill())->listEntries($file, null, new ExtractOptions(maxFiles: 1, include: ['file400'])));
    }

    public function testTemporaryDirectoriesArePrivate()
    {
        $this->filesystem->mkdir($this->getTemporaryPath());
        $directory = $this->filesystem->createPrivateDirectory($this->getTemporaryPath());

        $this->assertDirectoryExists($directory);
        $this->assertNotSame($directory, $this->filesystem->createPrivateDirectory($this->getTemporaryPath()));
        if ('\\' !== DIRECTORY_SEPARATOR) {
            $this->assertSame(0o700, fileperms($directory) & 0o777);
        }

        // nothing is left in the system directory
        $getDirectories = fn(): array => glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'.distill-*');
        $before = $getDirectories();
        (new Distill())->extractWithoutRootDirectory($this->filesPath.'file_ok_dir.zip', $this->target);
        (new Distill())->listEntries($this->filesPath.'file_ok.tar.gz');
        $this->assertSame([], array_diff($getDirectories(), $before));
    }

    public function testTheTargetIsNotReplaced()
    {
        $this->skipOnWindows('PHP may not be able to create links');
        $this->createFile('real/file', '');
        $this->createFile('outside/file', '');
        symlink($this->getTemporaryPath().'/real', $this->target);

        foreach (['.', './', '/', 'a'] as $name) {
            $tar = $this->createTarContents([$name => null], $this->getTemporaryPath().'/outside').$this->createTarContents(['evil' => 'evil']);
            try {
                (new TarExtractor())->extract($this->createFile('data.tar', $tar), $this->target, new Format\Simple\Tar());
            } catch (FileCorruptedException) {
            }
            $this->assertSame($this->getTemporaryPath().'/real', readlink($this->target), $name);
            $this->assertSame(['.', '..', 'file'], scandir($this->getTemporaryPath().'/outside'), $name);
        }
    }

    public function testDirectoriesInTheNamesAreCountedBeforeExtracting()
    {
        $file = $this->createFile('data.tar', $this->createTarContents(['a/b/c/d/e.txt' => 'a', 'a/b/f.txt' => 'b']));
        $target = $this->getTemporaryPath().'/target';
        $method = new class extends TarExtractor {
            public int $extractions = 0;

            public function extract(string $file, string $target, FormatInterface $format): bool
            {
                $this->extractions++;

                return parent::extract($file, $target, $format);
            }
        };
        $formats = [new Tar()];
        $extractor = new Extractor([$method], new SupportChecker([$method], $formats));

        try {
            $extractor->extract($file, $target, new FormatChain($formats), new ExtractOptions(maxFiles: 5));
            $this->fail('The limit should be exceeded');
        } catch (LimitExceededException) {
            $this->assertSame(0, $method->extractions);
            $this->assertFileDoesNotExist($target);
        }

        // 2 files and 4 directories
        $this->assertTrue($extractor->extract($file, $target, new FormatChain($formats), new ExtractOptions(maxFiles: 6)));
    }

    public function testManyNestedDirectoriesAreRemoved()
    {
        $this->skipOnWindows('the length of the paths is limited');
        if ('Darwin' === PHP_OS_FAMILY) {
            $this->markTestSkipped('On macOS the length of the paths is limited');
        }

        // more than the number of files that a process can usually open
        $directory = $this->getTemporaryPath().'/data';
        mkdir($directory.str_repeat('/a', 1500), 0o777, true);

        $this->filesystem->copyDirectory($directory, $directory.'2');
        $this->assertDirectoryExists($directory.'2'.str_repeat('/a', 1500));

        $this->filesystem->removeTemporaryDirectory($directory);
        $this->assertDirectoryDoesNotExist($directory);
    }

    public function testFilesOfAFailedMethodAreRemovedBeforeTheNextOne()
    {
        $this->skipOnWindows('the links need permissions');

        $createMethod = fn(bool $success) => new class ($success) extends TarExtractor {
            public array $files = [];

            public function __construct(private bool $success) {}

            public function extract(string $file, string $target, FormatInterface $format): bool
            {
                $this->files = scandir($target);
                symlink('/', $target.'/link');

                return $this->success;
            }
        };

        foreach ([null, new ExtractOptions(maxFiles: 5)] as $i => $options) {
            $methods = [$createMethod(false), $createMethod(true)];
            $extractor = new Extractor($methods, new SupportChecker($methods, [new Tar()]));
            $file = $this->createFile('data.tar', $this->createTarContents(['a.txt' => 'a']));

            $target = $this->getTemporaryPath().'/target'.$i;
            $this->assertTrue($extractor->extract($file, $target, new FormatChain([new Tar()]), $options));
            $this->assertSame(['.', '..'], $methods[1]->files);
        }
    }
}
