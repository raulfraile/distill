<?php

declare(strict_types=1);

namespace Distill\Tests\Method\Command;

use Distill\Format\FormatInterface;
use Distill\Format\Simple;
use Distill\Method\Command;
use Distill\Method\MethodInterface;
use Distill\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class ExistingFilesTest extends TestCase
{
    /**
     * The commands must not fail, or ask what to do, if the files already exist.
     */
    #[DataProvider('methodsProvider')]
    public function testFilesAreCreatedAndOverwritten(MethodInterface $method, FormatInterface $format, string $extension, string $name)
    {
        if (!$method->isSupported()) {
            $this->markTestSkipped('The command is not installed');
        }

        // several levels that do not exist
        $target = $this->getTemporaryPath().'/new/target';
        $source = $this->filesPath.'file_ok.'.$extension;

        $this->assertTrue($method->extract($source, $target, $format));
        $this->assertStringEqualsFile($target.'/'.$name, "1.txt file\n");

        file_put_contents($target.'/'.$name, 'changed');

        $this->assertTrue($method->extract($source, $target, $format));
        $this->assertStringEqualsFile($target.'/'.$name, "1.txt file\n");
    }

    public static function methodsProvider(): array
    {
        return [
            'unzip' => [new Command\Unzip(), new Simple\Zip(), 'zip', '1.txt'],
            'unrar' => [new Command\Unrar(), new Simple\Rar(), 'rar', '1.txt'],
            '7z' => [new Command\X7Zip(), new Simple\X7z(), '7z', '1.txt'],
            'tar' => [new Command\GnuTar(), new Simple\Tar(), 'tar', '1.txt'],
            'bsdtar' => [new Command\Bsdtar(), new Simple\X7z(), '7z', '1.txt'],
            'cpio' => [new Command\Cpio(), new Simple\Cpio(), 'cpio', '1.txt'],
            'ar' => [new Command\Ar(), new Simple\Ar(), 'ar', '1.txt'],
            'cabextract' => [new Command\Cabextract(), new Simple\Cab(), 'cab', '1.txt'],
            'gzip' => [new Command\GnuGzip(), new Simple\Gz(), 'gz', '1.txt'],
            'bzip2' => [new Command\Bzip2(), new Simple\Bz2(), 'bz2', 'file_ok'],
            'xz' => [new Command\Xz(), new Simple\Xz(), 'xz', 'file_ok'],
        ];
    }
}
