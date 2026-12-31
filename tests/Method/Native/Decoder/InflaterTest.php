<?php

declare(strict_types=1);

namespace Distill\Tests\Method\Native\Decoder;

use Distill\Method\Native\Decoder\Inflater;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

class InflaterTest extends TestCase
{
    #[DataProvider('contentsProvider')]
    #[RequiresPhpExtension('zlib')]
    public function testContentsAreTheOriginalOnes(string $contents)
    {
        foreach ([ZLIB_DEFAULT_STRATEGY, ZLIB_HUFFMAN_ONLY, ZLIB_RLE, ZLIB_FIXED] as $strategy) {
            foreach ([0, 1, 9] as $level) {
                $deflate = deflate_init(ZLIB_ENCODING_RAW, ['level' => $level, 'strategy' => $strategy]);
                // several blocks, with an empty one between them
                $half = intdiv(strlen($contents), 2);
                $data = deflate_add($deflate, substr($contents, 0, $half), ZLIB_FULL_FLUSH)
                    .deflate_add($deflate, substr($contents, $half), ZLIB_FINISH);

                [$result, $position] = $this->inflate($data.'more data');
                $this->assertSame(md5($contents), md5($result));
                $this->assertSame(strlen($data), $position);
            }
        }
    }

    public static function contentsProvider(): array
    {
        mt_srand(1);
        $random = implode('', array_map(fn(): string => chr(mt_rand(0, 255)), range(1, 32768)));
        $uneven = implode('', array_map(fn(): string => chr((int) (-log(mt_rand(1, 1 << 30) / (1 << 30)) * 11)), range(1, 60000)));

        return [
            'empty' => [''],
            'one byte' => ['a'],
            'repeated' => [str_repeat('a', 400000)],
            'text' => [implode(' ', range(1, 60000))],
            'random' => [$random],
            'longest distance' => [str_repeat($random, 6)],
            'long codes' => [$uneven],
        ];
    }

    #[DataProvider('invalidDataProvider')]
    public function testInvalidDataIsRejected(string $data)
    {
        $this->expectException(\UnexpectedValueException::class);

        $this->inflate($data);
    }

    public static function invalidDataProvider(): array
    {
        return [
            'empty' => [''],
            'unknown block type' => ["\x07"],
            'wrong length of a stored block' => ["\x01\x05\x00\x00\x00hello"],
            'truncated stored block' => ["\x01\x05\x00\xfa\xffhel"],
            'truncated block' => [substr("\xcb\x48\xcd\xc9\xc9\x07\x00", 0, 4)],
            // fixed codes: the length 3 and the distance 1, without anything before
            'distance before the beginning' => ["\x03\x02\x00"],
            'too many codes' => ["\x05\x00".str_repeat("\xff", 20)],
        ];
    }

    #[RequiresPhpExtension('zlib')]
    public function testOnlyTheWindowIsKeptInMemory()
    {
        $data = gzdeflate(str_repeat('0123456789', 3000000));
        $file = fopen('php://temp', 'w+b');
        fwrite($file, $data);
        rewind($file);

        $size = $longest = 0;
        (new Inflater($file, function (string $part) use (&$size, &$longest): void {
            $size += strlen($part);
            $longest = max($longest, strlen($part));
        }))->inflate();

        $this->assertSame(30000000, $size);
        $this->assertLessThan(200000, $longest);
    }

    /**
     * @return array{0: string, 1: int} Contents, and position in the file.
     */
    private function inflate(string $data): array
    {
        $file = fopen('php://memory', 'w+b');
        fwrite($file, $data);
        rewind($file);

        $contents = '';
        (new Inflater($file, function (string $part) use (&$contents): void {
            $contents .= $part;
        }))->inflate();

        return [$contents, ftell($file)];
    }
}
