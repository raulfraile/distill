<?php

declare(strict_types=1);

namespace Distill\Tests\Method\Extension;

use Distill\Method;
use Distill\Tests\Method\AbstractMethodTestCase;

class PharDataTest extends AbstractMethodTestCase
{
    public function setUp(): void
    {
        $this->method = new Method\Extension\PharData();

        if (false === $this->method->isSupported()) {
            $this->markTestSkipped('The PharData method is not available');
        }

        parent::setUp();
    }

}
