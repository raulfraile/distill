<?php

declare(strict_types=1);

namespace Distill\Tests;

use Distill\Distill;
use Distill\Exception;
use Distill\Format;
use Distill\Format\FormatInterface;
use Distill\Method\Command\Bsdtar;
use Distill\Method\Command\Cabextract;
use Distill\Method\Command\Gnome\Gcab;
use Distill\Method\Command\GnuTar;
use Distill\Method\Command\Unshar;
use Distill\Method\Command\X7Zip;
use Distill\Method\Extension\Pear\ArchiveTar;
use Distill\Method\Extension\PharData;
use Distill\Method\Native\GzipExtractor;
use Distill\Method\Native\TarExtractor;
use PHPUnit\Framework\Attributes\DataProvider;

class DistillTest extends TestCase
{
    /**
     * @var Distill
     */
    protected $distill;

    public function setUp(): void
    {
        $this->distill = new Distill();
        parent::setUp();
    }

    public function testCorruptedInputFileThrowsException()
    {
        $this->expectException('Distill\\Exception\\IO\\Input\\FileCorruptedException');

        try {
            $this->distill->extract($this->filesPath.'file_fake.zip', $this->getTemporaryPath());
        } catch (Exception\IO\Input\FileCorruptedException $e) {
            $this->assertEquals($this->filesPath.'file_fake.zip', $e->getFilename());
            $this->assertEquals(Exception\IO\Input\FileCorruptedException::SEVERITY_HIGH, $e->getSeverity());
            throw $e;
        }
    }

    public function testNotFoundInputFileThrowsException()
    {
        $this->expectException('Distill\\Exception\\IO\\Input\\FileNotFoundException');

        $notFoundFile = sys_get_temp_dir().'/'.uniqid();

        try {
            $this->distill->extract($notFoundFile, $this->getTemporaryPath());
        } catch (Exception\IO\Input\FileNotFoundException $e) {
            $this->assertEquals($notFoundFile, $e->getFilename());
            throw $e;
        }
    }

    public function testInputFileNotReadableThrowsException()
    {
        $this->skipOnWindows('there are not Unix permissions');

        $this->expectException('Distill\\Exception\\IO\\Input\\FileNotReadableException');

        $notReadableFile = sys_get_temp_dir().'/'.uniqid();
        file_put_contents($notReadableFile, 'test');
        chmod($notReadableFile, 0o000);

        try {
            $this->distill->extract($notReadableFile, $this->getTemporaryPath());
        } catch (Exception\IO\Input\FileNotReadableException $e) {
            $this->assertEquals($notReadableFile, $e->getFilename());
            throw $e;
        }
    }

    public function testEmptyInputFileThrowsException()
    {
        $this->expectException('Distill\\Exception\\IO\\Input\\FileEmptyException');

        $emptyFile = sys_get_temp_dir().'/'.uniqid();
        file_put_contents($emptyFile, '');

        try {
            $this->distill->extract($emptyFile, $this->getTemporaryPath());
        } catch (Exception\IO\Input\FileEmptyException $e) {
            $this->assertEquals($emptyFile, $e->getFilename());
            throw $e;
        }
    }

    public function testUnknownInputFormatThrowsException()
    {
        $this->expectException('Distill\\Exception\\IO\\Input\\FileUnknownFormatException');

        $unknownFormatFile = sys_get_temp_dir().'/'.uniqid().'.xxx';
        file_put_contents($unknownFormatFile, 'test');

        try {
            $this->distill->extract($unknownFormatFile, $this->getTemporaryPath());
        } catch (Exception\IO\Input\FileUnknownFormatException $e) {
            $this->assertEquals($unknownFormatFile, $e->getFilename());
            throw $e;
        }
    }

    public function testOutputDirectoryNotWritableThrowsException()
    {
        $this->skipOnWindows('there are not Unix permissions');

        $this->expectException('Distill\\Exception\\IO\\Output\\TargetDirectoryNotWritableException');

        $target = sys_get_temp_dir().'/'.uniqid();
        mkdir($target, 0o000);

        try {
            $this->distill->extract($this->filesPath.'file_ok.zip', $target);
        } catch (Exception\IO\Output\TargetDirectoryNotWritableException $e) {
            $this->assertEquals($target, $e->getTarget());
            throw $e;
        }
    }

    public function testCanExtractBz2Files()
    {
        $format = new Format\Simple\Bz2();

        if (false === $this->distill->isFormatSupported($format)) {
            $this->markTestSkipped('bzip2 files are not supported');
        }

        $target = $this->getTemporaryPath();
        $this->clearTemporaryPath();

        $response = $this->distill->extract($this->filesPath.'file_ok.bz2', $target, $format);

        $this->assertTrue($response);
        $this->assertUncompressed($target, 'file_ok.bz2', true);
        $this->clearTemporaryPath();
    }

    public function testCanExtractCabFiles()
    {
        $format = new Format\Simple\Cab();

        if (false === $this->distill->isFormatSupported($format)) {
            $this->markTestSkipped('cab files are not supported');
        }

        $target = $this->getTemporaryPath();
        $this->clearTemporaryPath();

        $response = $this->distill->extract($this->filesPath.'file_ok.cab', $target, $format);

        $this->assertTrue($response);
        $this->assertUncompressed($target, 'file_ok.cab');
        $this->clearTemporaryPath();
    }

    public function testCanExtractGzFiles()
    {
        $format = new Format\Simple\Gz();

        if (false === $this->distill->isFormatSupported($format)) {
            $this->markTestSkipped('gzip files are not supported');
        }

        $target = $this->getTemporaryPath();
        $this->clearTemporaryPath();

        $response = $this->distill->extract($this->filesPath.'file_ok.gz', $target, $format);

        $this->assertTrue($response);
        $this->assertUncompressed($target, 'file_ok.gz', true);
        $this->clearTemporaryPath();
    }

    public function testCanExtractPharFiles()
    {
        $format = new Format\Simple\Phar();

        if (false === $this->distill->isFormatSupported($format)) {
            $this->markTestSkipped('phar files are not supported');
        }

        $target = $this->getTemporaryPath();
        $this->clearTemporaryPath();

        $response = $this->distill->extract($this->filesPath.'file_ok.phar', $target, $format);

        $this->assertTrue($response);
        $this->assertUncompressed($target, 'file_ok.phar');
        $this->clearTemporaryPath();
    }

    public function testCanExtractRarFiles()
    {
        $format = new Format\Simple\Rar();

        if (false === $this->distill->isFormatSupported($format)) {
            $this->markTestSkipped('rar files are not supported');
        }

        $target = $this->getTemporaryPath();
        $this->clearTemporaryPath();

        $response = $this->distill->extract($this->filesPath.'file_ok.rar', $target, $format);

        $this->assertTrue($response);
        $this->assertUncompressed($target, 'file_ok.rar');
        $this->clearTemporaryPath();
    }

    public function testCanExtractTarFiles()
    {
        $format = new Format\Simple\Tar();

        if (false === $this->distill->isFormatSupported($format)) {
            $this->markTestSkipped('tar files are not supported');
        }

        $target = $this->getTemporaryPath();
        $this->clearTemporaryPath();

        $response = $this->distill->extract($this->filesPath.'file_ok.tar', $target, $format);

        $this->assertTrue($response);
        $this->assertUncompressed($target, 'file_ok.tar');
        $this->clearTemporaryPath();
    }

    public function testCanExtractTarBz2Files()
    {
        $format = new Format\Composed\TarBz2();

        if (false === $this->distill->isFormatSupported($format)) {
            $this->markTestSkipped('tar.bz2 files are not supported');
        }

        $target = $this->getTemporaryPath();
        $this->clearTemporaryPath();

        $response = $this->distill->extract($this->filesPath.'file_ok.tar.bz2', $target, $format);

        $this->assertTrue($response);
        $this->assertUncompressed($target, 'file_ok.tar.bz2');
        $this->clearTemporaryPath();
    }

    public function testCanExtractTarGzFiles()
    {
        $format = new Format\Composed\TarGz();

        if (false === $this->distill->isFormatSupported($format)) {
            $this->markTestSkipped('tar.gz files are not supported');
        }

        $target = $this->getTemporaryPath();
        $this->clearTemporaryPath();

        $response = $this->distill->extract($this->filesPath.'file_ok.tar.gz', $target, $format);

        $this->assertTrue($response);
        $this->assertUncompressed($target, 'file_ok.tar.gz');
        $this->clearTemporaryPath();
    }

    public function testCanExtractTarXzFiles()
    {
        $format = new Format\Composed\TarXz();

        if (false === $this->distill->isFormatSupported($format)) {
            $this->markTestSkipped('tar.xz files are not supported');
        }

        $target = $this->getTemporaryPath();
        $this->clearTemporaryPath();

        $response = $this->distill->extract($this->filesPath.'file_ok.tar.xz', $target, $format);

        $this->assertTrue($response);
        $this->assertUncompressed($target, 'file_ok.tar.xz');
        $this->clearTemporaryPath();
    }

    public function testCanExtract7zFiles()
    {
        $format = new Format\Simple\X7z();

        if (false === $this->distill->isFormatSupported($format)) {
            $this->markTestSkipped('7z files are not supported');
        }

        $target = $this->getTemporaryPath();
        $this->clearTemporaryPath();

        $response = $this->distill->extract($this->filesPath.'file_ok.7z', $target, $format);

        $this->assertTrue($response);
        $this->assertUncompressed($target, 'file_ok.7z');
        $this->clearTemporaryPath();
    }

    public function testCanExtractXzFiles()
    {
        $format = new Format\Simple\Xz();

        if (false === $this->distill->isFormatSupported($format)) {
            $this->markTestSkipped('xz files are not supported');
        }

        $target = $this->getTemporaryPath();
        $this->clearTemporaryPath();

        $response = $this->distill->extract($this->filesPath.'file_ok.xz', $target, $format);

        $this->assertTrue($response);
        $this->assertUncompressed($target, 'file_ok.xz', true);
        $this->clearTemporaryPath();
    }

    public function testCanExtractZipFiles()
    {
        $format = new Format\Simple\Zip();

        if (false === $this->distill->isFormatSupported($format)) {
            $this->markTestSkipped('zip files are not supported');
        }

        $target = $this->getTemporaryPath();
        $this->clearTemporaryPath();

        $response = $this->distill->extract($this->filesPath.'file_ok.zip', $target, $format);

        $this->assertTrue($response);
        $this->assertUncompressed($target, 'file_ok.zip');
        $this->clearTemporaryPath();
    }

    public function testCanExtractChainedFiles()
    {
        $format1 = new Format\Simple\Zip();
        $format2 = new Format\Simple\Xz();

        if (false === $this->distill->isFormatSupported($format1)) {
            $this->markTestSkipped('zip files are not supported');
        }

        if (false === $this->distill->isFormatSupported($format2)) {
            $this->markTestSkipped('xz files are not supported');
        }

        $target = $this->getTemporaryPath();
        $this->clearTemporaryPath();

        $response = $this->distill->extract($this->filesPath.'file_ok.zip.xz', $target);

        $this->assertTrue($response);
        $this->assertUncompressed($target, 'file_ok.zip.xz');
        $this->clearTemporaryPath();
    }

    public function testCanExtractGuessedFiles()
    {
        $target = $this->getTemporaryPath();
        $this->clearTemporaryPath();

        $response = $this->distill->extract($this->filesPath.'file_ok.zip', $target);

        $this->assertTrue($response);
        $this->assertUncompressed($target, 'file_ok.zip');
        $this->clearTemporaryPath();
    }

    public function testCanExtractWithoutRootDirectorySingleDirectoryZipFiles()
    {
        $target = $this->getTemporaryPath();
        $this->clearTemporaryPath();

        $response = $this->distill->extractWithoutRootDirectory($this->filesPath.'file_ok_dir.zip', $target, new Format\Simple\Zip());

        $this->assertTrue($response);
        $this->assertUncompressed($target, 'file_ok_dir.zip', false, '/uncompressed');
        $this->clearTemporaryPath();
    }

    public function testCanExtractWithoutRootDirectorySingleDirectoryTarGzFiles()
    {
        $target = $this->getTemporaryPath();
        $this->clearTemporaryPath();

        $response = $this->distill->extractWithoutRootDirectory($this->filesPath.'file_ok_dir.tar.gz', $target, new Format\Composed\TarGz());

        $this->assertTrue($response);
        $this->assertUncompressed($target, 'file_ok_dir.tar.gz', false, '/uncompressed');
        $this->clearTemporaryPath();
    }

    public function testCannotExtractWithoutRootDirectoryNoDirectoryZipFiles()
    {
        $this->expectException('Distill\\Exception\\IO\\Output\\NotSingleDirectoryException');

        $target = $this->getTemporaryPath();
        $this->clearTemporaryPath();

        try {
            $this->distill->extractWithoutRootDirectory($this->filesPath.'file_ok.zip', $target, new Format\Simple\Zip());
        } catch (Exception\IO\Output\NotSingleDirectoryException $e) {
            $this->assertEquals($this->filesPath.'file_ok.zip', $e->getFilename());
            throw $e;
        }
    }

    public function testCanExtractWithoutRootDirectoryInCurrentDirectory()
    {
        $target = $this->getTemporaryPath();
        $this->clearTemporaryPath();
        mkdir($target);
        $workingDirectory = getcwd();
        chdir($target);

        $response = $this->distill->extractWithoutRootDirectory($this->filesPath.'file_ok_dir.zip', '.', new Format\Simple\Zip());

        $this->assertTrue($response);
        $this->assertUncompressed($target, 'file_ok_dir.zip', false, '/uncompressed');
        // Windows does not remove the working directory
        chdir($workingDirectory);
        $this->clearTemporaryPath();
    }

    public function testFormatIsNotSupportedAfterDisablingFormat()
    {
        $this->expectException('Distill\\Exception\\IO\\Input\\FileFormatNotSupportedException');

        $target = $this->getTemporaryPath();
        $this->clearTemporaryPath();

        try {
            $this->distill
                ->disableFormat(Format\Simple\Zip::getName())
                ->extract($this->filesPath.'file_ok.zip', $target, new Format\Simple\Zip());
        } catch (Exception\IO\Input\FileFormatNotSupportedException $e) {
            $this->assertEquals($this->filesPath.'file_ok.zip', $e->getFilename());
            $this->assertInstanceOf('Distill\\Format\\Simple\\Zip', $e->getFormat());
            throw $e;
        }
    }

    public function testFormatNotSupportedAfterDisablingAllMethods()
    {
        $this->expectException('Distill\\Exception\\IO\\Input\\FileFormatNotSupportedException');

        $target = $this->getTemporaryPath();
        $this->clearTemporaryPath();

        $this->distill->disableMethod(Cabextract::getName());
        $this->distill->disableMethod(Gcab::getName());
        $this->distill->disableMethod(X7Zip::getName());
        $this->distill->disableMethod(Bsdtar::getName());

        $result = $this->distill
            ->extract($this->filesPath.'file_ok.cab', $target, new Format\Simple\Cab());

        $this->clearTemporaryPath();
    }

    public function testTarGzFilesOnlyNeedPlainPhp()
    {
        foreach ($this->allMethods as $method) {
            if (!$method instanceof TarExtractor && !$method instanceof GzipExtractor) {
                $this->distill->disableMethod($method->getName());
            }
        }

        $target = $this->getTemporaryPath();
        $this->assertTrue($this->distill->extract($this->filesPath.'file_ok.tar.gz', $target));
        $this->assertUncompressed($target, 'file_ok.tar.gz');
        $this->assertNotEmpty($this->distill->listEntries($this->filesPath.'file_ok.tar.gz'));
    }

    public function testContainerIsOnlyRebuiltAfterDisablingSomething()
    {
        $container = new \ReflectionProperty(Distill::class, 'container');

        $this->distill->getSupportChecker();
        $first = $container->getValue($this->distill);
        $this->distill->getSupportChecker();
        $this->assertSame($first, $container->getValue($this->distill));

        $this->distill->disableFormat(Format\Simple\Zip::getName());
        $this->assertFalse($this->distill->isFormatSupported(new Format\Simple\Zip()));
        $this->assertNotSame($first, $container->getValue($this->distill));
    }

    public function testSharFilesAreNotExtractedByDefault()
    {
        $this->assertFalse($this->distill->isFormatSupported(new Format\Simple\Shar()));

        $this->expectException(Exception\IO\Input\FileFormatNotSupportedException::class);
        $this->distill->extract($this->filesPath.'file_ok.shar', $this->getTemporaryPath());
    }

    public function testSharFilesAreExtractedWhenTheMethodIsEnabled()
    {
        $this->distill->enableMethod(Unshar::getName());

        if (false === $this->distill->isFormatSupported(new Format\Simple\Shar())) {
            $this->markTestSkipped('shar files are not supported');
        }

        $this->assertTrue($this->distill->extract($this->filesPath.'file_ok.shar', $this->getTemporaryPath()));
        $this->assertUncompressed($this->getTemporaryPath(), 'file_ok.shar');
    }

    #[DataProvider('newFormatsProvider')]
    public function testCanExtractFormatsGuessedByExtension(string $extension, FormatInterface $format, bool $isSingleFile)
    {
        if (!$this->distill->isFormatSupported($format)) {
            $this->markTestSkipped($extension.' files are not supported');
        }

        $this->assertTrue($this->distill->extract($this->filesPath.'file_ok.'.$extension, $this->getTemporaryPath()));
        $this->assertUncompressed($this->getTemporaryPath(), 'file_ok.'.$extension, $isSingleFile);
    }

    public static function newFormatsProvider(): array
    {
        return [
            'zst' => ['zst', new Format\Simple\Zst(), true],
            'lz' => ['lz', new Format\Simple\Lz(), true],
            'lzma' => ['lzma', new Format\Simple\Lzma(), true],
            'z' => ['z', new Format\Simple\Z(), true],
            'tar.zst' => ['tar.zst', new Format\Composed\TarZst(), false],
            'tar.lz' => ['tar.lz', new Format\Composed\TarLz(), false],
            'tar.lzma' => ['tar.lzma', new Format\Composed\TarLzma(), false],
            'tar.z' => ['tar.z', new Format\Composed\TarZ(), false],
            'squashfs' => ['squashfs', new Format\Simple\Squashfs(), false],
            'img' => ['img', new Format\Simple\Img(), false],
            'vhd' => ['vhd', new Format\Simple\Vhd(), false],
            'vmdk' => ['vmdk', new Format\Simple\Vmdk(), false],
            'qcow2' => ['qcow2', new Format\Simple\Qcow2(), false],
        ];
    }

    public function testCanExtractZipFilesWithOtherExtensions()
    {
        $this->filesystem->mkdir($this->getTemporaryPath());

        foreach (['docx', 'apk', 'whl'] as $extension) {
            $file = $this->getTemporaryPath().'/file.'.$extension;
            copy($this->filesPath.'file_ok.zip', $file);

            $this->assertTrue($this->distill->extract($file, $this->getTemporaryPath().'/'.$extension));
            $this->assertUncompressed($this->getTemporaryPath().'/'.$extension, 'file_ok.zip');
        }
    }

    public function testCanExtractXarFiles()
    {
        if (!$this->distill->isFormatSupported(new Format\Simple\Xar())) {
            $this->markTestSkipped('xar files are not supported');
        }

        $toc = '<?xml version="1.0" encoding="UTF-8"?><xar><toc><file id="1"><data><length>7</length><offset>0</offset>'
            .'<size>7</size><encoding style="application/octet-stream"/></data><type>file</type><name>a.txt</name></file></toc></xar>';
        $header = 'xar!'.pack('nnJJN', 28, 1, strlen(gzcompress($toc)), strlen($toc), 0);
        $file = $this->createFile('data.pkg', $header.gzcompress($toc).'content');

        $this->assertTrue($this->distill->extract($file, $this->getTemporaryPath().'/target'));
        $this->assertStringEqualsFile($this->getTemporaryPath().'/target/a.txt', 'content');
    }

    public function testCanExtractSelfExtracting7zFiles()
    {
        $directories = ['/usr/lib/7zip', '/usr/lib/p7zip', getenv('ProgramFiles').'\\7-Zip'];
        $modules = array_filter(array_map(fn(string $directory): string => $directory.'/7zCon.sfx', $directories), 'is_file');
        if ([] === $modules || !$this->distill->isFormatSupported(new Format\Simple\Exe())) {
            $this->markTestSkipped('The 7zip module for self-extracting files is not installed');
        }

        $file = $this->createFile('data.exe', file_get_contents(reset($modules)).file_get_contents($this->filesPath.'file_ok.7z'));

        $this->assertTrue($this->distill->extract($file, $this->getTemporaryPath().'/target'));
        $this->assertUncompressed($this->getTemporaryPath().'/target', 'file_ok.7z');
    }

    public function testCanExtractSelfExtractingFiles()
    {
        if (!$this->distill->isFormatSupported(new Format\Simple\Exe())) {
            $this->markTestSkipped('exe files are not supported');
        }

        // a zip file after a program
        $file = $this->createFile('data.exe', str_pad('MZ', 600, "\0").file_get_contents($this->filesPath.'file_ok.zip'));

        $this->assertTrue($this->distill->extract($file, $this->getTemporaryPath().'/target'));
        $this->assertUncompressed($this->getTemporaryPath().'/target', 'file_ok.zip');
    }

    #[DataProvider('composedFormatsProvider')]
    public function testComposedFormatsAreExtractedInPartsWhenThereIsNoMethodForThem(string $extension, FormatInterface $format)
    {
        foreach ([GnuTar::getName(), PharData::getName(), ArchiveTar::getName()] as $method) {
            $this->distill->disableMethod($method);
        }

        if (!$this->distill->isFormatSupported($format)) {
            $this->markTestSkipped($extension.' files are not supported');
        }

        $this->assertTrue($this->distill->extract($this->filesPath.'file_ok.'.$extension, $this->getTemporaryPath()));
        // it also checks that there are not any temporary files
        $this->assertUncompressed($this->getTemporaryPath(), 'file_ok.'.$extension);
        $this->assertSame([], glob($this->getTemporaryPath().'/.distill-*'));
    }

    public static function composedFormatsProvider(): array
    {
        return [
            'tar.gz' => ['tar.gz', new Format\Composed\TarGz()],
            'tar.bz2' => ['tar.bz2', new Format\Composed\TarBz2()],
            'tar.xz' => ['tar.xz', new Format\Composed\TarXz()],
            'tar.zst' => ['tar.zst', new Format\Composed\TarZst()],
            'tar.lz' => ['tar.lz', new Format\Composed\TarLz()],
            'tar.lzma' => ['tar.lzma', new Format\Composed\TarLzma()],
            'tar.z' => ['tar.z', new Format\Composed\TarZ()],
        ];
    }

    public function testCorruptedPartsAreReportedWithTheOriginalFile()
    {
        $file = $this->createFile('data.zip.gz', gzencode('this is not a zip file'));

        try {
            $this->distill->extract($file, $this->getTemporaryPath().'/target');
            $this->fail('The file should not be valid');
        } catch (Exception\IO\Input\FileCorruptedException $e) {
            $this->assertSame($file, $e->getFilename());
            $this->assertSame([], glob($this->getTemporaryPath().'/target/.distill-*'));
        }
    }

    public function testRelativePaths()
    {
        if (!$this->distill->isFormatSupported(new Format\Simple\Ar())) {
            $this->markTestSkipped('ar files are not supported');
        }

        $this->createFile('data.ar', file_get_contents($this->filesPath.'file_ok.ar'));
        $workingDirectory = getcwd();
        chdir($this->getTemporaryPath());

        try {
            $this->assertTrue($this->distill->extract('data.ar', 'target'));
        } finally {
            chdir($workingDirectory);
        }

        $this->assertUncompressed($this->getTemporaryPath().'/target', 'file_ok.ar');
    }

    #[DataProvider('detectedFilesProvider')]
    public function testFormatIsDetectedFromTheContents(string $extension, string $name, FormatInterface $format, bool $isSingleFile = false)
    {
        if (!$this->distill->isFormatSupported($format)) {
            $this->markTestSkipped($extension.' files are not supported');
        }

        $file = $this->createFile($name, file_get_contents($this->filesPath.'file_ok.'.$extension));
        $target = $this->getTemporaryPath().'/target';

        $this->assertTrue($this->distill->extract($file, $target));
        $this->assertUncompressed($target, 'file_ok.'.$extension, $isSingleFile);
        $this->assertSame([], glob($target.'/.distill-*'));
        $this->assertFileExists($file);
    }

    public static function detectedFilesProvider(): array
    {
        return [
            'zip without extension' => ['zip', 'upload', new Format\Simple\Zip()],
            'zip with unknown extension' => ['zip', 'data.bak', new Format\Simple\Zip()],
            'zip as rar' => ['zip', 'data.rar', new Format\Simple\Zip()],
            '7z as zip' => ['7z', 'data.zip', new Format\Simple\X7z()],
            'tar without extension' => ['tar', 'upload', new Format\Simple\Tar()],
            'tar as tar.gz' => ['tar', 'data.tar.gz', new Format\Simple\Tar()],
            'tar.gz without extension' => ['tar.gz', 'upload', new Format\Simple\Gz()],
            'tar.bz2 as zip' => ['tar.bz2', 'data.zip', new Format\Simple\Bz2()],
            'tar.xz without extension' => ['tar.xz', 'upload', new Format\Simple\Xz()],
            'tar.zst as pkg' => ['tar.zst', 'data.pkg', new Format\Simple\Zst()],
            'xz without extension' => ['xz', 'upload', new Format\Simple\Xz(), true],
            'zst with spaces' => ['zst', 'my upload', new Format\Simple\Zst(), true],
        ];
    }

    public function testDetectedCompressedFilesKeepTheirName()
    {
        if (!$this->distill->isFormatSupported(new Format\Simple\Xz())) {
            $this->markTestSkipped('xz files are not supported');
        }

        $file = $this->createFile('notes.txt', file_get_contents($this->filesPath.'file_ok.xz'));
        $this->distill->extract($file, $this->getTemporaryPath().'/target');

        $this->assertSame(['.', '..', 'notes.txt'], scandir($this->getTemporaryPath().'/target'));
    }

    public function testDetectedFilesCanBeExtractedByExtensions()
    {
        foreach ([GnuTar::getName(), TarExtractor::getName(), ArchiveTar::getName(), X7Zip::getName()] as $method) {
            $this->distill->disableMethod($method);
        }

        $file = $this->createFile('upload', file_get_contents($this->filesPath.'file_ok.tar'));

        $this->assertTrue($this->distill->extract($file, $this->getTemporaryPath().'/target'));
        $this->assertUncompressed($this->getTemporaryPath().'/target', 'file_ok.tar');
    }

    public function testDisabledFormatsAreNotExtractedWithAnotherExtension()
    {
        $this->distill->disableFormat(Format\Simple\Zip::getName());
        $file = $this->createFile('data.rar', file_get_contents($this->filesPath.'file_ok.zip'));

        $this->expectException(Exception\IO\Input\FileFormatNotSupportedException::class);
        $this->distill->extract($file, $this->getTemporaryPath().'/target');
    }

    public function testCorruptedDetectedFilesAreReportedWithTheOriginalName()
    {
        $file = $this->createFile('upload', substr(file_get_contents($this->filesPath.'file_ok.tar.gz'), 0, 100));

        try {
            $this->distill->extract($file, $this->getTemporaryPath().'/target');
            $this->fail('The file should not be valid');
        } catch (Exception\IO\Input\FileCorruptedException $e) {
            $this->assertSame($file, $e->getFilename());
        }
    }
}
