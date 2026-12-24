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
use Distill\Exception\IO\Input\PasswordException;
use Distill\ExtractOptions;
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
        // it asks for the password with "-p", and never does it with "-p-"
        $arguments = ['x', '-y', null === $this->options?->password ? '-p-' : '-p', $file];

        $namesFile = null;
        if ($this->options?->hasFilters()) {
            $entries = $this->listEntries($file, $format, $this->options->password);
            $namesFile = $this->createNamesFile($entries, $target, $format);
            if (null === $namesFile) {
                return true;
            }
            array_push($arguments, '-scfl', '@'.$namesFile);
        }
        $arguments[] = $target.DIRECTORY_SEPARATOR;

        $this->input = null === $this->options?->password ? null : $this->options->password."\n";
        try {
            $exitCode = $this->executeCommand($this->createCommand('unrar', $arguments), $output);
        } finally {
            $this->input = null;
            if (null !== $namesFile) {
                @unlink($namesFile);
            }
        }

        if (0 !== $exitCode && $this->isPasswordError(implode("\n", $output ?? []))) {
            throw new PasswordException($file, null === $this->options?->password);
        }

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
    public function listEntries(
        string $file,
        Format\FormatInterface $format,
        #[\SensitiveParameter] ?string $password = null
    ): array {
        $exitCode = $this->captureCommand(
            $this->createCommand('unrar', ['lt', '-scfr', null === $password ? '-p-' : '-p', $file]),
            $output,
            null === $password ? null : $password."\n",
            $errors
        );
        if (0 !== $exitCode) {
            throw $this->isPasswordError($output.$errors)
                ? new PasswordException($file, null === $password)
                : new FileCorruptedException($file);
        }

        // the question is in the same line as the first name
        $output = preg_replace('/^Enter password[^\n]*?: (?= {8}Name: )/m', '', $output);

        $entries = [];
        foreach (array_slice(preg_split('/^ {8}Name: /m', $output), 1) as $block) {
            [$name, $properties] = explode("\n", $block, 2) + [1 => ''];
            preg_match_all('/^ *([A-Za-z][A-Za-z ]*): (.*)$/m', $properties, $matches);
            $properties = array_combine($matches[1], $matches[2]);

            $entries[] = new Entry(
                $this->normalizeName($name),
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

    /**
     * {@inheritdoc}
     */
    public function supportsOptions(Format\FormatInterface $format, ExtractOptions $options): bool
    {
        return function_exists('proc_open');
    }

    /**
     * {@inheritdoc}
     */
    protected function formatName(string $name): ?string
    {
        $name = parent::formatName($name);

        return null !== $name && $this->isWindows() ? str_replace('/', '\\', $name) : $name;
    }
}
