<?php

declare(strict_types=1);

namespace Distill\Tests\Method\Native\Decoder;

use Distill\Method\Native\Decoder\Crc64;
use PHPUnit\Framework\TestCase;

class Crc64Test extends TestCase
{
    public function testKnownValues()
    {
        $this->assertSame('995dc9bbdf1939fa', $this->calculate(['123456789']));
        $this->assertSame('0000000000000000', $this->calculate(['']));
    }

    public function testDataCanBeAddedInParts()
    {
        $data = implode(' ', range(1, 5000));
        $expected = $this->calculate([$data]);

        foreach ([1, 7, 8, 1000, 8193] as $length) {
            $this->assertSame($expected, $this->calculate(str_split($data, $length)));
        }
    }

    private function calculate(array $parts): string
    {
        $crc = new Crc64();
        foreach ($parts as $part) {
            $crc->update($part);
        }

        return bin2hex(strrev($crc->finish()));
    }
}
