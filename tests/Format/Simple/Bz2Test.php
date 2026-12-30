<?php

declare(strict_types=1);

namespace Distill\Tests\Format\Simple;

use Distill\Format\Simple\Bz2;
use Distill\Tests\Format\AbstractFormatTestCase;

class Bz2Test extends AbstractFormatTestCase
{
    public function setUp(): void
    {
        $this->format = new Bz2();
    }

    public function testCompressionRatioLevelIsValid()
    {
        $this->assertLevelValid($this->format->getCompressionRatioLevel());
    }
}
