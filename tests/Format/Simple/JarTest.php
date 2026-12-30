<?php

declare(strict_types=1);

namespace Distill\Tests\Format\Simple;

use Distill\Format\Simple\Jar;
use Distill\Tests\Format\AbstractFormatTestCase;

class JarTest extends AbstractFormatTestCase
{
    public function setUp(): void
    {
        $this->format = new Jar();
    }

    public function testCompressionRatioLevelIsValid()
    {
        $this->assertLevelValid($this->format->getCompressionRatioLevel());
    }
}
