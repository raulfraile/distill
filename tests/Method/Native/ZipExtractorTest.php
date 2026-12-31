<?php

declare(strict_types=1);

namespace Distill\Tests\Method\Native;

use Distill\Distill;
use Distill\Entry;
use Distill\Exception\IO\Input\FileCorruptedException;
use Distill\Exception\IO\Input\LimitExceededException;
use Distill\Exception\IO\Input\PasswordException;
use Distill\ExtractOptions;
use Distill\Extractor\LimitGuard;
use Distill\Format\Simple\Zip;
use Distill\Method\Native\ZipExtractor;
use Distill\Tests\Method\AbstractMethodTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class ZipExtractorTest extends AbstractMethodTestCase
{
    private ZipExtractor $zipMethod;

    public function setUp(): void
    {
        $this->method = $this->zipMethod = new ZipExtractor();

        parent::setUp();
    }

    #[DataProvider('unsafeMembersProvider')]
    public function testMembersOutsideTheTargetAreRejected(array $members)
    {
        if (count($members) > 1) {
            $this->skipOnWindows('PHP cannot create links to missing or relative files');
        }

        $outside = $this->createFile('outside/file.txt', 'original');

        try {
            $this->extractContents($this->createZip($members));
            $this->fail('The archive should not be valid');
        } catch (FileCorruptedException) {
            $this->assertSame(['.', '..', 'file.txt'], scandir(dirname($outside)));
            $this->assertStringEqualsFile($outside, 'original');
        }
    }

    public static function unsafeMembersProvider(): array
    {
        $link = ['a', '../outside', 'mode' => 0o120777];

        return [
            'file' => [[['../outside/file.txt', 'evil']]],
            'nested file' => [[['a/../../outside/new.txt', 'evil']]],
            'directory' => [[['../outside/new/', '']]],
            'target' => [[['.', 'evil']]],
            'file through a link' => [[$link, ['a/file.txt', 'evil']]],
            'link through a link' => [[$link, ['a/new', 'file.txt', 'mode' => 0o120777]]],
        ];
    }

    public function testAbsoluteNamesAreInsideTheTarget()
    {
        $target = $this->extractContents($this->createZip([['/dir/a.txt', 'a']]));

        $this->assertStringEqualsFile($target.'/dir/a.txt', 'a');
    }

    public function testLinksPermissionsAndDates()
    {
        $this->skipOnWindows('there are not Unix permissions');

        $target = $this->extractContents($this->createZip([
            ['dir/', '', 'mode' => 0o040500, 'time' => 1000000000],
            ['dir/run.sh', 'a', 'mode' => 0o104755, 'time' => 1000000001],
            ['link', 'dir/run.sh', 'mode' => 0o120777],
        ]));

        $this->assertSame('dir/run.sh', readlink($target.'/link'));
        // without the setuid bit
        $this->assertSame(0o100755 & ~umask(), fileperms($target.'/dir/run.sh'));
        $this->assertSame(1000000001, filemtime($target.'/dir/run.sh'));
        $this->assertSame(0o040500, fileperms($target.'/dir'));
        $this->assertSame(1000000000, filemtime($target.'/dir'));
    }

    public function testNamesAreConvertedToUtf8()
    {
        $unicode = "\1".pack('V', crc32('b?')).'bé';
        $file = $this->createFile('data.zip', $this->createZip([
            ["a\x82", 'a'],
            ['b?', 'b', 'extra' => pack('vv', 0x7075, strlen($unicode)).$unicode],
            ['cé', 'c'],
        ]));

        $this->assertSame(['aé', 'bé', 'cé'], array_column($this->zipMethod->listEntries($file, new Zip()), 'name'));
    }

    public function testOtherDataBeforeAndAfterTheArchive()
    {
        $zip = $this->createZip([['a.txt', 'content']], "a comment with PK\x05\x06, which is also a signature");

        foreach ([$zip, 'program'.$zip, $zip.'garbage', 'program'.$zip.'garbage'] as $contents) {
            $this->assertStringEqualsFile($this->extractContents($contents).'/a.txt', 'content');
        }
    }

    public function testEmptyArchive()
    {
        $this->assertSame(['.', '..'], scandir($this->extractContents($this->createZip([]))));
    }

    public function testZip64()
    {
        $target = $this->extractContents($this->createZip([['a.txt', 'first'], ['b.txt', 'second']], '', true));

        $this->assertStringEqualsFile($target.'/a.txt', 'first');
        $this->assertStringEqualsFile($target.'/b.txt', 'second');
    }

    public function testDamagedArchivesThrowExceptions()
    {
        $zip = $this->createZip([['a.txt', implode(' ', range(1, 200))], ['b.txt', 'content']], '', true);

        // whatever the damage is, it must be detected, or not affect the contents
        for ($i = 0; $i < strlen($zip); $i++) {
            foreach (["\0", "\xff", chr(ord($zip[$i]) ^ 1)] as $character) {
                $damaged = $zip;
                $damaged[$i] = $character;
                try {
                    $file = $this->createFile('data.zip', $damaged);
                    $this->zipMethod->listEntries($file, new Zip());
                    $this->zipMethod->extract($file, $this->getTemporaryPath().'/damaged', new Zip());
                    $this->addToAssertionCount(1);
                } catch (FileCorruptedException|PasswordException) {
                }
            }
        }

        foreach ([1, 10, 100, strlen($zip) - 100, strlen($zip) - 1] as $length) {
            try {
                $this->extractContents(substr($zip, 0, $length));
                $this->fail('A truncated archive should not be valid');
            } catch (FileCorruptedException $e) {
                $this->assertStringEndsWith('data.zip', $e->getFilename());
            }
        }
    }

    #[DataProvider('falseValuesProvider')]
    public function testFalseValuesAreDetected(array $values)
    {
        $this->expectException(FileCorruptedException::class);

        $this->extractContents($this->createZip([array_replace(['a.txt', 'content'], $values)]));
    }

    public static function falseValuesProvider(): array
    {
        return [
            'bigger size' => [['size' => 8]],
            'smaller size' => [['size' => 6]],
            'smaller size, stored' => [['size' => 6, 'compression' => 0]],
            'checksum' => [['crc' => 1]],
            'compressed size' => [['compressed_size' => 5]],
            'outside the file' => [['compressed_size' => 5000]],
            'empty name' => [[0 => '']],
            'null character in the name' => [[0 => "a\0b"]],
        ];
    }

    public function testLimitsAreCheckedWithTheRealSize()
    {
        $file = $this->createFile('data.zip', $this->createZip([['a.txt', str_repeat('a', 5000000), 'size' => 10]]));
        $target = $this->getTemporaryPath().'/limited';

        $this->expectException(LimitExceededException::class);

        $this->zipMethod->extractWithOptions($file, $target, new Zip(), new ExtractOptions(), new LimitGuard($file, $target, 100000, null));
    }

    public function testUnsupportedFilesAreNotExtracted()
    {
        $target = $this->getTemporaryPath().'/unsupported';
        $file = $this->createFile('data.zip', $this->createZip([['a.txt', 'a'], ['b.txt', 'b', 'compression' => 12]]));

        // another method may be able to do it
        $this->assertFalse($this->method->extract($file, $target, new Zip()));
        $this->assertDirectoryDoesNotExist($target);

        $options = new ExtractOptions(include: ['a.txt']);
        $this->assertTrue($this->zipMethod->extractWithOptions($file, $target, new Zip(), $options, new LimitGuard($file, $target, null, null)));
        $this->assertSame(['.', '..', 'a.txt'], scandir($target));
    }

    public function testEncryptedFiles()
    {
        $file = $this->filesPath.'file_encrypted.zip';
        $this->assertContains(true, array_column($this->zipMethod->listEntries($file, new Zip()), 'isEncrypted'));

        try {
            $this->method->extract($file, $this->getTemporaryPath().'/encrypted', new Zip());
            $this->fail('A password should be needed');
        } catch (PasswordException $e) {
            $this->assertTrue($e->isMissing());
        }
    }

    public function testOnlyPlainPhpIsNeeded()
    {
        $distill = new Distill();
        foreach ($this->allMethods as $method) {
            if (!$method instanceof ZipExtractor) {
                $distill->disableMethod($method->getName());
            }
        }

        $target = $this->getTemporaryPath().'/plain';
        $this->assertTrue($distill->extract($this->filesPath.'file_ok.zip', $target));
        $this->assertUncompressed($target, 'file_ok.zip');
        $this->assertSame("5.txt file\n", $distill->read($this->filesPath.'file_ok.zip', $this->findName($distill, '5.txt')));
    }

    private function findName(Distill $distill, string $suffix): string
    {
        foreach ($distill->listEntries($this->filesPath.'file_ok.zip') as $entry) {
            if (Entry::TYPE_FILE === $entry->type && str_ends_with($entry->name, $suffix)) {
                return $entry->name;
            }
        }

        $this->fail('The file is missing');
    }

    private function extractContents(string $contents): string
    {
        $file = $this->createFile('data.zip', $contents);
        $target = $this->getTemporaryPath().'/'.uniqid('target', true);
        $this->assertTrue($this->method->extract($file, $target, new Zip()));

        return $target;
    }

    /**
     * Creates a zip file. Each member has a name and contents, and the values of the headers to change.
     */
    private function createZip(array $members, string $comment = '', bool $isZip64 = false): string
    {
        $data = $directory = '';
        foreach ($members as $member) {
            [$name, $contents] = $member;
            $compression = $member['compression'] ?? 8;
            $compressed = 8 === $compression ? $this->deflate($contents) : $contents;
            $extra = isset($member['time']) ? pack('vvCV', 0x5455, 5, 1, $member['time']) : '';
            $extra .= $member['extra'] ?? '';
            $sizes = [$member['compressed_size'] ?? strlen($compressed), $member['size'] ?? strlen($contents)];
            $offset = strlen($data);

            $data .= "PK\x03\x04".pack('vvvvvVVVvv', 20, 0, $compression, 0, 33, 0, 0, 0, strlen($name), 0).$name.$compressed;
            if ($isZip64) {
                $extra .= pack('vvPPP', 1, 24, $sizes[1], $sizes[0], $offset);
                $sizes = [0xffffffff, 0xffffffff];
                $offset = 0xffffffff;
            }
            $directory .= "PK\x01\x02".pack(
                'vvvvvvVVVvvvvvVV',
                3 << 8 | 20,
                20,
                0,
                $compression,
                0,
                33,
                $member['crc'] ?? crc32($contents),
                $sizes[0],
                $sizes[1],
                strlen($name),
                strlen($extra),
                0,
                0,
                0,
                ($member['mode'] ?? 0o100644) << 16,
                $offset
            ).$name.$extra;
        }

        $count = count($members);
        $end = [strlen($directory), strlen($data)];
        $zip64 = '';
        if ($isZip64) {
            $zip64 = "PK\x06\x06".pack('PvvVVPPPP', 44, 45, 45, 0, 0, $count, $count, ...$end)
                ."PK\x06\x07".pack('VPV', 0, array_sum($end), 1);
            $end = [0xffffffff, 0xffffffff];
        }

        return $data.$directory.$zip64."PK\x05\x06".pack('vvvvVVv', 0, 0, $count, $count, $end[0], $end[1], strlen($comment)).$comment;
    }

    /**
     * Compresses with the zlib extension, or without compression in the same format if it is not available.
     */
    private function deflate(string $contents): string
    {
        if (function_exists('gzdeflate')) {
            return gzdeflate($contents);
        }

        $data = '';
        $parts = str_split($contents, 65535);
        foreach ($parts as $i => $part) {
            $data .= pack('Cvv', count($parts) - 1 === $i ? 1 : 0, strlen($part), strlen($part) ^ 0xffff).$part;
        }

        return $data;
    }
}
