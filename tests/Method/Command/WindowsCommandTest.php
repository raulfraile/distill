<?php

declare(strict_types=1);

namespace Distill\Tests\Method\Command;

use Distill\Method\Command\Bsdtar;
use Distill\Method\Command\X7Zip;
use Distill\Tests\TestCase;

class WindowsCommandTest extends TestCase
{
    private const VARIABLES = ['ProgramW6432', 'ProgramFiles', 'ProgramFiles(x86)', 'PATH', 'SystemRoot'];

    private array $environment = [];

    public function setUp(): void
    {
        parent::setUp();

        foreach (self::VARIABLES as $name) {
            $this->environment[$name] = getenv($name);
            putenv($name.'=');
        }
    }

    public function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv(false === $value ? $name : $name.'='.$value);
        }

        parent::tearDown();
    }

    public function testCommandsAreFoundInTheProgramsDirectoryAndThePath()
    {
        $this->skipOnOtherSystems();
        $programs = $this->getTemporaryPath().'\Programs';
        $path = $this->getTemporaryPath().'\path';

        $this->assertNull($this->find('7z'));

        putenv('PATH=C:\missing;;.;relative;"'.$path.'"');
        $this->createFile('path\7z.exe', '');
        $this->assertSame($path.'\7z.exe', $this->find('7z'));

        putenv('ProgramFiles='.$programs);
        $this->createFile('Programs\7-Zip\7z.exe', '');
        $this->assertSame($programs.'\7-Zip\7z.exe', $this->find('7z'));

        $this->createFile('Programs\WinRAR\UnRAR.exe', '');
        $this->assertSame($programs.'\WinRAR\unrar.exe', $this->find('unrar'));
    }

    public function testCommandsAreNotFoundInTheCurrentDirectory()
    {
        $this->skipOnOtherSystems();
        $workingDirectory = getcwd();
        chdir(dirname($this->createFile('7z.exe', '')));
        putenv('PATH=.;;relative');

        try {
            $this->assertNull($this->find('7z'));
        } finally {
            chdir($workingDirectory);
        }
    }

    public function testOtherCommandsAreNotUsed()
    {
        // for example, the tar command of Windows is not GNU tar
        $this->assertNull($this->find('tar'));
    }

    public function testBsdtarIsTheCommandOfTheSystem()
    {
        $this->skipOnOtherSystems();
        $this->createFile('path\tar.exe', '');
        putenv('PATH='.$this->getTemporaryPath().'\path');
        $this->assertNull($this->find('bsdtar'));

        putenv('SystemRoot='.$this->getTemporaryPath());
        $this->createFile('System32\tar.exe', '');
        $this->assertSame($this->getTemporaryPath().'\System32\tar.exe', $this->find('bsdtar'));
    }

    public function testTheInstalledCommandsAreFound()
    {
        $this->skipOnOtherSystems();
        foreach ($this->environment as $name => $value) {
            putenv($name.'='.$value);
        }

        if ('1' !== getenv('DISTILL_TEST_COMMANDS')) {
            $this->markTestSkipped('The commands may not be installed');
        }
        $this->assertNotNull($this->find('7z'));
        $this->assertNotNull($this->find('unrar'));
        $this->assertTrue((new Bsdtar())->isSupported());
    }

    private function find(string $command): ?string
    {
        return (new \ReflectionMethod(X7Zip::class, 'findWindowsCommand'))->invoke(new X7Zip(), $command);
    }

    private function skipOnOtherSystems(): void
    {
        if ('\\' !== DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Only for Windows');
        }
    }
}
