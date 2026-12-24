<?php

namespace Distill\Tests\Method\Extension;

use Distill\Method;
use Distill\Format;
use Distill\Tests\Method\AbstractMethodTestCase;

class PharTest extends AbstractMethodTestCase
{
    public function setUp(): void
    {
        $this->method = new Method\Extension\Phar();

        if (false === $this->method->isSupported()) {
            $this->markTestSkipped('The Phar method is not available');
        }

        parent::setUp();
    }

}
