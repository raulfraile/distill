<?php

declare(strict_types=1);

namespace Distill\Tests\Format\Simple;

use Distill\Format\Simple\Cpio;
use Distill\Tests\Format\AbstractFormatTestCase;

class CpioTest extends AbstractFormatTestCase
{
    public function setUp(): void
    {
        $this->format = new Cpio();
    }

    public function testCompressionRatioLevelIsValid()
    {
        $this->assertLevelValid($this->format->getCompressionRatioLevel());
    }
}
