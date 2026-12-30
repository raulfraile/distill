<?php

declare(strict_types=1);

namespace Distill\Tests\Method\Native;

use Distill\Exception\IO\Input\FileCorruptedException;
use Distill\Format;
use Distill\Method;
use Distill\Tests\Method\AbstractMethodTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class TarExtractorTest extends AbstractMethodTestCase
{
    protected $validResources = [
        'file_ok', 'file_ok_no_dirs', 'file_ok_empty_file', 'file_ok_links',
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
        if (in_array('2', array_column($members, 1), true)) {
            $this->skipOnWindows('PHP cannot create links to missing or relative files');
        }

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
        $this->skipOnWindows('PHP cannot create links to missing or relative files');

        $outside = $this->createFile('outside.txt', 'original');

        $target = $this->extractMembers([['a', '2', '../outside.txt', ''], ['a', '0', '', 'new']]);

        $this->assertStringEqualsFile($outside, 'original');
        $this->assertStringEqualsFile($target.'/a', 'new');
        $this->assertFalse(is_link($target.'/a'));
    }

    public function testLinksInsideTheTarget()
    {
        $this->skipOnWindows('PHP cannot create links to missing or relative files');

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
            $values = [$name, '5' === $type ? '0000755' : '0000644', '0000000', '0000000', sprintf('%011o', strlen($contents)), '00000000000'];
            $checksum = array_sum(unpack('C*', pack($format, ...$values, ...['', $type, $link, ''])));
            $tar .= pack($format, ...$values, ...[sprintf("%06o\0", $checksum), $type, $link, '']);
            $tar .= str_pad($contents, (int) ceil(strlen($contents) / 512) * 512, "\0");
        }

        $file = $this->createFile('data.tar', $tar.str_repeat("\0", 1024));
        $target = $this->getTemporaryPath().'/target';
        $this->assertTrue($this->method->extract($file, $target, new Format\Simple\Tar()));

        return $target;
    }

    #[DataProvider('tarFormatsProvider')]
    public function testLongNames(string $format)
    {
        exec('tar --version 2>&1', $version);
        if (!str_contains(implode('', $version), 'GNU tar')) {
            $this->markTestSkipped('GNU tar is not installed');
        }

        $directory = str_repeat('d', 90);
        $names = [
            'short.txt',
            ' spaces ',
            // fills the whole field, without a NUL character at the end
            str_repeat('n', 100),
            $directory.'/'.str_repeat('f', 60).'.txt',
        ];
        if ('ustar' !== $format) {
            $names[] = $directory.'/'.str_repeat('g', 200).'-ñ.txt';
        }

        foreach ($names as $name) {
            $this->createFile('source/'.$name, 'contents of '.$name);
        }

        $links = ['short-link' => 'short.txt'];
        if ('ustar' !== $format) {
            $links[str_repeat('l', 150)] = $names[3];
        }
        foreach ($links as $link => $origin) {
            symlink($origin, $this->getTemporaryPath().'/source/'.$link);
        }

        $file = $this->getTemporaryPath().'/data.tar';
        exec(sprintf('tar --format=%s -cf %s -C %s . 2>&1', $format, escapeshellarg($file), escapeshellarg($this->getTemporaryPath().'/source')), $output, $code);
        $this->assertSame(0, $code, implode("\n", $output));

        $target = $this->getTemporaryPath().'/target';
        $this->assertTrue($this->method->extract($file, $target, new Format\Simple\Tar()));

        foreach ($names as $name) {
            $this->assertStringEqualsFile($target.'/'.$name, 'contents of '.$name);
        }
        foreach ($links as $link => $origin) {
            $this->assertSame($origin, readlink($target.'/'.$link));
        }
        // there must not be anything else
        $this->assertSame(scandir($this->getTemporaryPath().'/source'), scandir($target));
        $this->assertSame(scandir($this->getTemporaryPath().'/source/'.$directory), scandir($target.'/'.$directory));
    }

    public static function tarFormatsProvider(): array
    {
        return ['ustar' => ['ustar'], 'gnu' => ['gnu'], 'pax' => ['pax']];
    }

    public function testMetadataOnlyAffectsTheNextMember()
    {
        $target = $this->extractMembers([
            ['global', 'g', '', "11 size=99\n8 size=\n"],
            ['pax', 'x', '', "18 path=long-name\n"],
            ['a', '0', '', 'first'],
            ['b', '0', '', 'second'],
            ['volume', 'V', '', ''],
        ]);

        $this->assertSame(['.', '..', 'b', 'long-name'], scandir($target));
        $this->assertStringEqualsFile($target.'/long-name', 'first');
    }

    #[DataProvider('invalidMembersProvider')]
    public function testInvalidMembersAreRejected(array $members)
    {
        $this->expectException(FileCorruptedException::class);

        $this->extractMembers($members);
    }

    public static function invalidMembersProvider(): array
    {
        return [
            'pax path outside the target' => [[['pax', 'x', '', "19 path=../../evil\n"], ['a', '0', '', 'evil']]],
            'long name outside the target' => [[['././@LongLink', 'L', '', "../../evil\0"], ['a', '0', '', 'evil']]],
            'pax record without length' => [[['pax', 'x', '', "path=a\n"], ['a', '0', '', '']]],
            'pax record with a wrong length' => [[['pax', 'x', '', "99 path=a\n"], ['a', '0', '', '']]],
            'pax record with zero length' => [[['pax', 'x', '', "0 path=a\n"], ['a', '0', '', '']]],
            'sparse file' => [[['a', 'S', '', 'content']]],
            'pax sparse file' => [[['pax', 'x', '', "22 GNU.sparse.major=1\n"], ['a', '0', '', 'content']]],
        ];
    }

    public function testTruncatedFileThrowsException()
    {
        $contents = file_get_contents($this->filesPath.'file_ok_no_dirs.tar');
        $file = $this->createFile('data.tar', substr($contents, 0, 512 + 5));

        $this->expectException(FileCorruptedException::class);
        $this->method->extract($file, $this->getTemporaryPath().'/target', new Format\Simple\Tar());
    }

    #[DataProvider('tarFormatsProvider')]
    public function testPermissionsAndDatesAreRestored(string $format)
    {
        exec('tar --version 2>&1', $version);
        if (!str_contains(implode('', $version), 'GNU tar')) {
            $this->markTestSkipped('GNU tar is not installed');
        }

        $source = $this->getTemporaryPath().'/source';
        $target = $this->getTemporaryPath().'/target';
        $attributes = [
            'dir/script.sh' => [0o755, 1000000000],
            'dir/private.txt' => [0o600, 1100000000],
            'dir/sub/read-only.txt' => [0o444, 1200000000],
            'dir/sub' => [0o555, 1300000000],
            'dir' => [0o750, 1400000000],
        ];
        foreach ($attributes as $name => [$mode, $date]) {
            if (!str_ends_with($name, 'dir') && !str_ends_with($name, 'sub')) {
                $this->createFile('source/'.$name, 'content');
            }
        }
        foreach ($attributes as $name => [$mode, $date]) {
            touch($source.'/'.$name, $date);
            chmod($source.'/'.$name, $mode);
        }

        $umask = umask(0o022);
        try {
            $file = $this->getTemporaryPath().'/data.tar';
            exec(sprintf('tar --format=%s -cf %s -C %s . 2>&1', $format, escapeshellarg($file), escapeshellarg($source)), $output, $code);
            $this->assertSame(0, $code, implode("\n", $output));

            $this->assertTrue($this->method->extract($file, $target, new Format\Simple\Tar()));

            clearstatcache();
            foreach ($attributes as $name => [$mode, $date]) {
                $this->assertSame(decoct($mode), decoct(fileperms($target.'/'.$name) & 0o7777), $name);
                $this->assertSame($date, filemtime($target.'/'.$name), $name);
            }
        } finally {
            umask($umask);
            // allow removing them
            @chmod($source.'/dir/sub', 0o755);
            @chmod($target.'/dir/sub', 0o755);
        }
    }

    public function testPermissionsAreLimitedByTheUmask()
    {
        $this->skipOnWindows('there are not Unix permissions');

        $umask = umask(0o077);
        try {
            $target = $this->extractMembers([['a', '0', '', 'content']]);
        } finally {
            umask($umask);
        }

        $this->assertSame('600', decoct(fileperms($target.'/a') & 0o7777));
    }

    public function testAttributesAreNotChangedThroughLinks()
    {
        $this->skipOnWindows('PHP cannot create links to missing or relative files');

        $outside = dirname($this->createFile('outside/file.txt', 'original'));
        chmod($outside, 0o700);
        touch($outside, 1000000000);

        $this->extractMembers([['a', '2', '../outside', ''], ['a', '5', '', '']]);

        clearstatcache();
        $this->assertSame('700', decoct(fileperms($outside) & 0o7777));
        $this->assertSame(1000000000, filemtime($outside));
    }

    public function testPaxDatesMayHaveDecimals()
    {
        $target = $this->extractMembers([['pax', 'x', '', "22 mtime=1000000000.7\n"], ['a', '0', '', 'content']]);

        $this->assertSame(1000000000, filemtime($target.'/a'));
    }
}
