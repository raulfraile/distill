<?php

declare(strict_types=1);

namespace Distill\Tests\Method\Command;

use Distill\Entry;
use Distill\Exception\IO\Input\FileCorruptedException;
use Distill\Exception\IO\Input\PasswordException;
use Distill\Exception\Method\OperationNotSupportedException;
use Distill\ExtractOptions;
use Distill\Extractor\LimitGuard;
use Distill\Format;
use Distill\Method\Command\Bsdtar;
use Distill\Method\Command\X7Zip;
use Distill\Tests\Method\AbstractMethodTestCase;

class BsdtarTest extends AbstractMethodTestCase
{
    public function setUp(): void
    {
        $this->method = new Bsdtar();

        if (false === $this->method->isSupported()) {
            $this->markTestSkipped('The bsdtar command is not installed');
        }

        parent::setUp();
    }

    /**
     * It detects the format by itself, but only the expected one must be accepted.
     */
    public function testOtherFormatsAreRejected()
    {
        $secret = $this->createFile('secret', 'secret');
        $files = [
            $this->createFile('data.tar', "#mtree\nfile type=file mode=0644 size=6 contents=$secret\n"),
            // it would wait for the password
            $this->filesPath.'file_encrypted_aes.zip',
            $this->filesPath.'file_ok.7z',
        ];

        foreach ($files as $file) {
            foreach ([new Format\Simple\Cab(), new Format\Simple\Rar()] as $format) {
                foreach (['extract', 'listEntries'] as $operation) {
                    try {
                        'extract' === $operation
                            ? $this->method->extract($file, $this->getTemporaryPath().'/target', $format)
                            : $this->method->listEntries($file, $format);
                        $this->fail('The format is not the expected one');
                    } catch (FileCorruptedException) {
                        $this->assertDirectoryDoesNotExist($this->getTemporaryPath().'/target');
                    }
                }
            }
        }
    }

    public function testEmptyFiles()
    {
        $this->skipOnWindows('PHP extracts these files');
        $file = $this->createFile('data.tar', str_repeat("\0", 1024));

        $this->assertSame([], $this->method->listEntries($file, new Format\Simple\Tar()));
        $this->assertTrue($this->method->extract($file, $this->getTemporaryPath().'/target', new Format\Simple\Tar()));
    }

    public function testNamesWithOtherCharacters()
    {
        $format = new Format\Simple\Cpio();
        $french = "t\u{e9}st.txt";
        $japanese = "\u{65e5}\u{672c}.txt";
        $target = $this->getTemporaryPath().'/target';

        $this->assertTrue($this->method->extract($this->createCpio('french', $french), $target, $format));
        $this->assertStringEqualsFile($target.'/'.$french, 'contents');

        try {
            // the ones that are not in the language of the system must not be changed
            $this->assertTrue($this->method->extract($this->createCpio('japanese', $japanese), $target, $format));
            $this->assertStringEqualsFile($target.'/'.$japanese, 'contents');
        } catch (OperationNotSupportedException) {
            $this->assertSame('\\', DIRECTORY_SEPARATOR);
            $this->assertCount(3, scandir($target));
        }
    }

    public function testNamesWithOtherCharactersIn7zFiles()
    {
        if (!(new X7Zip())->isSupported()) {
            $this->markTestSkipped('The 7zip command is not installed');
        }

        $format = new Format\Simple\X7z();
        $name = "t\u{e9}st.txt";
        $source = $this->createFile('source/'.$name, 'contents');
        $file = $this->getTemporaryPath().'/data.7z';
        $createCommand = new \ReflectionMethod(X7Zip::class, 'createCommand');
        $command = $createCommand->invoke($x7zip = new X7Zip(), '7z', ['a', $file, dirname($source).'/*']);
        $this->assertSame(0, (new \ReflectionMethod(X7Zip::class, 'executeCommand'))->invoke($x7zip, $command));

        if ('Darwin' !== PHP_OS_FAMILY) {
            // 7zip changes there the way in which the accents are encoded
            $this->assertSame([$name], array_map(fn(Entry $entry): string => $entry->name, $this->method->listEntries($file, $format)));
        }

        $target = $this->getTemporaryPath().'/target';
        $options = new ExtractOptions(include: ['t*.txt']);
        $this->assertTrue($this->method->extractWithOptions($file, $target, $format, $options, new LimitGuard($file, $target, null, null)));
        $this->assertStringEqualsFile($target.'/'.$name, 'contents');
    }

    private function createCpio(string $name, string $member): string
    {
        $cpio = '';
        foreach ([$member => 'contents', 'TRAILER!!!' => ''] as $path => $contents) {
            $mode = '' === $contents ? 0 : 0o100644;
            $fields = [1, $mode, 0, 0, 1, 1000000000, strlen($contents), 0, 0, 0, 0, strlen($path) + 1, 0];
            $header = '070701'.vsprintf(str_repeat('%08X', 13), $fields).$path."\0";
            $cpio .= str_pad($header, 4 * (int) ceil(strlen($header) / 4), "\0");
            $cpio .= str_pad($contents, 4 * (int) ceil(strlen($contents) / 4), "\0");
        }

        return $this->createFile($name.'.cpio', $cpio);
    }

    public function testEncryptedFiles()
    {
        $this->expectException(PasswordException::class);

        $this->method->extract($this->filesPath.'file_encrypted_names.7z', $this->getTemporaryPath().'/target', new Format\Simple\X7z());
    }

    public function testFilesAreNotListedWithLimits()
    {
        $format = new Format\Simple\X7z();

        $this->assertTrue($this->method->supportsOptions($format, new ExtractOptions(maxSize: 1)));
        $this->assertTrue($this->method->supportsOptions($format, new ExtractOptions(include: ['a'])));
        $this->assertFalse($this->method->supportsOptions($format, new ExtractOptions(maxSize: 1, include: ['a'])));
    }

    public function testPasswordsAreNotSupported()
    {
        $options = new ExtractOptions(password: 'password');

        $this->assertFalse($this->method->supportsOptions(new Format\Simple\X7z(), $options));
        $this->assertFalse($this->method->supportsOptions(new Format\Simple\Rar(), $options));
    }

    public function testFiltersInOtherFormats()
    {
        foreach (['7z' => new Format\Simple\X7z(), 'cab' => new Format\Simple\Cab(), 'rar' => new Format\Simple\Rar()] as $extension => $format) {
            $target = $this->getTemporaryPath().'/'.$extension;
            $file = $this->filesPath.'file_ok.'.$extension;
            $this->method->extractWithOptions($file, $target, $format, new ExtractOptions(include: ['level2/*.txt']), new LimitGuard($file, $target, null, null));

            $this->assertSame(['.', '..', 'level2'], scandir($target), $extension);
            $this->assertStringEqualsFile($target.'/level2/4.txt', "4.txt file\n");
        }
    }
}
