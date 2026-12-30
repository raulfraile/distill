<?php

declare(strict_types=1);

namespace Distill\Tests\Method\Extension;

use Distill\Method;
use Distill\Tests\Method\AbstractMethodTestCase;

class RarTest extends AbstractMethodTestCase
{
    public function setUp(): void
    {
        $this->method = new Method\Extension\Rar();

        if (false === $this->method->isSupported()) {
            $this->markTestSkipped('The rar extension method is not available');
        }

        parent::setUp();
    }

}
