<?php

namespace Distill\Tests\Method\Command;

use Distill\Method;
use Distill\Format;
use Distill\Tests\Method\AbstractMethodTestCase;

class ZstdTest extends AbstractMethodTestCase
{
    public function setUp(): void
    {
        $this->method = new Method\Command\Zstd();

        if (false === $this->method->isSupported()) {
            $this->markTestSkipped('The zstd command is not installed');
        }

        parent::setUp();
    }

}
