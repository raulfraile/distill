<?php

/*
 * This file is part of the Distill package.
 *
 * (c) Raul Fraile <raulfraile@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Distill\Tests;

use Distill\Distill;
use Distill\Exception\IO\Input\FileCorruptedException;
use Distill\Extractor\Extractor;
use Distill\Format\FormatInterface;
use Distill\Format\Simple;
use Distill\Method\Command;
use Distill\Method\Extension;
use Distill\Method\MethodInterface;
use Distill\Method\Native;
use Distill\SupportChecker;
use PHPUnit\Framework\Attributes\DataProvider;

class MethodOrderTest extends TestCase
{
    #[DataProvider('getOrders')]
    public function testMethodsAreUsedInOrder(FormatInterface $format, array $expected)
    {
        $this->assertSame($expected, $this->getOrder($expected, $format));
        $this->assertSame($expected, $this->getOrder(array_reverse($expected), $format));
    }

    public static function getOrders(): array
    {
        return [
            'gz' => [new Simple\Gz(), [Extension\Zlib::class, Command\GnuGzip::class, Command\X7Zip::class, Native\GzipExtractor::class]],
            'bz2' => [new Simple\Bz2(), [Extension\Bzip2::class, Command\Bzip2::class, Command\X7Zip::class]],
            'xz' => [new Simple\Xz(), [Command\Xz::class, Command\X7Zip::class, Native\XzExtractor::class]],
            'tar' => [new Simple\Tar(), [Command\GnuTar::class, Command\X7Zip::class, Native\TarExtractor::class, Extension\PharData::class]],
            'zip' => [new Simple\Zip(), [Command\X7Zip::class, Command\Unzip::class, Extension\Zip::class, Native\ZipExtractor::class]],
        ];
    }

    #[DataProvider('getGzContents')]
    public function testGzFilesAreChecked(string $contents, ?string $expected)
    {
        $this->checkContents('gz', $contents, $expected);
    }

    public static function getGzContents(): array
    {
        $text = implode(' ', range(1, 20000));
        $file = gzencode($text);

        return [
            'valid' => [$file, $text],
            'empty' => [gzencode(''), ''],
            'several members' => [gzencode('a').gzencode('').$file, 'a'.$text],
            'wrong checksum' => [self::damage($file, -8), null],
            'wrong size' => [self::damage($file, -3), null],
            'truncated' => [substr($file, 0, 10000), null],
            'without the checksum' => [substr($file, 0, -8), null],
            'second member truncated' => [$file.substr($file, 0, 10000), null],
        ];
    }

    #[DataProvider('getBz2Contents')]
    public function testBz2FilesAreChecked(\Closure $getContents, ?string $expected)
    {
        if (!function_exists('bzcompress')) {
            $this->markTestSkipped('The bz2 extension is needed to create the files');
        }

        $this->checkContents('bz2', $getContents(), $expected);
    }

    public static function getBz2Contents(): array
    {
        $text = implode(' ', range(1, 20000));
        mt_srand(1);
        $noise = '';
        for ($i = 0; $i < 70000; $i++) {
            $noise .= chr(mt_rand(0, 255));
        }

        return [
            'valid' => [fn() => bzcompress($text), $text],
            'empty' => [fn() => bzcompress(''), ''],
            'several streams' => [fn() => bzcompress('a').bzcompress('').bzcompress($text), 'a'.$text],
            // the second one starts after the first part that is read
            'several big streams' => [fn() => bzcompress($noise).bzcompress($text).bzcompress($noise), $noise.$text.$noise],
            'wrong checksum' => [fn() => self::damage(bzcompress($text), -3), null],
            'truncated' => [fn() => substr(bzcompress($text), 0, 5000), null],
            'without the end' => [fn() => substr(bzcompress($text), 0, -4), null],
            'second stream truncated' => [fn() => bzcompress($text).substr(bzcompress($text), 0, 5000), null],
        ];
    }

    public function testBz2StreamsAreFoundInAnyPosition()
    {
        if (!function_exists('bzcompress')) {
            $this->markTestSkipped('The bz2 extension is needed to create the files');
        }

        $findStreams = new \ReflectionMethod(Extension\Bzip2::class, 'findStreams');
        $header = substr(bzcompress('a'), 0, 10);
        for ($position = 65536 - 12; $position <= 65536 + 2; $position++) {
            $file = $this->createFile('data.bz2', str_pad($header, $position, '-').$header.'----');
            $positions = iterator_to_array($findStreams->invoke(new Extension\Bzip2(), $file), false);
            $this->assertSame([0, $position], $positions);
        }
    }

    public function testLinksAreKeptWithoutCommands()
    {
        $this->skipOnWindows('the links need permissions');

        $directory = $this->getTemporaryPath().'/source';
        mkdir($directory, 0o777, true);
        file_put_contents($directory.'/file', 'content');
        symlink('file', $directory.'/link');
        exec('tar czf '.escapeshellarg($directory.'.tar.gz').' -C '.escapeshellarg($directory).' file link', $output, $code);
        $this->assertSame(0, $code);

        $distill = new Distill();
        foreach ($this->allMethods as $method) {
            if ($method instanceof Command\AbstractCommandMethod) {
                $distill->disableMethod($method->getName());
            }
        }

        $target = $this->getTemporaryPath().'/target';
        $this->assertTrue($distill->extract($directory.'.tar.gz', $target));
        $this->assertTrue(is_link($target.'/link'));
        $this->assertSame('content', file_get_contents($target.'/link'));
    }

    /**
     * Checks the result of every method that is available.
     */
    private function checkContents(string $extension, string $contents, ?string $expected): void
    {
        $file = $this->createFile('data.'.$extension, $contents);
        foreach ($this->getDistills($extension) as $name => $distill) {
            $target = $this->getTemporaryPath().'/'.$name;
            try {
                $this->assertTrue($distill->extract($file, $target), $name);
                $this->assertNotNull($expected, $name.' should reject it');
                $this->assertSame($expected, file_get_contents($target.'/data'), $name);
            } catch (FileCorruptedException) {
                $this->assertNull($expected, $name.' should not reject it');
                $this->assertFileDoesNotExist($target);
            }
        }
    }

    private static function damage(string $contents, int $position): string
    {
        $position += strlen($contents);
        $contents[$position] = $contents[$position] ^ "\x55";

        return $contents;
    }

    /**
     * Gets the order in which the methods are tried.
     * @param string[] $classes
     *
     * @return string[]
     */
    private function getOrder(array $classes, FormatInterface $format): array
    {
        $methods = array_map(fn(string $class): MethodInterface => new $class(), $classes);
        $extractor = new Extractor($methods, new SupportChecker($methods, [$format]));
        $getMethods = new \ReflectionMethod(Extractor::class, 'getMethodsByLevel');

        return array_map(get_class(...), $getMethods->invoke($extractor, $format));
    }
}
