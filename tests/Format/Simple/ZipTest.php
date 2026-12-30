<?php

declare(strict_types=1);

namespace Distill\Tests\Format\Simple;

use Distill\Format\Simple\Zip;
use Distill\Tests\Format\AbstractFormatTestCase;

class ZipTest extends AbstractFormatTestCase
{
    public function setUp(): void
    {
        $this->format = new Zip();
    }

    public function testCompressionRatioLevelIsValid()
    {
        $this->assertLevelValid($this->format->getCompressionRatioLevel());
    }
}
