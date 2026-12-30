<?php

declare(strict_types=1);

namespace Distill\Tests\Format\Simple;

use Distill\Format\Simple\Gz;
use Distill\Tests\Format\AbstractFormatTestCase;

class GzTest extends AbstractFormatTestCase
{
    public function setUp(): void
    {
        $this->format = new Gz();
    }

    public function testCompressionRatioLevelIsValid()
    {
        $this->assertLevelValid($this->format->getCompressionRatioLevel());
    }
}
