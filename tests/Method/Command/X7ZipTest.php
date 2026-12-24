<?php

namespace Distill\Tests\Method\Command;

use Distill\Format\FormatInterface;
use Distill\Format\Simple\Zip;
use Distill\Method;
use Distill\Format;
use Distill\Tests\Method\AbstractMethodTestCase;

class X7ZipTest extends AbstractMethodTestCase
{
    public function setUp(): void
    {
        $this->method = new Method\Command\X7Zip();

        if (false === $this->method->isSupported()) {
            $this->markTestSkipped('The 7zip command is not installed');
        }

        parent::setUp();
    }

    public function testTargetIsEscaped()
    {
        $target = $this->getTemporaryPath().'/with spaces; $(touch injected)';

        $this->assertTrue($this->extract('file_ok.7z', $target, new Format\Simple\X7z()));
        $this->assertUncompressed($target, 'file_ok.7z');
    }

    public function testSamplesInsideAPhar()
    {
        $file = $this->createFile('samples.tar', '');
        unlink($file);
        $phar = new \PharData($file);
        $phar->addFile(Zip::getSamples()[FormatInterface::SAMPLE_REGULAR], 'file.zip');

        $format = new class() extends Zip {
            public static string $sample = '';

            public static function getSamples(): array
            {
                return [FormatInterface::SAMPLE_REGULAR => self::$sample];
            }
        };
        $format::$sample = 'phar://'.$file.'/file.zip';

        $this->assertTrue((new \ReflectionMethod($this->method, 'checkFormatSupport'))->invoke($this->method, $format));
    }
}
