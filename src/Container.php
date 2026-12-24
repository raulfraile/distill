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

namespace Distill;

use Distill\Extractor\Extractor;
use Distill\Format\FormatInterface;
use Distill\Method\MethodInterface;
use Distill\Strategy\MinimumSize;

/**
 * Creates the objects needed to extract files, using the methods available in the system.
 */
class Container
{
    /**
     * Enabled formats.
     * @var FormatInterface[]
     */
    protected array $formats;

    /**
     * Enabled methods supported by the system, fastest first.
     * @var MethodInterface[]
     */
    protected array $methods;

    /**
     * Support checker.
     * @var SupportCheckerInterface
     */
    protected SupportCheckerInterface $supportChecker;

    /**
     * Constructor.
     * @param string[] $disabledMethods Names of the disabled methods.
     * @param string[] $disabledFormats Names of the disabled formats.
     */
    public function __construct(
        array $disabledMethods = [],
        array $disabledFormats = []
    ) {
        $methodsClasses = [
            Method\Command\Ar::getClass(),
            Method\Command\Bzip2::getClass(),
            Method\Command\Cabextract::getClass(),
            Method\Command\Cpio::getClass(),
            Method\Command\GnuGzip::getClass(),
            Method\Command\GnuTar::getClass(),
            Method\Command\Lzip::getClass(),
            Method\Command\Unrar::getClass(),
            Method\Command\Unshar::getClass(),
            Method\Command\Unzip::getClass(),
            Method\Command\X7Zip::getClass(),
            Method\Command\Xz::getClass(),
            Method\Command\Zstd::getClass(),
            Method\Command\Gnome\Gcab::getClass(),
            // before bsdtar, which has the same level but does not support all the features
            Method\Extension\Rar::getClass(),
            Method\Command\Bsdtar::getClass(),
            Method\Extension\Pear\ArchiveTar::getClass(),
            Method\Extension\Bzip2::getClass(),
            Method\Extension\Phar::getClass(),
            Method\Extension\PharData::getClass(),
            Method\Extension\Zip::getClass(),
            Method\Extension\Zlib::getClass(),
            Method\Native\TarExtractor::getClass(),
            Method\Native\GzipExtractor::getClass(),
        ];

        $formatsClasses = [
            Format\Simple\Ar::getClass(),
            Format\Simple\Arj::getClass(),
            Format\Simple\Bz2::getClass(),
            Format\Simple\Cab::getClass(),
            Format\Simple\Chm::getClass(),
            Format\Simple\Cpio::getClass(),
            Format\Simple\Deb::getClass(),
            Format\Simple\Dmg::getClass(),
            Format\Simple\Epub::getClass(),
            Format\Simple\Exe::getClass(),
            Format\Simple\Gz::getClass(),
            Format\Simple\Hfs::getClass(),
            Format\Simple\Img::getClass(),
            Format\Simple\Iso::getClass(),
            Format\Simple\Jar::getClass(),
            Format\Simple\Lzh::getClass(),
            Format\Simple\Lz::getClass(),
            Format\Simple\Lzma::getClass(),
            Format\Simple\Msi::getClass(),
            Format\Simple\Phar::getClass(),
            Format\Simple\Qcow2::getClass(),
            Format\Simple\Rar::getClass(),
            Format\Simple\Rpm::getClass(),
            Format\Simple\Shar::getClass(),
            Format\Simple\Squashfs::getClass(),
            Format\Simple\Tar::getClass(),
            Format\Simple\Vhd::getClass(),
            Format\Simple\Vmdk::getClass(),
            Format\Simple\Wim::getClass(),
            Format\Simple\X7z::getClass(),
            Format\Simple\Xar::getClass(),
            Format\Simple\Xz::getClass(),
            Format\Simple\Z::getClass(),
            Format\Simple\Zip::getClass(),
            Format\Simple\ZipBased::getClass(),
            Format\Simple\Zst::getClass(),

            Format\Composed\TarBz2::getClass(),
            Format\Composed\TarGz::getClass(),
            Format\Composed\TarLz::getClass(),
            Format\Composed\TarLzma::getClass(),
            Format\Composed\TarXz::getClass(),
            Format\Composed\TarZ::getClass(),
            Format\Composed\TarZst::getClass(),

        ];

        $this->formats = [];
        foreach ($formatsClasses as $formatClass) {
            if (!in_array($formatClass::getName(), $disabledFormats, true)) {
                $this->formats[] = new $formatClass();
            }
        }

        $this->methods = [];
        foreach ($methodsClasses as $methodClass) {
            if (in_array($methodClass::getName(), $disabledMethods, true)) {
                continue;
            }

            $method = new $methodClass();
            if ($method->isSupported()) {
                $this->methods[] = $method;
            }
        }

        usort($this->methods, function (MethodInterface $method1, MethodInterface $method2) {
            return $method2->getUncompressionSpeedLevel() <=> $method1->getUncompressionSpeedLevel();
        });

        $this->supportChecker = new SupportChecker($this->methods, $this->formats);
    }

    /**
     * Gets the support checker.
     *
     * @return SupportCheckerInterface
     */
    public function getSupportChecker(): SupportCheckerInterface
    {
        return $this->supportChecker;
    }

    /**
     * Creates a format guesser.
     *
     * @return FormatGuesserInterface
     */
    public function createFormatGuesser(): FormatGuesserInterface
    {
        return new FormatGuesser($this->formats);
    }

    /**
     * Creates a chooser, without any files.
     *
     * @return Chooser
     */
    public function createChooser(): Chooser
    {
        return new Chooser($this->supportChecker, new MinimumSize(), $this->createFormatGuesser(), $this->methods);
    }

    /**
     * Creates an extractor.
     *
     * @return Extractor
     */
    public function createExtractor(): Extractor
    {
        return new Extractor($this->methods, $this->supportChecker);
    }
}
