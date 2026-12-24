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
}
