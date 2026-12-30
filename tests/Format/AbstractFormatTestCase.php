<?php

declare(strict_types=1);

namespace Distill\Tests\Format;

use Distill\Format\FormatInterface;
use Distill\Tests\TestCase;

abstract class AbstractFormatTestCase extends TestCase
{
    /** @var FormatInterface $format */
    protected $format;

    public function setUp(): void {}

    protected function assertLevelValid($value)
    {
        $this->assertGreaterThanOrEqual(0, $value);
        $this->assertLessThanOrEqual(10, $value);
    }
}
