<?php

declare(strict_types=1);

namespace Distill\Tests\Format\Composed;

use Distill\Format\Composed\TarGz;
use Distill\Tests\Format\AbstractFormatTestCase;

class TarGzTest extends AbstractFormatTestCase
{
    public function setUp(): void
    {
        $this->format = new TarGz();
    }

    public function testCompressionRatioLevelIsValid()
    {
        $this->assertLevelValid($this->format->getCompressionRatioLevel());
    }
}
