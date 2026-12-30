<?php

declare(strict_types=1);

namespace Distill\Tests\Format\Simple;

use Distill\Format\Simple\Rar;
use Distill\Tests\Format\AbstractFormatTestCase;

class RarTest extends AbstractFormatTestCase
{
    public function setUp(): void
    {
        $this->format = new Rar();
    }

    public function testCompressionRatioLevelIsValid()
    {
        $this->assertLevelValid($this->format->getCompressionRatioLevel());
    }
}
