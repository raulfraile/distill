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

namespace Distill\Exception\IO\Input;

use Distill\Exception\IO\Exception as IOException;

/**
 * The file is encrypted, and the password is missing or wrong.
 */
class PasswordException extends IOException
{
    /**
     * Constructor
     * @param string     $filename  Filename
     * @param bool       $isMissing Whether there is no password, instead of a wrong one.
     * @param int        $code      Exception code
     * @param \Throwable $previous  Previous exception
     */
    public function __construct(
        protected string $filename,
        protected bool $isMissing,
        int $code = 0,
        ?\Throwable $previous = null
    ) {
        $message = $isMissing ? 'File "%s" needs a password' : 'The password of the file "%s" is not valid';

        parent::__construct(sprintf($message, $filename), $code, $previous);
    }

    /**
     * Gets the name of the compressed file.
     *
     * @return string Filename.
     */
    public function getFilename(): string
    {
        return $this->filename;
    }

    /**
     * Checks whether the password is missing, instead of being wrong.
     *
     * @return bool
     */
    public function isMissing(): bool
    {
        return $this->isMissing;
    }
}
