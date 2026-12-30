<?php

declare(strict_types=1);

namespace Distill\Tests\Format\Composed;

use Distill\Format\Composed\TarBz2;
use Distill\Tests\Format\AbstractFormatTestCase;

class TarBz2Test extends AbstractFormatTestCase
{
    public function setUp(): void
    {
        $this->format = new TarBz2();
    }

    public function testCompressionRatioLevelIsValid()
    {
        $this->assertLevelValid($this->format->getCompressionRatioLevel());
    }
}
