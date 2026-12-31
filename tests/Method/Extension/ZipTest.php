<?php

declare(strict_types=1);

namespace Distill\Tests\Method\Extension;

use Distill\Exception\IO\Input\FileCorruptedException;
use Distill\Format\Simple\Zip;
use Distill\Method;
use Distill\Tests\Method\AbstractMethodTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class ZipTest extends AbstractMethodTestCase
{
    public function setUp(): void
    {
        $this->method = new Method\Extension\Zip();

        if (false === $this->method->isSupported()) {
            $this->markTestSkipped('The zip extension method is not available');
        }

        parent::setUp();
    }

    public function testLinksAndPermissionsAreRestored()
    {
        $this->skipOnWindows('the links and permissions are different');

        $file = $this->createZip([
            ['dir/run', 'content', 0o100755],
            ['private', 'content', 0o104600],
            ['link', 'dir/run', 0o120777],
        ]);
        $target = $this->getTemporaryPath().'/target';
        $this->assertTrue($this->method->extract($file, $target, new Zip()));

        $this->assertSame('dir/run', readlink($target.'/link'));
        $this->assertSame(0o755 & ~umask(), fileperms($target.'/dir/run') & 0o7777);
        $this->assertSame(0o600, fileperms($target.'/private') & 0o7777);
    }

    #[DataProvider('getUnsafeFiles')]
    public function testFilesOutsideTheTargetAreRejected(array $entries)
    {
        $this->skipOnWindows('the links need permissions');

        mkdir($outside = $this->getTemporaryPath().'/outside', 0o777, true);
        try {
            $this->method->extract($this->createZip($entries), $this->getTemporaryPath().'/target', new Zip());
            $this->fail('It should be rejected');
        } catch (FileCorruptedException) {
            $this->assertSame(['.', '..'], scandir($outside));
        }
    }

    public static function getUnsafeFiles(): array
    {
        return [
            'parent directory' => [[['../outside/evil', 'content', 0o100644]]],
            'through a link' => [[['link', '../outside', 0o120777], ['link/evil', 'content', 0o100644]]],
            'empty link' => [[['link', '', 0o120777]]],
        ];
    }

    public function testDamagedFilesAreRejected()
    {
        $file = $this->createZip([['a.txt', str_repeat('content', 100), 0o100644]], \ZipArchive::CM_STORE);
        file_put_contents($file, str_replace('contentcontent', 'contentCONTENT', file_get_contents($file)));

        $this->expectException(FileCorruptedException::class);
        $this->method->extract($file, $this->getTemporaryPath().'/target', new Zip());
    }

    /**
     * Creates a zip file. Each entry has a name, contents and mode.
     */
    private function createZip(array $entries, int $compression = \ZipArchive::CM_DEFAULT): string
    {
        $file = $this->createFile('data.zip', '');
        $archive = new \ZipArchive();
        $archive->open($file, \ZipArchive::OVERWRITE);
        foreach ($entries as [$name, $contents, $mode]) {
            $archive->addFromString($name, $contents);
            $archive->setCompressionName($name, $compression);
            $archive->setExternalAttributesName($name, \ZipArchive::OPSYS_UNIX, $mode << 16);
        }
        $archive->close();

        return $file;
    }
}
