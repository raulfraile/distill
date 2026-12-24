<?php

namespace Distill\Tests\Method\Command;

use Distill\Method;
use Distill\Format;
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

}
