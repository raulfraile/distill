<?php

declare(strict_types=1);

namespace Distill\Tests;

use Distill\Distill;
use Distill\Extractor\Util\Filesystem;
use Distill\Format\FormatInterface;
use Distill\Method\Command\Unshar;
use Distill\Method\MethodInterface;

abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    /**
     * Test files path
     * @var string
     */
    protected $filesPath;

    /**
     * @var FormatInterface[]
     */
    protected $allFormats;

    /**
     * @var MethodInterface[]
     */
    protected $allMethods;

    protected $temporaryPath;

    /**
     * @var Filesystem
     */
    protected $filesystem;

    public function setUp(): void
    {
        $this->filesPath = __DIR__.'/Resources/files/';

        $this->allFormats = $this->createAll('Format', ['Simple', 'Composed']);
        $this->allMethods = $this->createAll('Method', ['Command', 'Command/Gnome', 'Extension', 'Extension/Pear', 'Native']);

        $this->filesystem = new Filesystem();

        $this->temporaryPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid();

    }

    /**
     * Creates an object of each non-abstract class in the given directories.
     */
    private function createAll(string $namespace, array $directories): array
    {
        $objects = [];
        foreach ($directories as $directory) {
            foreach (glob(__DIR__."/../src/$namespace/$directory/*.php") as $file) {
                $className = "Distill\\$namespace\\".str_replace('/', '\\', $directory).'\\'.basename($file, '.php');
                if (!(new \ReflectionClass($className))->isAbstract()) {
                    $objects[] = new $className();
                }
            }
        }

        return $objects;
    }

    public function tearDown(): void
    {
        $this->filesystem = new Filesystem();
        if (null !== $this->temporaryPath) {
            $this->filesystem->removeTemporaryDirectory($this->temporaryPath);
        }
    }

    protected function getTemporaryPath()
    {
        return $this->temporaryPath;
    }

    /**
     * Creates a file in the temporary path.
     * @param string $name     File name.
     * @param string $contents Contents.
     *
     * @return string Full path.
     */
    protected function createFile(string $name, string $contents): string
    {
        $path = $this->temporaryPath.'/'.$name;
        $this->filesystem->mkdir(dirname($path));
        file_put_contents($path, $contents);

        return $path;
    }

    /**
     * Skips a test on Windows.
     * @param string $reason
     */
    protected function skipOnWindows(string $reason): void
    {
        if ('\\' === DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('On Windows '.$reason);
        }
    }

    /**
     * Gets an object for each method that supports a format, with only that method.
     *
     * @return Distill[]
     */
    protected function getDistills(string $extension): array
    {
        $class = 'Distill\\Format\\Simple\\'.('7z' === $extension ? 'X7z' : ucfirst($extension));
        $format = new $class();
        $distills = [];
        foreach ($this->allMethods as $method) {
            if (!$method->isSupported() || $method instanceof Unshar) {
                continue;
            }

            $distill = new Distill();
            foreach ($this->allMethods as $other) {
                if ($other->getName() !== $method->getName()) {
                    $distill->disableMethod($other->getName());
                }
            }
            if ($method->isFormatSupported($format)) {
                $distills[$method->getName()] = $distill;
            }
        }

        return $distills;
    }

    /**
     * Creates a tar file with files, or links if the contents are null.
     */
    protected function createTarContents(array $files, string $link = ''): string
    {
        $tar = '';
        foreach ($files as $name => $contents) {
            $header = str_pad((string) $name, 100, "\0")."0000644\0"."0000000\0"."0000000\0".sprintf('%011o', strlen((string) $contents))."\0"
                .sprintf('%011o', 1000000000)."\0".'        '.(null === $contents ? '2' : '0').str_pad(null === $contents ? $link : '', 100, "\0")."ustar\0"."00";
            $header = str_pad($header, 512, "\0");
            $header = substr_replace($header, sprintf('%06o', array_sum(unpack('C*', $header)))."\0 ", 148, 8);
            $tar .= $header.str_pad((string) $contents, 512 * (int) ceil(strlen((string) $contents) / 512), "\0");
        }

        return $tar.('' === $link ? str_repeat("\0", 1024) : '');
    }

    protected function clearTemporaryPath()
    {
        $this->filesystem->removeTemporaryDirectory($this->temporaryPath);
    }

    protected function checkDirectoryFiles($origin, $target)
    {
        $this->assertEquals($this->getDirectoryHash($origin), $this->getDirectoryHash($target));
    }

    protected function getDirectoryHash($directory)
    {
        $files = [];

        $directoryIterator = new \RecursiveDirectoryIterator($directory, \FilesystemIterator::CURRENT_AS_FILEINFO | \FilesystemIterator::SKIP_DOTS);

        $objects = new \RecursiveIteratorIterator($directoryIterator, \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($objects as $name => $object) {
            /** @var \SplFileInfo $object */
            $key = preg_replace('#^'.preg_quote($directory).'#', '', $object->getPathName());

            $files[$key] = $object->getRealPath();
        }

        ksort($files);

        $hash = hash_init('sha512');
        foreach ($files as $fileRelativePath => $fileFullPath) {
            hash_update($hash, $fileRelativePath.file_get_contents($fileFullPath));
        }

        return hash_final($hash);
    }

    protected function assertUncompressed($directory, $originalFile, $isSingleFile = false, $prefixRemove = '')
    {
        $this->assertTrue(
            $this->compareUncompressed($directory, $originalFile, $isSingleFile, $prefixRemove),
            'uncompressed fail '.$originalFile
        );
    }

    protected function compareUncompressed($directory, $originalFile, $isSingleFile = false, $prefixRemove = '')
    {
        if (false === file_exists($this->filesPath.$originalFile.'.key')) {
            return true;
        }

        $keys = [];
        $lines = explode("\n", file_get_contents($this->filesPath.$originalFile.'.key'));
        foreach ($lines as $line) {
            $lineParts = explode('|', $line);

            $key = preg_replace('#^'.preg_quote($prefixRemove).'#', '', $lineParts[0]);
            $content = str_replace('__nl__', "\n", $lineParts[1]);

            if ($content != '') {
                $content .= "\n";
            }

            $keys[$key] = $content;
        }

        $directoryIterator = new \RecursiveDirectoryIterator($directory, \FilesystemIterator::CURRENT_AS_FILEINFO | \FilesystemIterator::SKIP_DOTS);

        $objects = new \RecursiveIteratorIterator($directoryIterator, \RecursiveIteratorIterator::SELF_FIRST);

        foreach ($objects as $name => $object) {
            /** @var \SplFileInfo $object */

            if ($object->isDir()) {
                continue;
            }

            if ($isSingleFile) {
                return implode('', $keys) === file_get_contents($object->getRealPath());
            }

            $key = str_replace(DIRECTORY_SEPARATOR, '/', substr($object->getPathName(), strlen($directory)));

            if (false === array_key_exists($key, $keys)) {
                return false;
            }

            $contents = file_get_contents($object->getRealPath());
            $contents = str_replace("\r\n", "\n", $contents);

            if ($keys[$key] != $contents) {
                return false;
            }

            unset($keys[$key]);
        }

        return empty($keys);
    }
}
