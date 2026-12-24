<?php

namespace Distill\Tests\Method\Native;

use Distill\Method;
use Distill\Format;
use Distill\Tests\Method\AbstractMethodTestCase;

class TarExtractorTest extends AbstractMethodTestCase
{
    protected $validResources = [
        'file_ok', 'file_ok_no_dirs', 'file_ok_empty_file', 'file_ok_links'
    ];

    public function setUp(): void
    {
        $this->method = new Method\Native\TarExtractor();

        if (false === $this->method->isSupported()) {
            $this->markTestSkipped('The Native\\TarExtractor method is not available');
        }

        parent::setUp();
    }

    public function testFilesFillingWholeBlocks()
    {
        $files = ['a.txt' => str_repeat('a', 512), 'b.txt' => str_repeat('b', 1024), 'c.txt' => 'c'];

        $this->filesystem->mkdir($this->getTemporaryPath());
        $archive = new \PharData($this->getTemporaryPath().'/data.tar');
        foreach ($files as $name => $contents) {
            $archive->addFromString($name, $contents);
        }

        $target = $this->getTemporaryPath().'/target';
        $this->assertTrue($this->method->extract($this->getTemporaryPath().'/data.tar', $target, new Format\Simple\Tar()));

        foreach ($files as $name => $contents) {
            $this->assertStringEqualsFile($target.'/'.$name, $contents);
        }
    }
}
