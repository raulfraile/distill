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

/**
 * File, directory or link inside a compressed file.
 *
 * The values are the ones declared by the compressed file, so they may be false. Do not rely on them for security.
 */
final class Entry
{
    public const TYPE_FILE = 'file';
    public const TYPE_DIRECTORY = 'directory';
    public const TYPE_LINK = 'link';

    /**
     * Constructor.
     * @param string                  $name             Path inside the compressed file.
     * @param string                  $type             One of the TYPE_* constants.
     * @param int|null                $size             Size in bytes, NULL if unknown.
     * @param int|null                $compressedSize   Compressed size in bytes, NULL if unknown.
     * @param \DateTimeImmutable|null $modificationDate Modification date, NULL if unknown.
     * @param bool                    $isEncrypted      Whether a password is needed to extract it.
     */
    public function __construct(
        public readonly string $name,
        public readonly string $type = self::TYPE_FILE,
        public readonly ?int $size = null,
        public readonly ?int $compressedSize = null,
        public readonly ?\DateTimeImmutable $modificationDate = null,
        public readonly bool $isEncrypted = false
    ) {}
}
