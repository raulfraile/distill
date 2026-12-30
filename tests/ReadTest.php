<?php

/*
 * This file is part of the Distill package.
 *
 * (c) Raul Fraile <raulfraile@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Distill\Tests;

use Distill\Distill;
use Distill\Exception\InvalidArgumentException;
use Distill\Exception\IO\Input\ChecksumException;
use Distill\Exception\IO\Input\EntryNotFoundException;
use Distill\Exception\IO\Input\FileCorruptedException;
use Distill\Exception\IO\Input\FileFormatNotSupportedException;
use Distill\Exception\IO\Input\LimitExceededException;
use Distill\Exception\IO\Input\PasswordException;
use Distill\Exception\Method\OperationNotSupportedException;
use Distill\ExtractOptions;
use Distill\Format\Simple\Rar;
use Distill\Format\Simple\Zip;
use Distill\Method\Command\Unrar;
use Distill\Method\Command\X7Zip;
use PHPUnit\Framework\Attributes\DataProvider;

class ReadTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function filesProvider(): array
    {
        $files = [];
        foreach (glob(__DIR__.'/Resources/files/file_ok*') as $file) {
            // these formats cannot select files, and other files need a password
            if (!preg_match('/\.(key|phar|shar)$|encrypted/', $file)) {
                $files[basename($file)] = [basename($file)];
            }
        }

        return $files;
    }

    #[DataProvider('filesProvider')]
    public function testContentsAreTheSameAsTheExtractedOnes(string $file)
    {
        $distill = new Distill();
        try {
            $distill->extract($this->filesPath.$file, $this->getTemporaryPath());
        } catch (FileFormatNotSupportedException $e) {
            $this->markTestSkipped($e->getMessage());
        }

        $before = $this->getTemporaryFiles();
        $count = 0;
        foreach ($this->getContents($this->getTemporaryPath()) as $name => $contents) {
            try {
                $this->assertSame($contents, $distill->read($this->filesPath.$file, $name), $name);
            } catch (OperationNotSupportedException $e) {
                // they need bsdtar
                $this->assertStringEndsWith('.ar', $file, $e->getMessage());
                $this->markTestSkipped($e->getMessage());
            }
            // directories outside, such as "./"
            $this->assertSame($contents, $distill->read($this->filesPath.$file, './'.$name), $name);
            $count++;
        }

        $this->assertGreaterThan(0, $count);
        $this->assertSame($before, $this->getTemporaryFiles());
    }

    public function testEveryMethodReadsTheSame()
    {
        $tested = 0;
        foreach (['tar', 'zip', 'cpio', '7z', 'cab', 'ar', 'rar', 'iso'] as $extension) {
            foreach ($this->getDistills($extension) as $method => $distill) {
                try {
                    $contents = $distill->read($this->filesPath.'file_ok.'.$extension, 'ar' === $extension ? '1.txt' : 'level2/level3/5.txt');
                } catch (OperationNotSupportedException) {
                    continue;
                }
                $this->assertStringStartsWith('ar' === $extension ? '1.txt file' : '5.txt file', $contents, $extension.' '.$method);
                $tested++;
            }
        }
        $this->assertGreaterThan(0, $tested);
    }

    public function testStream()
    {
        $before = $this->getTemporaryFiles();
        $stream = (new Distill())->readStream($this->filesPath.'file_ok.zip', '1.txt');

        $this->assertIsResource($stream);
        $this->assertSame($before, $this->getTemporaryFiles());
        $this->assertSame('1.txt', fread($stream, 5));
        $this->assertSame(" file\n", stream_get_contents($stream));
        rewind($stream);
        $this->assertSame("1.txt file\n", stream_get_contents($stream));
        fclose($stream);
    }

    public function testNamesAreNotPatterns()
    {
        $names = ['a.txt', '[a].txt', 'with space.txt', 'ñandú.txt', 'dir/a.txt', '0'];
        if ('\\' !== DIRECTORY_SEPARATOR) {
            array_push($names, 'b?.txt', '*.txt', ' first', 'last ', '@list', '"quoted"', '-rf');
        }
        $files = [
            'tar' => $this->createFile('names.tar', $this->createTarContents(array_combine($names, $names))),
            'zip' => $this->getTemporaryPath().'/names.zip',
        ];
        if ('\\' === DIRECTORY_SEPARATOR || !extension_loaded('zip')) {
            unset($files['zip']);
        } else {
            $zip = new \ZipArchive();
            $zip->open($files['zip'], \ZipArchive::CREATE);
            foreach ($names as $name) {
                $zip->addFromString($name, $name);
            }
            $zip->close();
        }

        foreach ($files as $extension => $file) {
            foreach ($this->getDistills($extension) + ['all' => new Distill()] as $method => $distill) {
                foreach ($names as $name) {
                    try {
                        $this->assertSame($name, $distill->read($file, $name), $extension.' '.$method.' '.$name);
                    } catch (OperationNotSupportedException $e) {
                        // some commands cannot select every name, or any
                        $this->assertNotSame('all', $method, $e->getMessage());
                    }
                }
                foreach (['a*', '**', '?.txt', 'dir/*', 'A.TXT', 'a.tx', '.txt'] as $pattern) {
                    $this->assertNotFound($distill, $file, $pattern);
                }
            }
        }
    }

    public function testNameWithLineBreak()
    {
        $this->skipOnWindows('it is not a valid name');
        $file = $this->createFile('names.tar', $this->createTarContents(["line\nbreak" => 'right', 'line' => 'wrong', 'break' => 'wrong']));

        $this->assertSame('right', (new Distill())->read($file, "line\nbreak"));
        foreach ($this->getDistills('tar') as $method => $distill) {
            try {
                $this->assertSame('right', $distill->read($file, "line\nbreak"), $method);
            } catch (EntryNotFoundException|OperationNotSupportedException) {
                // the lists of some commands have a name on each line
            }
        }
    }

    public function testDirectoriesAndMissingFiles()
    {
        foreach (['tar', 'zip', '7z', 'tar.gz', 'zip.xz'] as $extension) {
            foreach (['level2', 'level2/', 'missing.txt', 'level2/1.txt', '../1.txt', '/etc/passwd', '..'] as $name) {
                $this->assertNotFound(new Distill(), $this->filesPath.'file_ok.'.$extension, $name);
            }
        }
        $this->assertNotFound(new Distill(), $this->filesPath.'file_ok.gz', 'other');
    }

    public function testLinksAreNotFollowed()
    {
        $secret = $this->createFile('secret', 'secret');
        $file = $this->createFile('links.tar', $this->createTarContents(['link' => null], $secret).$this->createTarContents(['directory' => null], dirname($secret))
            .$this->createTarContents(['directory/secret' => 'inside']));

        foreach ($this->getDistills('tar') + ['all' => new Distill()] as $method => $distill) {
            try {
                $this->assertNotFound($distill, $file, 'link');
                $this->assertNotSame('secret', $distill->read($file, 'directory/secret'), $method);
            } catch (EntryNotFoundException|OperationNotSupportedException) {
                // rejected
            } catch (FileCorruptedException $e) {
                // 7-Zip rejects the whole file on Windows
                $this->assertSame('\\', DIRECTORY_SEPARATOR, $method.' '.$e->getMessage());
            }
        }
        $this->assertStringEqualsFile($secret, 'secret');
    }

    public function testNamesOutsideTheFile()
    {
        $file = $this->createFile('outside.tar', $this->createTarContents(['../../outside' => 'outside', '/absolute' => 'absolute']));
        foreach ($this->getDistills('tar') + ['all' => new Distill()] as $method => $distill) {
            foreach (['../../outside' => 'outside', '/absolute' => 'absolute'] as $name => $contents) {
                try {
                    $this->assertSame($contents, $distill->read($file, $name), $method);
                } catch (\Distill\Exception\ExceptionInterface) {
                    // rejected
                }
            }
        }
        $this->assertFileDoesNotExist(sys_get_temp_dir().'/outside');
        $this->assertFileDoesNotExist('/absolute');
    }

    public function testEmptyFileAndEmptyName()
    {
        $file = $this->createFile('empty.tar', $this->createTarContents(['empty' => '', 'other' => 'other']));
        $this->assertSame('', (new Distill())->read($file, 'empty'));

        foreach (['', '.', './', '/', 'a/..'] as $name) {
            try {
                (new Distill())->read($file, $name);
                $this->fail($name);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testLimits()
    {
        $file = $this->createFile('limits.tar', $this->createTarContents(['a/b/small' => 'small', 'big' => str_repeat('a', 100_000)]));
        $distill = new Distill();
        // only the requested file counts
        $options = new ExtractOptions(maxSize: 1000, maxFiles: 1);
        $this->assertSame('small', $distill->read($file, 'a/b/small', options: $options));

        $before = $this->getTemporaryFiles();
        try {
            $distill->read($file, 'big', options: $options);
            $this->fail();
        } catch (LimitExceededException $e) {
            $this->assertSame(1000, $e->getLimit());
        }
        $this->assertSame($before, $this->getTemporaryFiles());
    }

    public function testOtherOptions()
    {
        $distill = new Distill();
        $file = $this->filesPath.'file_ok.zip';
        $checksum = hash_file('sha256', $file);

        $this->assertSame("1.txt file\n", $distill->read($file, '1.txt', new Zip(), new ExtractOptions(sha256: $checksum)));
        $this->assertNotFound($distill, $file, '1.txt', new ExtractOptions(exclude: ['*.txt']));

        $this->expectException(ChecksumException::class);
        $distill->read($file, '1.txt', options: new ExtractOptions(sha256: str_repeat('0', 64)));
    }

    public function testPassword()
    {
        $distill = new Distill();
        foreach (['zip', '7z', 'rar'] as $extension) {
            $file = $this->filesPath.'file_encrypted.'.$extension;
            try {
                $name = null;
                foreach ($distill->listEntries($file) as $entry) {
                    $name ??= 'file' === $entry->type ? $entry->name : null;
                }
                $distill->read($file, (string) $name);
                $this->fail($extension);
            } catch (FileFormatNotSupportedException) {
                continue;
            } catch (FileCorruptedException $e) {
                // bsdtar does not support passwords, and it may be the only command for rar files
                $this->assertSame('rar', $extension, $e->getMessage());
                $this->assertFalse((new Unrar())->isSupported());
                $this->assertFalse((new X7Zip())->isSupported() && (new X7Zip())->isFormatSupported(new Rar()));
            } catch (PasswordException $e) {
                $this->assertTrue($e->isMissing(), $extension);
                $this->assertSame($file, $e->getFilename());
            }
        }
    }

    public function testUnsupportedFormats()
    {
        $this->expectException(OperationNotSupportedException::class);
        (new Distill())->read($this->filesPath.'file_ok.phar', '1.txt');
    }

    private function assertNotFound(Distill $distill, string $file, string $name, ?ExtractOptions $options = null): void
    {
        try {
            $distill->read($file, $name, options: $options);
            $this->fail($file.' '.$name);
        } catch (EntryNotFoundException $e) {
            $this->assertSame($file, $e->getFilename());
            $this->assertSame($name, $e->getEntry());
        } catch (OperationNotSupportedException) {
            $this->addToAssertionCount(1);
        }
    }

    /**
     * @return array<string, string>
     */
    private function getContents(string $directory): array
    {
        $contents = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && !$file->isLink()) {
                $name = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($directory) + 1));
                // some files of the dmg have no permissions
                chmod($file->getPathname(), 0o600);
                $contents[$name] = file_get_contents($file->getPathname());
            }
        }

        return $contents;
    }

    /**
     * @return string[]
     */
    private function getTemporaryFiles(): array
    {
        $names = scandir(sys_get_temp_dir());

        return array_values(array_filter($names, fn(string $name): bool => 1 === preg_match('/distill/', $name)));
    }
}
