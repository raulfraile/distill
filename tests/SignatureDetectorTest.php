<?php

declare(strict_types=1);

namespace Distill\Tests;

use Distill\Format;
use Distill\Format\FormatInterface;
use Distill\SignatureDetector;
use PHPUnit\Framework\Attributes\DataProvider;

class SignatureDetectorTest extends TestCase
{
    public function testFormatsAreDetectedAndDoNotContradictTheirExtension()
    {
        $detector = new SignatureDetector();
        $detectedFormats = [];

        foreach ($this->allFormats as $format) {
            foreach ($format->getExtensions() as $extension) {
                $file = $this->filesPath.'file_ok.'.$extension;
                if (!file_exists($file) || null === $detected = $detector->detect($file)) {
                    continue;
                }

                $detectedFormats[] = $extension;
                $this->assertFalse($detector->isContradiction($format, $detected), $extension.' detected as '.$detected->getName());
            }
        }

        foreach (['zip', 'jar', 'epub', 'gz', 'tar.gz', 'bz2', 'xz', 'zst', 'lz', 'z', '7z', 'rar', 'ar', 'deb', 'cab', 'cpio', 'squashfs', 'qcow2', 'vmdk', 'tar', 'iso'] as $extension) {
            $this->assertContains($extension, $detectedFormats);
        }
    }

    public function testOtherFilesAreNotDetected()
    {
        $detector = new SignatureDetector();

        $this->assertNull($detector->detect($this->filesPath.'file_fake.zip'));
        $this->assertNull($detector->detect($this->filesPath.'file_ok.shar'));
        $this->assertNull($detector->detect($this->createFile('data.exe', "MZ\0\0")));
        $this->assertNull($detector->detect($this->createFile('empty', '')));
        $this->assertNull($detector->detect($this->filesPath.'missing'));
    }

    #[DataProvider('contradictionsProvider')]
    public function testContradictions(bool $expected, FormatInterface $extensionFormat, FormatInterface $detected)
    {
        $this->assertSame($expected, (new SignatureDetector())->isContradiction($extensionFormat, $detected));
    }

    public static function contradictionsProvider(): array
    {
        return [
            'zip as rar' => [true, new Format\Simple\Rar(), new Format\Simple\Zip()],
            'zip as tar.gz' => [true, new Format\Composed\TarGz(), new Format\Simple\Zip()],
            'tar as tar.gz' => [true, new Format\Composed\TarGz(), new Format\Simple\Tar()],
            'gz as apk' => [true, new Format\Simple\ZipBased(), new Format\Simple\Gz()],
            'gz as tar.gz' => [false, new Format\Composed\TarGz(), new Format\Simple\Gz()],
            'zip as jar' => [false, new Format\Simple\Jar(), new Format\Simple\Zip()],
            'ar as deb' => [false, new Format\Simple\Deb(), new Format\Simple\Ar()],
            'deb as ar' => [false, new Format\Simple\Ar(), new Format\Simple\Deb()],
            'iso as img, which has no signature' => [false, new Format\Simple\Img(), new Format\Simple\Iso()],
            'zip as phar, which has no signature' => [false, new Format\Simple\Phar(), new Format\Simple\Zip()],
        ];
    }
}
