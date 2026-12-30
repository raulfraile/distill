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

use Distill\Exception\FormatGuesserRequiredException;
use Distill\Exception\InvalidArgumentException;
use Distill\Exception\StrategyRequiredException;
use Distill\Format\FormatChainInterface;
use Distill\Method\MethodInterface;
use Distill\Strategy\StrategyInterface;

class Chooser
{
    /**
     * Strategy.
     * @var StrategyInterface
     */
    protected ?StrategyInterface $strategy;

    /**
     * Format guesser.
     * @var FormatGuesserInterface
     */
    protected ?FormatGuesserInterface $formatGuesser;

    /**
     * Support checker.
     * @var SupportCheckerInterface
     */
    protected SupportCheckerInterface $supportChecker;

    /**
     * Files to choose from.
     * @var FileInterface[]
     */
    protected array $files = [];

    /**
     * Whether or not to exclude unsupported files.
     * @var boolean
     */
    protected bool $excludeUnsupported;

    /**
     * Available methods.
     * @var MethodInterface[]
     */
    protected array $methods;

    /**
     * Constructor.
     * @param SupportCheckerInterface $supportChecker
     * @param StrategyInterface       $strategy
     * @param FormatGuesserInterface  $formatGuesser
     * @param MethodInterface[]       $methods
     */
    public function __construct(
        SupportCheckerInterface $supportChecker,
        ?StrategyInterface $strategy = null,
        ?FormatGuesserInterface $formatGuesser = null,
        array $methods = []
    ) {
        $this->strategy = $strategy;
        $this->formatGuesser = $formatGuesser;
        $this->supportChecker = $supportChecker;
        $this->excludeUnsupported = true;
        $this->methods = $methods;
    }

    /**
     * Sets the format guesser.
     * @param FormatGuesserInterface $formatGuesser Format guesser
     *
     * @return $this
     */
    public function setFormatGuesser(FormatGuesserInterface $formatGuesser): static
    {
        $this->formatGuesser = $formatGuesser;

        return $this;
    }

    /**
     * Sets the strategy.
     * @param StrategyInterface $strategy Strategy
     *
     * @return $this
     */
    public function setStrategy(StrategyInterface $strategy): static
    {
        $this->strategy = $strategy;

        return $this;
    }

    /**
     * Gets the strategy.
     *
     * @return StrategyInterface Current strategy
     */
    public function getStrategy(): ?StrategyInterface
    {
        return $this->strategy;
    }

    /**
     * Sets the files to choose from.
     * @param iterable<string> $files Files.
     *
     * @return $this
     */
    public function setFiles(iterable $files): static
    {
        $this->files = [];

        foreach ($files as $file) {
            $this->addFile($file);
        }

        return $this;
    }

    /**
     * Adds a new file.
     * @param string                    $filename    File name.
     * @param FormatChainInterface|null $formatChain Format. If null, it is guessed.
     *
     * @throws FormatGuesserRequiredException
     * @return $this
     */
    public function addFile(string $filename, ?FormatChainInterface $formatChain = null): static
    {
        if (null === $formatChain) {
            if (null === $this->formatGuesser) {
                throw new FormatGuesserRequiredException();
            }

            $formatChain = $this->formatGuesser->guess($filename);
        }

        $this->files[] = new File($filename, $formatChain);

        return $this;
    }

    /**
     * Adds new files that have the same name but different extensions.
     * @param string            $basename   Basename (e.g. 'my_file')
     * @param string[]          $extensions Extensions (e.g. ['zip', 'rar'])
     * @param FormatChainInterface[] $formatChains    Formats for each of the extensions. Supports indexed
     *                                      and associative arrays. If null, they are guessed.
     *
     * @throws FormatGuesserRequiredException
     *
     * @return $this
     */
    public function addFilesWithDifferentExtensions(string $basename, array $extensions, array $formatChains = []): static
    {
        if (!empty($formatChains) && count($extensions) != count($formatChains)) {
            throw new InvalidArgumentException('formatChains', 'If present, it must contain the same number of elements as extensions passed');
        }

        $i = 0;
        foreach ($extensions as $extension) {
            $formatChain = null;

            if (array_key_exists($i, $formatChains)) {
                $formatChain = $formatChains[$i];
            }

            if (array_key_exists($extension, $formatChains)) {
                $formatChain = $formatChains[$extension];
            }

            $this->addFile($basename.'.'.$extension, $formatChain);
        }

        return $this;
    }

    /**
     * Gets all the files.
     *
     * @return FileInterface[] Files
     */
    public function getFiles(): array
    {
        return $this->files;
    }

    /**
     * Exclude files of not supported formats. This is the default behaviour.
     *
     * @return $this
     */
    public function excludeUnsupportedFormats(): static
    {
        $this->excludeUnsupported = true;

        return $this;
    }

    /**
     * Include files of not supported formats.
     *
     * @return $this
     */
    public function includeUnsupportedFormats(): static
    {
        $this->excludeUnsupported = false;

        return $this;
    }

    /**
     * Gets the preferred file based on the chosen strategy.
     * @throws StrategyRequiredException
     *
     * @return FileInterface Preferred file
     */
    public function getPreferredFile(): ?FileInterface
    {
        $preferredFiles = $this->getPreferredFilesOrdered();

        if (empty($preferredFiles)) {
            return null;
        }

        return $preferredFiles[0];
    }

    /**
     * Gets an ordered collection of preferred files.
     * @throws StrategyRequiredException
     *
     * @return FileInterface[]
     */
    public function getPreferredFilesOrdered(): array
    {
        if (null === $this->strategy) {
            throw new StrategyRequiredException();
        }

        $preferredFiles = $this->strategy->getPreferredFilesOrdered($this->files, $this->methods);

        if (true === $this->excludeUnsupported) {
            return array_values(array_filter($preferredFiles, function (FileInterface $file) {
                return $this->supportChecker->isFormatChainSupported($file->getFormatChain());
            }));
        }

        return $preferredFiles;
    }
}
