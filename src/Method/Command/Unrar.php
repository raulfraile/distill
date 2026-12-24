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

namespace Distill\Method\Command;

use Distill\Entry;
use Distill\Exception\IO\Input\FileCorruptedException;
use Distill\Format;
use Distill\Method\ListMethodInterface;

/**
 * Extracts files from bzip2 archives.
 *
 * @author Raul Fraile <raulfraile@gmail.com>
 */
class Unrar extends AbstractCommandMethod implements ListMethodInterface
{
    /**
     * {@inheritdoc}
     */
    public function extract(string $file, string $target, Format\FormatInterface $format): bool
    {
        $this->checkSupport($format);

        $this->getFilesystem()->mkdir($target);
        $command = 'unrar x -y '.escapeshellarg($file).' '.escapeshellarg($target);

        $exitCode = $this->executeCommand($command);

        if (10 === $exitCode) {
            throw new FileCorruptedException($file);
        }

        return $this->isExitCodeSuccessful($exitCode);
    }

    /**
     * {@inheritdoc}
     */
    public function isSupported(): bool
    {
        if (null === $this->supported) {
            $this->supported = $this->existsCommand('unrar');
        }

        return $this->supported;
    }

    /**
     * {@inheritdoc}
     */
    public static function getClass(): string
    {
        return self::class;
    }

    /**
     * {@inheritdoc}
     */
    public function isFormatSupported(?Format\FormatInterface $format = null): bool
    {
        return $format instanceof Format\Simple\Rar;
    }

    /**
     * {@inheritdoc}
     */
    public function listEntries(string $file, Format\FormatInterface $format): array
    {
        // dates are printed in the local time
        if (0 !== $this->captureCommand('TZ=UTC unrar lt -p- -scfr '.escapeshellarg($file), $output)) {
            throw new FileCorruptedException($file);
        }

        $entries = [];
        foreach (array_slice(preg_split('/^ {8}Name: /m', $output), 1) as $block) {
            [$name, $properties] = explode("\n", $block, 2) + [1 => ''];
            preg_match_all('/^ *([A-Za-z][A-Za-z ]*): (.*)$/m', $properties, $matches);
            $properties = array_combine($matches[1], $matches[2]);

            $entries[] = new Entry(
                $name,
                match (true) {
                    'Directory' === ($properties['Type'] ?? '') => Entry::TYPE_DIRECTORY,
                    str_contains($properties['Type'] ?? '', 'link') => Entry::TYPE_LINK,
                    default => Entry::TYPE_FILE,
                },
                $this->parseSize($properties['Size'] ?? ''),
                $this->parseSize($properties['Packed size'] ?? ''),
                $this->parseDate($properties['mtime'] ?? ''),
                str_contains($properties['Flags'] ?? '', 'encrypted')
            );
        }

        return $entries;
    }
}
