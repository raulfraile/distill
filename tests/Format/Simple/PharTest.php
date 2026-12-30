<?php

declare(strict_types=1);

namespace Distill\Tests\Format\Simple;

use Distill\Format\Simple\Phar;
use Distill\Tests\Format\AbstractFormatTestCase;

class PharTest extends AbstractFormatTestCase
{
    public function setUp(): void
    {
        $this->format = new Phar();
    }

    public function testCompressionRatioLevelIsValid()
    {
        $this->assertLevelValid($this->format->getCompressionRatioLevel());
    }
}
