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

namespace Distill\Format\Composed;

use Distill\Format\AbstractComposedFormat;
use Distill\Format\Simple\Lz;
use Distill\Format\Simple\Tar;

class TarLz extends AbstractComposedFormat
{
    /**
     * Constructor.
     */
    public function __construct()
    {
        $this->formats = [
            new Lz(),
            new Tar(),
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function getCanonicalExtension(): string
    {
        return 'tar.lz';
    }

    /**
     * {@inheritdoc}
     */
    public function getExtensions(): array
    {
        return ['tar.lz'];
    }

    /**
     * {@inheritdoc}
     */
    public static function getClass(): string
    {
        return self::class;
    }
}
