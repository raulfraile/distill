<?php

declare(strict_types=1);

namespace Distill\Tests\Method\Command;

use Distill\Method;
use Distill\Tests\Method\AbstractMethodTestCase;

class GnuGzipTest extends AbstractMethodTestCase
{
    public function setUp(): void
    {
        $this->method = new Method\Command\GnuGzip();

        if (false === $this->method->isSupported()) {
            $this->markTestSkipped('The GNU gzip command is not installed');
        }

        parent::setUp();
    }

}
