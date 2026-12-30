<?php

declare(strict_types=1);

namespace Distill\Tests\Method\Extension;

use Distill\Method;
use Distill\Tests\Method\AbstractMethodTestCase;

class ZipTest extends AbstractMethodTestCase
{
    public function setUp(): void
    {
        $this->method = new Method\Extension\Zip();

        if (false === $this->method->isSupported()) {
            $this->markTestSkipped('The zip extension method is not available');
        }

        parent::setUp();
    }

}
