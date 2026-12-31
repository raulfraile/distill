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

use Distill\Exception\InvalidArgumentException;

/**
 * Options to extract files.
 */
final class ExtractOptions
{
    /**
     * Name of the only file to select, NULL to use the patterns.
     */
    private ?string $entry = null;

    /**
     * Constructor.
     * @param int|null       $maxSize  Maximum size of all the extracted files, in bytes.
     * @param int|null       $maxFiles Maximum number of extracted files, including directories and links.
     * @param int|float|null $maxRatio Maximum size of the extracted files, compared to the size of the compressed file.
     * @param string[]       $include  Extract only the files that match any of these patterns.
     * @param string[]       $exclude  Do not extract the files that match any of these patterns.
     * @param string|null    $password Password, for encrypted files.
     * @param string|null    $sha256   Expected SHA-256 checksum of the compressed file, in hexadecimal. The Distill class
     *                                 checks it before opening the file.
     *
     * In the patterns, "*" and "?" match any characters except "/", and "**" matches any directories. If a pattern
     * matches a directory, it applies to everything inside.
     */
    public function __construct(
        public readonly ?int $maxSize = null,
        public readonly ?int $maxFiles = null,
        public readonly int|float|null $maxRatio = null,
        public readonly array $include = [],
        public readonly array $exclude = [],
        #[\SensitiveParameter]
        public readonly ?string $password = null,
        public readonly ?string $sha256 = null
    ) {
        foreach (['maxSize' => $maxSize, 'maxFiles' => $maxFiles, 'maxRatio' => $maxRatio] as $name => $value) {
            if (null !== $value && !($value > 0)) {
                throw new InvalidArgumentException($name, 'It must be greater than zero');
            }
        }

        foreach (['include' => $include, 'exclude' => $exclude] as $name => $patterns) {
            foreach ($patterns as $pattern) {
                if (!is_string($pattern) || '' === trim($pattern, '/')) {
                    throw new InvalidArgumentException($name, 'The patterns must be non-empty strings');
                }
            }
        }

        if (null !== $password && ('' === $password || strpbrk($password, "\r\n\0"))) {
            throw new InvalidArgumentException('password', 'It must not be empty or have line breaks');
        }

        if (null !== $sha256 && 1 !== preg_match('/^[0-9a-f]{64}$/iD', $sha256)) {
            throw new InvalidArgumentException('sha256', 'It must have 64 hexadecimal digits');
        }
    }

    /**
     * Checks whether there are not any options.
     *
     * @return bool
     */
    public function isEmpty(): bool
    {
        return !$this->hasLimits() && !$this->hasFilters() && null === $this->password && null === $this->sha256;
    }

    /**
     * Gets the maximum size of the files extracted from a file.
     * @param int $compressedSize Size of the compressed file.
     *
     * @return int|null Size in bytes, NULL if there is no limit.
     */
    public function getMaxExtractedSize(int $compressedSize): ?int
    {
        if (null === $this->maxRatio) {
            return $this->maxSize;
        }

        $size = $this->maxRatio * $compressedSize;

        return min($this->maxSize ?? PHP_INT_MAX, $size >= PHP_INT_MAX ? PHP_INT_MAX : (int) $size);
    }

    /**
     * Checks whether there is any limit.
     *
     * @return bool
     */
    public function hasLimits(): bool
    {
        return null !== $this->maxSize || null !== $this->maxFiles || null !== $this->maxRatio;
    }

    /**
     * Checks whether only some files must be extracted.
     *
     * @return bool
     */
    public function hasFilters(): bool
    {
        return null !== $this->entry || [] !== $this->include || [] !== $this->exclude;
    }

    /**
     * Gets the same options, without the filters.
     *
     * @return self
     */
    public function withoutFilters(): self
    {
        return new self($this->maxSize, $this->maxFiles, $this->maxRatio, password: $this->password, sha256: $this->sha256);
    }

    /**
     * Creates the same options to select a single file by its exact name, where `*` and `?` are normal characters.
     * There is no limit of files, as the directories of the file would count.
     * @param string $name Name of the file.
     *
     * @internal
     *
     * @throws InvalidArgumentException
     *
     * @return self
     */
    public function forEntry(string $name): self
    {
        $options = new self($this->maxSize, null, $this->maxRatio, $this->include, $this->exclude, $this->password, $this->sha256);
        $options->entry = $this->normalize($name);
        if ('' === $options->entry) {
            throw new InvalidArgumentException('name', 'It must be the name of a file');
        }

        return $options;
    }

    /**
     * Checks whether a file must be extracted.
     * @param string $name Path inside the compressed file.
     *
     * @return bool
     */
    public function matches(string $name): bool
    {
        if (null !== $this->entry && $this->normalize($name) !== $this->entry) {
            return false;
        }

        return ([] === $this->include || $this->matchesAny($this->include, $name)) && !$this->isExcluded($name);
    }

    /**
     * Checks whether a file must not be extracted, even if it is included.
     * @param string $name Path inside the compressed file.
     *
     * @return bool
     */
    public function isExcluded(string $name): bool
    {
        return $this->matchesAny($this->exclude, $name);
    }

    /**
     * Normalizes a path as the file system does, as "a//b", "a/./b" and "a/c/../b" are the same file.
     * @param string $path Path.
     *
     * @return string
     */
    private function normalize(string $path): string
    {
        if ('\\' === DIRECTORY_SEPARATOR) {
            $path = str_replace('\\', '/', $path);
        }

        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ('..' === $part && [] !== $parts && '..' !== end($parts)) {
                array_pop($parts);
            } elseif ('' !== $part && '.' !== $part) {
                $parts[] = $part;
            }
        }

        return implode('/', $parts);
    }

    /**
     * Checks whether a file matches any of the patterns.
     * @param string[] $patterns
     * @param string   $name
     *
     * @return bool
     */
    private function matchesAny(array $patterns, string $name): bool
    {
        $name = $this->normalize($name);
        foreach ($patterns as $pattern) {
            $expression = strtr(preg_quote($this->normalize($pattern), '#'), [
                '\*\*/' => '(?:.*/)?',
                '\*\*' => '.*',
                '\*' => '[^/]*',
                '\?' => '[^/]',
            ]);

            $result = preg_match('#^'.$expression.'(?:/|$)#sD', $name);
            if (false === $result) {
                throw new \RuntimeException(sprintf('The pattern "%s" could not be checked', $pattern));
            }
            if (1 === $result) {
                return true;
            }
        }

        return false;
    }
}
