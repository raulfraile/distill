<?php

declare(strict_types=1);

namespace Distill\Tests\Method\Extension;

use Distill\Method;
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
