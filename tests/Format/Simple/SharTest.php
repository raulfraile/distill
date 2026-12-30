<?php

declare(strict_types=1);

namespace Distill\Tests\Format\Simple;

use Distill\Format\Simple\Shar;
use Distill\Tests\Format\AbstractFormatTestCase;

class SharTest extends AbstractFormatTestCase
{
    public function setUp(): void
    {
        $this->format = new Shar();
    }

    public function testCompressionRatioLevelIsValid()
    {
        $this->assertLevelValid($this->format->getCompressionRatioLevel());
    }
}
