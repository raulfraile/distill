<?php

declare(strict_types=1);

namespace Distill\Tests\Method\Command;

use Distill\Format;
use Distill\Format\FormatInterface;
use Distill\Format\Simple\Zip;
use Distill\Method;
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

        $format = new class extends Zip {
            public static string $sample = '';

            public static function getSamples(): array
            {
                return [FormatInterface::SAMPLE_REGULAR => self::$sample];
            }
        };
        $format::$sample = 'phar://'.$file.'/file.zip';

        $this->assertTrue((new \ReflectionMethod($this->method, 'checkFormatSupport'))->invoke($this->method, $format));
    }

    public function testOtherNamesOfTheCommand()
    {
        $this->skipOnWindows('it is always "7z"');
        $path = getenv('PATH');
        $command = exec('command -v 7z || command -v 7zz || command -v 7za');

        foreach (['7z', '7zz', '7za'] as $name) {
            $script = $this->createFile('bin-'.$name.'/'.$name, "#!/bin/sh\nPATH=".escapeshellarg($path).' exec '.escapeshellarg($command).' "$@"'."\n");
            chmod($script, 0o755);
            putenv('PATH='.dirname($script));

            try {
                $method = new Method\Command\X7Zip();
                $target = $this->getTemporaryPath().'/target-'.$name;
                $this->assertTrue($method->isSupported());
                $this->assertTrue($method->extract($this->filesPath.'file_ok.7z', $target, new Format\Simple\X7z()));
                $this->assertNotEmpty($method->listEntries($this->filesPath.'file_ok.7z', new Format\Simple\X7z()));
            } finally {
                putenv('PATH='.$path);
            }
            $this->assertUncompressed($target, 'file_ok.7z');
        }
    }
}
