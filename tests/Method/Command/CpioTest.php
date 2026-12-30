<?php

declare(strict_types=1);

namespace Distill\Tests\Method\Command;

use Distill\Exception\IO\Input\FileCorruptedException;
use Distill\Format;
use Distill\Method;
use Distill\Tests\Method\AbstractMethodTestCase;

class CpioTest extends AbstractMethodTestCase
{
    public function setUp(): void
    {
        $this->method = new Method\Command\Cpio();

        if (false === $this->method->isSupported()) {
            $this->markTestSkipped('The cpio command is not installed');
        }

        parent::setUp();
    }

    public function testMembersAreNotExtractedOutsideTheTarget()
    {
        $file = $this->createFile('data.cpio', $this->createMember('../evil.txt', 'evil').$this->createMember('TRAILER!!!', ''));

        try {
            $this->method->extract($file, $this->getTemporaryPath().'/target', new Format\Simple\Cpio());
        } catch (FileCorruptedException $e) {
            // some versions reject the file
        }

        $this->assertFileDoesNotExist($this->getTemporaryPath().'/evil.txt');
    }

    private function createMember(string $name, string $contents): string
    {
        $size = strlen($name) + 1;
        $header = '070701'.vsprintf(str_repeat('%08X', 13), [1, 0o100644, 0, 0, 1, 0, strlen($contents), 0, 0, 0, 0, $size, 0]);

        return str_pad($header.$name."\0", (int) ceil((110 + $size) / 4) * 4, "\0")
            .str_pad($contents, (int) ceil(strlen($contents) / 4) * 4, "\0");
    }
}
