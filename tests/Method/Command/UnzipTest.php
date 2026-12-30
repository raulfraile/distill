<?php

declare(strict_types=1);

namespace Distill\Tests\Method\Command\Unzip;

use Distill\Method;
use Distill\Tests\Method\AbstractMethodTestCase;

class UnzipTest extends AbstractMethodTestCase
{
    public function setUp(): void
    {
        $this->method = new Method\Command\Unzip();

        if (false === $this->method->isSupported()) {
            $this->markTestSkipped('The unzip command is not installed');
        }

        parent::setUp();
    }

}
