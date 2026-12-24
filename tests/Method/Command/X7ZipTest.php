<?php

namespace Distill\Tests\Method\Command;

use Distill\Method;
use Distill\Format;
use Distill\Tests\Method\AbstractMethodTestCase;

class X7ZipTest extends AbstractMethodTestCase
{
    public function setUp(): void
    {
        $this->method = new Method\Command\X7Zip();

        if (false === $this->method->isSupported()) {
            $this->markTestSkipped('The 7zip command is not installed');
        }

        parent::setUp();
    }

    public function testTargetIsEscaped()
    {
        $target = $this->getTemporaryPath().'/with spaces; $(touch injected)';

        $this->assertTrue($this->extract('file_ok.7z', $target, new Format\Simple\X7z()));
        $this->assertUncompressed($target, 'file_ok.7z');
    }
}
