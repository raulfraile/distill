<?php

declare(strict_types=1);

namespace Distill\Tests\Format\Simple;

use Distill\Format\Simple\X7z;
use Distill\Tests\Format\AbstractFormatTestCase;

class X7zTest extends AbstractFormatTestCase
{
    public function setUp(): void
    {
        $this->format = new X7z();
    }

    public function testCompressionRatioLevelIsValid()
    {
        $this->assertLevelValid($this->format->getCompressionRatioLevel());
    }
}
