<?php

declare(strict_types=1);

namespace Distill\Tests\Method\Command;

use Distill\Method;
use Distill\Tests\Method\AbstractMethodTestCase;

class CabextractTest extends AbstractMethodTestCase
{
    public function setUp(): void
    {
        $this->method = new Method\Command\Cabextract();

        if (false === $this->method->isSupported()) {
            $this->markTestSkipped('The cabextract command is not installed');
        }

        parent::setUp();
    }

}
