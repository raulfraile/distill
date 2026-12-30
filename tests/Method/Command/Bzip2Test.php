<?php

declare(strict_types=1);

namespace Distill\Tests\Method\Command;

use Distill\Method;
use Distill\Tests\Method\AbstractMethodTestCase;

class Bzip2Test extends AbstractMethodTestCase
{
    public function setUp(): void
    {
        $this->method = new Method\Command\Bzip2();

        if (false === $this->method->isSupported()) {
            $this->markTestSkipped('The bzip2 command is not installed');
        }

        parent::setUp();
    }

}
