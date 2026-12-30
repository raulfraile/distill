<?php

declare(strict_types=1);

namespace Distill\Tests\Extractor\Util;

use Distill\Tests\TestCase;

class FilesystemTest extends TestCase
{
    public function testRemoveDoesNotFollowLinks()
    {
        $outside = $this->createFile('outside/file.txt', 'content');
        $this->createFile('directory/sub/file.txt', 'content');
        $directory = $this->getTemporaryPath().'/directory';
        symlink(dirname($outside), $directory.'/link');
        @symlink('missing', $directory.'/broken');

        $this->assertTrue($this->filesystem->remove($directory));

        $this->assertDirectoryDoesNotExist($directory);
        $this->assertFileExists($outside);
        $this->assertFalse($this->filesystem->remove($directory));
    }

    public function testReadOnlyFilesAreRemoved()
    {
        chmod($this->createFile('directory/file', 'content'), 0o444);

        $this->assertTrue($this->filesystem->remove($this->getTemporaryPath().'/directory'));
        $this->assertDirectoryDoesNotExist($this->getTemporaryPath().'/directory');
    }

    public function testRootDirectoryIsNotRemoved()
    {
        $this->expectException(\RuntimeException::class);

        $this->filesystem->remove('/');
    }

    public function testCopyDirectoryKeepsLinksPermissionsAndDates()
    {
        $this->skipOnWindows('there are not Unix permissions');

        chmod($this->createFile('source/sub/script.sh', 'content'), 0o755);
        touch($this->getTemporaryPath().'/source/sub/script.sh', 1000000000);
        touch($this->getTemporaryPath().'/source/sub', 1100000000);
        symlink('sub/script.sh', $this->getTemporaryPath().'/source/link');
        $target = $this->getTemporaryPath().'/target';

        $this->filesystem->copyDirectory($this->getTemporaryPath().'/source', $target);

        $this->assertStringEqualsFile($target.'/sub/script.sh', 'content');
        $this->assertSame(0o755, fileperms($target.'/sub/script.sh') & 0o777);
        $this->assertSame(1000000000, filemtime($target.'/sub/script.sh'));
        $this->assertSame(1100000000, filemtime($target.'/sub'));
        $this->assertSame('sub/script.sh', readlink($target.'/link'));
    }
}
