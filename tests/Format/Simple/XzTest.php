<?php

declare(strict_types=1);

namespace Distill\Tests\Format\Simple;

use Distill\Format\Simple\Xz;
use Distill\Tests\Format\AbstractFormatTestCase;

class XzTest extends AbstractFormatTestCase
{
    public function setUp(): void
    {
        $this->format = new Xz();
    }

    public function testCompressionRatioLevelIsValid()
    {
        $this->assertLevelValid($this->format->getCompressionRatioLevel());
    }
}
