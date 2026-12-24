<?php

namespace Distill\Tests\Method\Native;

use Distill\Method;
use Distill\Format;
use Distill\Tests\Method\AbstractMethodTestCase;

class GzipExtractorTest extends AbstractMethodTestCase
{
    public function setUp(): void
    {
        $this->method = new Method\Native\GzipExtractor();

        if (false === $this->method->isSupported()) {
            $this->markTestSkipped('The Native\\GzipExtractor method is not available');
        }

        parent::setUp();
    }

}
