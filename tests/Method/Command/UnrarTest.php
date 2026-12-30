<?php

declare(strict_types=1);

namespace Distill\Tests\Method\Command;

use Distill\Method;
use Distill\Tests\Method\AbstractMethodTestCase;

class UnrarTest extends AbstractMethodTestCase
{
    public function setUp(): void
    {
        $this->method = new Method\Command\Unrar();

        if (false === $this->method->isSupported()) {
            $this->markTestSkipped('The unrar command is not installed');
        }

        parent::setUp();
    }

}
