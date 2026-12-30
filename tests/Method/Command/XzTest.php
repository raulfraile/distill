<?php

declare(strict_types=1);

namespace Distill\Tests\Method\Command\Xz;

use Distill\Method;
use Distill\Tests\Method\AbstractMethodTestCase;

class XzTest extends AbstractMethodTestCase
{
    public function setUp(): void
    {
        $this->method = new Method\Command\Xz();

        if (false === $this->method->isSupported()) {
            $this->markTestSkipped('The xz command is not installed');
        }

        parent::setUp();
    }

}
