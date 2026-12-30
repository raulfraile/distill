<?php

declare(strict_types=1);

namespace Distill\Tests\Method\Command;

use Distill\Format;
use Distill\Method;
use Distill\Tests\Method\AbstractMethodTestCase;

class ZstdTest extends AbstractMethodTestCase
{
    public function setUp(): void
    {
        $this->method = new Method\Command\Zstd();

        if (false === $this->method->isSupported()) {
            $this->markTestSkipped('The zstd command is not installed');
        }

        parent::setUp();
    }


    public function testLinks()
    {
        $this->skipOnWindows('the command is not used');
        $this->filesystem->mkdir($this->getTemporaryPath());
        $link = $this->getTemporaryPath().'/link.zst';
        symlink(realpath($this->filesPath.'file_ok.zst'), $link);

        $this->assertTrue($this->method->extract($link, $this->getTemporaryPath().'/target', new Format\Simple\Zst()));
        $this->assertStringEqualsFile($this->getTemporaryPath().'/target/link', "1.txt file\n");
    }
}
