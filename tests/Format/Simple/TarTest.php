<?php

declare(strict_types=1);

namespace Distill\Tests\Format\Simple;

use Distill\Format\Simple\Tar;
use Distill\Tests\Format\AbstractFormatTestCase;

class TarTest extends AbstractFormatTestCase
{
    public function setUp(): void
    {
        $this->format = new Tar();
    }

    public function testCompressionRatioLevelIsValid()
    {
        $this->assertLevelValid($this->format->getCompressionRatioLevel());
    }
}
