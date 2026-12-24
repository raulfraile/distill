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

use Distill\Format\ComposedFormatInterface;
use Distill\Format\FormatInterface;

/**
 * Detects the format of a file from its contents.
 *
 * Shar and exe files are never detected, as they are programs.
 */
class SignatureDetector
{
    /**
     * Bytes to read from the beginning of the file, enough for all the signatures.
     */
    private const LENGTH = 32774;

    /**
     * Signatures of each format: offset and regular expression.
     */
    private const SIGNATURES = [
        Format\Simple\Zip::class => [0, 'PK(?:\x03\x04|\x05\x06|\x07\x08)'],
        Format\Simple\Gz::class => [0, '\x1f\x8b\x08'],
        Format\Simple\Bz2::class => [0, 'BZh[1-9](?:1AY&SY|\x17rE8P\x90)'],
        Format\Simple\Xz::class => [0, '\xfd7zXZ\x00'],
        Format\Simple\Zst::class => [0, '\x28\xb5\x2f\xfd'],
        Format\Simple\Lz::class => [0, 'LZIP\x01'],
        Format\Simple\Z::class => [0, '\x1f\x9d'],
        Format\Simple\X7z::class => [0, '7z\xbc\xaf\x27\x1c'],
        Format\Simple\Rar::class => [0, 'Rar!\x1a\x07'],
        // before ar, as deb files are ar files
        Format\Simple\Deb::class => [0, '!<arch>\ndebian-binary'],
        Format\Simple\Ar::class => [0, '!<arch>\n'],
        Format\Simple\Cab::class => [0, 'MSCF\x00\x00\x00\x00'],
        Format\Simple\Cpio::class => [0, '07070[127]'],
        Format\Simple\Rpm::class => [0, '\xed\xab\xee\xdb'],
        Format\Simple\Squashfs::class => [0, 'hsqs'],
        Format\Simple\Xar::class => [0, 'xar!\x00'],
        Format\Simple\Wim::class => [0, 'MSWIM\x00\x00\x00'],
        Format\Simple\Qcow2::class => [0, 'QFI\xfb'],
        Format\Simple\Vmdk::class => [0, 'KDMV'],
        Format\Simple\Chm::class => [0, 'ITSF\x03\x00\x00\x00'],
        Format\Simple\Lzh::class => [2, '-lh[0-7d]-'],
        Format\Simple\Tar::class => [257, 'ustar[\x00 ]'],
        Format\Simple\Iso::class => [32769, 'CD001'],
    ];

    /**
     * Detects the format of a file.
     * @param string $file File path.
     *
     * @return FormatInterface|null Format, NULL if it is not recognized.
     */
    public function detect(string $file): ?FormatInterface
    {
        $contents = @file_get_contents($file, false, null, 0, self::LENGTH);
        if (false === $contents) {
            return null;
        }

        foreach (self::SIGNATURES as $class => [$offset, $pattern]) {
            if (1 === preg_match('/\G'.$pattern.'/s', $contents, $matches, 0, min($offset, strlen($contents)))) {
                return new $class();
            }
        }

        return null;
    }

    /**
     * Checks whether the detected format contradicts the one that was expected. Formats without a signature
     * never do, as there is no way to know.
     * @param FormatInterface $expected Expected format.
     * @param FormatInterface $detected Detected format.
     *
     * @return bool
     */
    public function isContradiction(FormatInterface $expected, FormatInterface $detected): bool
    {
        if ($expected instanceof ComposedFormatInterface) {
            $expected = $expected->getComposedFormats()[0];
        }

        // some formats are special cases of others, such as jar and zip
        if ($expected instanceof $detected || $detected instanceof $expected) {
            return false;
        }

        foreach (array_keys(self::SIGNATURES) as $class) {
            if ($expected instanceof $class) {
                return true;
            }
        }

        return false;
    }
}
