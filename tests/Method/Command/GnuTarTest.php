<?php

declare(strict_types=1);

namespace Distill\Tests\Method\Command;

use Distill\Method;
use Distill\Tests\Method\AbstractMethodTestCase;

class GnuTarTest extends AbstractMethodTestCase
{
    public function setUp(): void
    {
        $this->method = new Method\Command\GnuTar();

        if (false === $this->method->isSupported()) {
            $this->markTestSkipped('The GNU tar command is not installed');
        }

        parent::setUp();
    }

}
