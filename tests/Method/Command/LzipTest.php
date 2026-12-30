<?php

declare(strict_types=1);

namespace Distill\Tests\Method\Command;

use Distill\Method;
use Distill\Tests\Method\AbstractMethodTestCase;

class LzipTest extends AbstractMethodTestCase
{
    public function setUp(): void
    {
        $this->method = new Method\Command\Lzip();

        if (false === $this->method->isSupported()) {
            $this->markTestSkipped('The lzip command is not installed');
        }

        parent::setUp();
    }

}
