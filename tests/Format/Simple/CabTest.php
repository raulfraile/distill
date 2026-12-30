<?php

declare(strict_types=1);

namespace Distill\Tests\Format\Simple;

use Distill\Format\Simple\Cab;
use Distill\Tests\Format\AbstractFormatTestCase;

class CabTest extends AbstractFormatTestCase
{
    public function setUp(): void
    {
        $this->format = new Cab();
    }

    public function testCompressionRatioLevelIsValid()
    {
        $this->assertLevelValid($this->format->getCompressionRatioLevel());
    }
}
