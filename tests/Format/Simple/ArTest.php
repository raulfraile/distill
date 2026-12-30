<?php

declare(strict_types=1);

namespace Distill\Tests\Format\Simple;

use Distill\Format\Simple\Ar;
use Distill\Tests\Format\AbstractFormatTestCase;

class ArTest extends AbstractFormatTestCase
{
    public function setUp(): void
    {
        $this->format = new Ar();
    }

    public function testCompressionRatioLevelIsValid()
    {
        $this->assertLevelValid($this->format->getCompressionRatioLevel());
    }
}
