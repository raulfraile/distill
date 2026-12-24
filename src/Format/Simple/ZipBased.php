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

namespace Distill\Format\Simple;

/**
 * Files which are zip archives with a different extension: packages and documents.
 *
 * @author Raul Fraile <raulfraile@gmail.com>
 */
class ZipBased extends Zip
{
    /**
     * {@inheritdoc}
     */
    public function getExtensions(): array
    {
        return ['apk', 'war', 'ear', 'whl', 'xpi', 'docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp'];
    }

    /**
     * {@inheritdoc}
     */
    public static function getClass(): string
    {
        return self::class;
    }
}
