<?php

namespace Distill\Tests\Method\Extension;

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

}
