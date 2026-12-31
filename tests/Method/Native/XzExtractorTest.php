<?php

declare(strict_types=1);

namespace Distill\Tests\Method\Native;

use Distill\Distill;
use Distill\Exception\IO\Input\FileCorruptedException;
use Distill\Exception\IO\Input\LimitExceededException;
use Distill\Exception\Method\OperationNotSupportedException;
use Distill\ExtractOptions;
use Distill\Extractor\LimitGuard;
use Distill\Format\Simple\Xz;
use Distill\Method;
use Distill\Method\Native\TarExtractor;
use Distill\Method\Native\XzExtractor;
use Distill\Tests\Method\AbstractMethodTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class XzExtractorTest extends AbstractMethodTestCase
{
    /**
     * Files created by the xz command, with the digits repeated 30 times and a line break.
     */
    private const FILES = [
        'without check' => '/Td6WFoAAAD/EtlBAgAhARYAAAB0L+Wj4AEsABNdABgMQpJqZ7wO0TM0EjsJFkTsAAAAAAABJ60CAAAA/3JC+6gACvwCAAAAAABZWg==',
        'crc32' => '/Td6WFoAAAFpIt42AgAhARYAAAB0L+Wj4AEsABNdABgMQpJqZ7wO0TM0EjsJFkTsAAAAACFkx4gAASutAgAAAISygIw+MA2LAgAAAAABWVo=',
        'crc64' => '/Td6WFoAAATm1rRGAgAhARYAAAB0L+Wj4AEsABNdABgMQpJqZ7wO0TM0EjsJFkTsAAAAANE/aLrJCaekAAEvrQIAAACS8BEXscRn+wIAAAAABFla',
        'sha256' => '/Td6WFoAAArh+wyhAgAhARYAAAB0L+Wj4AEsABNdABgMQpJqZ7wO0TM0EjsJFkTsAAAAAGIAF2Nc8Gin0CqYoDGhmBwftGvZQlKZnlelo1BUqEiqAAFHrQIAAAClfbbztunfHAIAAAAAClla',
        'several blocks' => '/Td6WFoAAATm1rRGAgAhARYAAAB0L+Wj4ABjABFdABgMQpJqZ7wO0TMzdmoGMAAAAAAAAC0svHUvfULXAgAhARYAAAB0L+Wj4ABjABFdABgMQpJqZ7wO0TMzdmoGMAAAAAAAAC0svHUvfULXAgAhARYAAAB0L+Wj4ABjABFdABgMQpJqZ7wO0TMzdmoGMAAAAAAAAC0svHUvfULXAgAhARYAAAB0L+WjAQAACgAAAABkIzkzLRCIHAAELWQtZC1kGQEAABNH+ZYUFzswAwAAAAAEWVo=',
    ];

    private const FILE_WITH_FILTER = '/Td6WFoAAATm1rRGAgEEACEBFgANhjUf4AEsABNdABgMQpJqZ7wO0TM0EjsJFkTsAAAAANE/aLrJCaekAAEvrQIAAACS8BEXscRn+wIAAAAABFla';
    private const FILE_WITH_BIG_DICTIONARY = '/Td6WFoAAATm1rRGAgAhAR4AAACbB1Fm4AEsABNdABgMQpJqZ7wO0TM0EjsJFkTsAAAAANE/aLrJCaekAAEvrQIAAACS8BEXscRn+wIAAAAABFla';

    private XzExtractor $xzMethod;

    public function setUp(): void
    {
        $this->method = $this->xzMethod = new XzExtractor();

        if (false === $this->method->isSupported()) {
            $this->markTestSkipped('The Native\\XzExtractor method is not available');
        }

        parent::setUp();
    }

    public function testChecksAndBlocks()
    {
        foreach (self::FILES as $name => $contents) {
            $this->assertSame(str_repeat('0123456789', 30)."\n", $this->extractContents(base64_decode($contents)), $name);
        }
    }

    public function testSeveralStreams()
    {
        $contents = base64_decode(self::FILES['crc32'])."\0\0\0\0".base64_decode(self::FILES['sha256'])."\0\0\0\0\0\0\0\0";

        $this->assertSame(str_repeat(str_repeat('0123456789', 30)."\n", 2), $this->extractContents($contents));
    }

    public function testDamagedFilesAreRejected()
    {
        foreach (['crc64', 'sha256', 'several blocks'] as $name) {
            $contents = base64_decode(self::FILES[$name]);

            for ($i = 0; $i < strlen($contents); $i++) {
                $damaged = $contents;
                $damaged[$i] = $damaged[$i] ^ "\x01";
                $this->assertInvalid($damaged);
                $this->assertInvalid(substr($contents, 0, $i));
            }
            $this->assertInvalid($contents.'garbage');
        }
    }

    public function testUnsupportedOptions()
    {
        foreach ([self::FILE_WITH_FILTER, self::FILE_WITH_BIG_DICTIONARY] as $contents) {
            try {
                $this->extractContents(base64_decode($contents));
                $this->fail('The file should not be supported');
            } catch (OperationNotSupportedException $e) {
                $this->assertInstanceOf(Xz::class, $e->getFormat());
            }
        }
    }

    #[DataProvider('optionsProvider')]
    public function testFilesOfTheCommand(string $options)
    {
        if (!(new Method\Command\Xz())->isSupported()) {
            $this->markTestSkipped('The xz command is not installed');
        }

        mt_srand(1);
        $random = implode('', array_map(fn(): string => pack('V', mt_rand()), range(1, 150000)));
        // text, data that cannot be compressed, distances of 600 KB, and the same byte
        $contents = implode(' ', range(1, 100000)).$random.str_repeat('a', 300000).$random."\0".substr($random, 0, 5000);
        $file = $this->createFile('original', $contents);
        exec(sprintf('xz -c %s %s > %s', $options, escapeshellarg($file), escapeshellarg($file.'.xz')), $output, $exitCode);
        $this->assertSame(0, $exitCode);

        $this->assertSame(md5($contents), md5($this->extractContents(file_get_contents($file.'.xz'))));
    }

    public static function optionsProvider(): array
    {
        return [
            'default' => ['-6'],
            'fastest' => ['-0'],
            'several blocks' => ['--block-size=500000 --check=sha256'],
            'other properties' => ['--lzma2=preset=1,lc=1,lp=3,pb=0'],
            'small dictionary' => ['--lzma2=preset=1,dict=4KiB,lc=0,lp=0,pb=4'],
        ];
    }

    public function testLimits()
    {
        $file = $this->createFile('data.xz', base64_decode(self::FILES['crc64']));
        $target = $this->getTemporaryPath().'/target';

        try {
            $this->xzMethod->extractWithOptions($file, $target, new Xz(), new ExtractOptions(), new LimitGuard($file, $target, 300, null));
            $this->fail('The limit should be exceeded');
        } catch (LimitExceededException) {
            $this->assertSame(['.', '..'], scandir($target));
        }
    }

    public function testTarXzFilesOnlyNeedPlainPhp()
    {
        $distill = new Distill();
        foreach ($this->allMethods as $method) {
            if (!$method instanceof XzExtractor && !$method instanceof TarExtractor) {
                $distill->disableMethod($method->getName());
            }
        }

        $target = $this->getTemporaryPath();
        $this->assertTrue($distill->extract($this->filesPath.'file_ok.tar.xz', $target));
        $this->assertUncompressed($target, 'file_ok.tar.xz');
    }

    private function assertInvalid(string $contents): void
    {
        try {
            $this->extractContents($contents);
            $this->fail('The file should not be valid');
        } catch (FileCorruptedException) {
            $this->assertSame(['.', '..'], scandir($this->getTemporaryPath().'/target'));
        }
    }

    private function extractContents(string $contents): string
    {
        $file = $this->createFile('data.xz', $contents);
        $target = $this->getTemporaryPath().'/target';
        $this->assertTrue($this->method->extract($file, $target, new Xz()));

        return file_get_contents($target.'/data');
    }
}
