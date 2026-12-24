<?php

namespace Distill\Tests\Method\Extension;

use Distill\Exception\IO\Input\FileCorruptedException;
use Distill\Method;
use Distill\Format;
use Distill\Tests\Method\AbstractMethodTestCase;

class ZlibTest extends AbstractMethodTestCase
{
    public function setUp(): void
    {
        $this->method = new Method\Extension\Zlib();

        if (false === $this->method->isSupported()) {
            $this->markTestSkipped('The zlib extension method is not available');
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

    /**
     * Extracts a gzip file, called data.txt.gz, with the given contents.
     * @param string $contents Contents of the gzip file.
     *
     * @return string[] Names of the extracted files.
     */
    protected function extractGzContents(string $contents): array
    {
        $this->filesystem->dumpFile($this->getTemporaryPath().'/data.txt.gz', $contents);
        $target = $this->getTemporaryPath().'/target';

        $this->assertTrue($this->method->extract($this->getTemporaryPath().'/data.txt.gz', $target, new Format\Simple\Gz()));

        return array_values(array_diff(scandir($target), ['.', '..']));
    }
}
