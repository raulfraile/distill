<?php

declare(strict_types=1);

namespace Distill\Tests\Method\Native;

use Distill\Exception\IO\Input\FileCorruptedException;
use Distill\Format;
use Distill\Method;
use Distill\Tests\Method\AbstractMethodTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class GzipExtractorTest extends AbstractMethodTestCase
{
    public function setUp(): void
    {
        $this->method = new Method\Native\GzipExtractor();

        if (false === $this->method->isSupported()) {
            $this->markTestSkipped('The Native\\GzipExtractor method is not available');
        }

        parent::setUp();
    }

    public function testNameIsTakenFromTheArchiveWhenItIsNotStored()
    {
        $this->assertSame(['data.txt'], $this->extractGzContents(gzencode('content')));
        $this->assertSame('content', file_get_contents($this->getTemporaryPath().'/target/data.txt'));
    }

    public function testStoredNameCannotPointOutsideTheTarget()
    {
        $contents = "\x1f\x8b\x08\x08".str_repeat("\0", 6)."../evil.txt\0".substr(gzencode('content'), 10);

        $this->assertSame(['evil.txt'], $this->extractGzContents($contents));
        $this->assertFileDoesNotExist($this->getTemporaryPath().'/evil.txt');
    }

    public function testTruncatedNameThrowsException()
    {
        $this->expectException(FileCorruptedException::class);

        $this->extractGzContents("\x1f\x8b\x08\x08".str_repeat("\0", 6).'unterminated');
    }

    #[DataProvider('contentsProvider')]
    public function testBlockTypes(string $contents, int $level)
    {
        $this->extractGzContents(gzencode($contents, $level));

        $this->assertSame($contents, file_get_contents($this->getTemporaryPath().'/target/data.txt'));
    }

    public static function contentsProvider(): array
    {
        return [
            'empty' => ['', 9],
            'empty, stored' => ['', 0],
            'stored' => ['content', 0],
            'fixed huffman' => ['content', 9],
            'dynamic huffman' => [implode(' ', range(1, 2000)), 9],
        ];
    }

    public function testTruncatedFilesThrowException()
    {
        $contents = gzencode(implode(' ', range(1, 200)), 9);

        foreach ([5, 10, 11, 60, strlen($contents) - 9, strlen($contents) - 1] as $length) {
            try {
                $this->extractGzContents(substr($contents, 0, $length));
                $this->fail(sprintf('A file truncated to %d bytes should not be valid', $length));
            } catch (FileCorruptedException $e) {
                $this->assertSame($this->getTemporaryPath().'/data.txt.gz', $e->getFilename());
            }
        }
    }

    public function testWrongChecksumLeavesNoFile()
    {
        $contents = gzencode('content');
        $contents[strlen($contents) - 8] = $contents[strlen($contents) - 8] ^ "\1";

        try {
            $this->extractGzContents($contents);
            $this->fail('The file should not be valid');
        } catch (FileCorruptedException) {
            $this->assertSame(['.', '..'], scandir($this->getTemporaryPath().'/target'));
        }
    }

    /**
     * Extracts a gzip file, called data.txt.gz, with the given contents.
     * @param string $contents Contents of the gzip file.
     *
     * @return string[] Names of the extracted files.
     */
    protected function extractGzContents(string $contents): array
    {
        $file = $this->createFile('data.txt.gz', $contents);
        $target = $this->getTemporaryPath().'/target';

        $this->assertTrue($this->method->extract($file, $target, new Format\Simple\Gz()));

        return array_values(array_diff(scandir($target), ['.', '..']));
    }

    public function testExtraHeaderFieldsAreSkipped()
    {
        // FEXTRA and FNAME flags, with two subfields
        $extra = "AB\x02\x00xx"."CD\x01\x00y";
        $contents = "\x1f\x8b\x08\x0c".str_repeat("\0", 6).pack('v', strlen($extra)).$extra."name.txt\0".substr(gzencode('content'), 10);

        $this->assertSame(['name.txt'], $this->extractGzContents($contents));
        $this->assertSame('content', file_get_contents($this->getTemporaryPath().'/target/name.txt'));
    }

    public function testSeveralMembers()
    {
        $this->extractGzContents(gzencode('first,').gzencode('second'));

        $this->assertSame('first,second', file_get_contents($this->getTemporaryPath().'/target/data.txt'));
    }

    public function testSeveralStoredBlocks()
    {
        // each stored block has 65535 bytes at most
        $contents = str_repeat('0123456789', 20000);
        $this->extractGzContents(gzencode($contents, 0));

        $this->assertSame(md5($contents), md5_file($this->getTemporaryPath().'/target/data.txt'));
    }
}
