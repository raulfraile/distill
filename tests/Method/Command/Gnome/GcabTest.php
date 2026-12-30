<?php

declare(strict_types=1);

namespace Distill\Tests\Method\Command;

use Distill\Method;
use Distill\Tests\Method\AbstractMethodTestCase;

class GcabTest extends AbstractMethodTestCase
{
    public function setUp(): void
    {
        $this->method = new Method\Command\Gnome\Gcab();

        if (false === $this->method->isSupported()) {
            $this->markTestSkipped('The Gnome\\Gcab command is not installed');
        }

        parent::setUp();
    }

}
