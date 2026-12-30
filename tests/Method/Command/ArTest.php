<?php

declare(strict_types=1);

namespace Distill\Tests\Method\Command;

use Distill\Method;
use Distill\Tests\Method\AbstractMethodTestCase;

class ArTest extends AbstractMethodTestCase
{
    public function setUp(): void
    {
        $this->method = new Method\Command\Ar();

        if (false === $this->method->isSupported()) {
            $this->markTestSkipped('The ar command is not installed');
        }

        parent::setUp();
    }

}
