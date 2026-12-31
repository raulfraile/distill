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

namespace Distill\Method;

use Distill\Exception;

/**
 * For the methods that write each file themselves, to do it always inside the target directory.
 */
trait LocationTrait
{
    /**
     * Gets the location of an archive member, making sure that it is inside the target directory.
     * @param string $target   Target directory.
     * @param string $name     Name of the member.
     * @param string $filename Archive file name.
     *
     * @throws Exception\IO\Input\FileCorruptedException When it is outside the target directory.
     *
     * @return string
     */
    protected function getLocation(string $target, string $name, string $filename): string
    {
        $parts = preg_split('\\' === DIRECTORY_SEPARATOR ? '#[/\\\\]#' : '#/#', $name);
        $location = $target;

        foreach (array_values(array_diff($parts, ['', '.'])) as $i => $part) {
            // a previous link could point anywhere, so it cannot be used as a directory
            if ('..' === $part || ($i > 0 && is_link($location))) {
                throw new Exception\IO\Input\FileCorruptedException($filename);
            }

            $location .= DIRECTORY_SEPARATOR.$part;
        }

        return $location;
    }

    /**
     * Creates the parent directory and removes any previous file or link, so it is replaced
     * instead of writing to the file that it links to.
     * @param string $location Location of a file or link.
     */
    protected function prepareLocation(string $location): void
    {
        $this->getFilesystem()->mkdir(dirname($location));

        if (is_link($location) || is_file($location)) {
            $this->getFilesystem()->remove($location);
        }
    }

    /**
     * Restores the permissions, limited by the umask, and the modification date.
     * @param string $location Location of a file or directory.
     * @param array<string, mixed>  $fields   Member fields.
     */
    protected function restoreAttributes(string $location, array $fields): void
    {
        // never change what a link points to
        if (is_link($location)) {
            return;
        }

        if (null !== $fields['modification_time']) {
            @touch($location, $fields['modification_time']);
        }

        if (null !== $fields['mode']) {
            // without the setuid, setgid and sticky bits
            @chmod($location, $fields['mode'] & 0o777 & ~umask());
        }

        // touch() does not always clear the cached date
        clearstatcache(true, $location);
    }

    /**
     * Restores the permissions and dates of the directories, when all the files have been extracted.
     * @param array<string, array<string, mixed>> $directories Member fields, by location.
     * @param string                              $target      Target directory.
     */
    protected function restoreDirectories(array $directories, string $target): void
    {
        // Extracting files changes the date of their directories, and needs permission to write in them. The
        // children go first, as the parents may not be accessible afterwards
        krsort($directories, SORT_STRING);
        foreach ($directories as $location => $fields) {
            // the target directory itself belongs to the user
            if ($location !== $target) {
                $this->restoreAttributes($location, $fields);
            }
        }
    }
}
