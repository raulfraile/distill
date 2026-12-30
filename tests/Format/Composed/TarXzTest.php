<?php

declare(strict_types=1);

namespace Distill\Tests\Format\Composed;

use Distill\Format\Composed\TarXz;
use Distill\Tests\Format\AbstractFormatTestCase;

class TarXzTest extends AbstractFormatTestCase
{
    public function setUp(): void
    {
        $this->format = new TarXz();
    }

    public function testCompressionRatioLevelIsValid()
    {
        $this->assertLevelValid($this->format->getCompressionRatioLevel());
    }
}
