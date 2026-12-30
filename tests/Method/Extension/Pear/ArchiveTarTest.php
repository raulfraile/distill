<?php

declare(strict_types=1);

namespace Distill\Tests\Method\Extension\Pear;

use Distill\Method;
use Distill\Tests\Method\AbstractMethodTestCase;

class ArchiveTarTest extends AbstractMethodTestCase
{
    public function setUp(): void
    {
        if (!class_exists('\\Archive_Tar')) {
            $this->markTestSkipped('Archive_Tar not installed');
        }

        $this->method = new Method\Extension\Pear\ArchiveTar();
        parent::setUp();
    }

}
