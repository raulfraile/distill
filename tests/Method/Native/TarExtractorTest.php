<?php

namespace Distill\Tests\Method\Native;

use Distill\Exception\IO\Input\FileCorruptedException;
use Distill\Method;
use Distill\Format;
use Distill\Tests\Method\AbstractMethodTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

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

    #[DataProvider('unsafeMembersProvider')]
    public function testMembersOutsideTheTargetAreRejected(array $members)
    {
        $outside = $this->createFile('outside/file.txt', 'original');

        try {
            $this->extractMembers($members);
            $this->fail('The archive should not be valid');
        } catch (FileCorruptedException $e) {
            $this->assertSame(['.', '..', 'file.txt'], scandir(dirname($outside)));
            $this->assertStringEqualsFile($outside, 'original');
        }
    }

    public static function unsafeMembersProvider(): array
    {
        return [
            'file' => [[['../outside/file.txt', '0', '', 'evil']]],
            'nested file' => [[['a/../../outside/new.txt', '0', '', 'evil']]],
            'directory' => [[['../outside/new', '5', '', '']]],
            'symbolic link' => [[['../outside/new', '2', 'file.txt', '']]],
            'hard link location' => [[['a', '0', '', 'evil'], ['../outside/new', '1', 'a', '']]],
            'hard link origin' => [[['a', '1', '../outside/file.txt', '']]],
            'file through a link' => [[['a', '2', '../outside', ''], ['a/file.txt', '0', '', 'evil']]],
            'hard link through a link' => [[['a', '2', '../outside', ''], ['b', '1', 'a/file.txt', '']]],
        ];
    }

    public function testFilesReplaceLinks()
    {
        $outside = $this->createFile('outside.txt', 'original');

        $target = $this->extractMembers([['a', '2', '../outside.txt', ''], ['a', '0', '', 'new']]);

        $this->assertStringEqualsFile($outside, 'original');
        $this->assertStringEqualsFile($target.'/a', 'new');
        $this->assertFalse(is_link($target.'/a'));
    }

    public function testLinksInsideTheTarget()
    {
        $target = $this->extractMembers([
            ['./dir/', '5', '', ''],
            ['./dir/file.txt', '0', '', 'content'],
            ['./symbolic', '2', 'dir/file.txt', ''],
            ['./hard', '1', './dir/file.txt', ''],
        ]);

        $this->assertSame('dir/file.txt', readlink($target.'/symbolic'));
        $this->assertStringEqualsFile($target.'/symbolic', 'content');
        $this->assertStringEqualsFile($target.'/hard', 'content');
    }

    /**
     * Extracts a tar file with the given members.
     * @param array $members List of name, type, link and contents.
     *
     * @return string Target path.
     */
    private function extractMembers(array $members): string
    {
        $tar = '';
        foreach ($members as [$name, $type, $link, $contents]) {
            $format = 'a100a8a8a8a12a12A8a1a100a255';
            $values = [$name, '0000644', '0000000', '0000000', sprintf('%011o', strlen($contents)), '00000000000'];
            $checksum = array_sum(unpack('C*', pack($format, ...$values, ...['', $type, $link, ''])));
            $tar .= pack($format, ...$values, ...[sprintf("%06o\0", $checksum), $type, $link, '']);
            $tar .= str_pad($contents, (int) ceil(strlen($contents) / 512) * 512, "\0");
        }

        $file = $this->createFile('data.tar', $tar.str_repeat("\0", 1024));
        $target = $this->getTemporaryPath().'/target';
        $this->assertTrue($this->method->extract($file, $target, new Format\Simple\Tar()));

        return $target;
    }
}
