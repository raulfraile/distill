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

namespace Distill\Method\Native\Decoder;

// functions of the main loop are imported, as looking for them in the namespace first is slower
use function intdiv;
use function min;
use function ord;
use function str_repeat;
use function strlen;
use function substr;

/**
 * Uncompresses LZMA2 data, used by xz files, natively from PHP.
 *
 * Each bit is decoded from a number (the code) which is inside a range: the range is divided according to the
 * probability of the bit, which is learnt from the previous ones. This is repeated in the code instead of being in a
 * function, as calling it for each bit is several times slower.
 *
 * @see https://github.com/tukaani-project/xz/blob/master/doc/xz-file-format.txt
 *
 * @internal
 */
final class Lzma2Decoder
{
    // positions of each group of probabilities
    private const IS_REPEATED = 192;
    private const IS_REPEATED_0 = 204;
    private const IS_REPEATED_1 = 216;
    private const IS_REPEATED_2 = 228;
    private const IS_REPEATED_0_LONG = 240;
    private const DISTANCE_SLOT = 432;
    private const DISTANCE_SPECIAL = 688;
    private const DISTANCE_ALIGN = 816;
    private const LENGTHS = 832;
    private const REPEATED_LENGTHS = 1346;
    private const LITERAL = 1860;

    /**
     * The dictionary is divided in parts of this size (as a power of two), to not copy all of it when it grows.
     * PHP reserves memory in blocks of 2 MB: with 1 MB, only one part would fit in each block.
     */
    private const PART_BITS = 18;
    private const PART_SIZE = 1 << self::PART_BITS;

    /**
     * More than the bytes that are needed to decode a match.
     */
    private const PADDING = 64;

    /**
     * @var string[]
     */
    private static array $characters = [];

    /**
     * Last uncompressed data. There is at least one part, except at the beginning.
     */
    private string $output = '';

    /**
     * Previous parts of the dictionary, by their number.
     * @var string[]
     */
    private array $parts = [];

    /**
     * Number of bytes since the beginning of the dictionary.
     */
    private int $total = 0;

    /**
     * @var int[]
     */
    private array $probabilities = [];

    private int $state = 0;

    /**
     * Last distances, minus one.
     * @var array{0: int, 1: int, 2: int, 3: int}
     */
    private array $distances = [0, 0, 0, 0];

    private int $literalContextBits = 0;

    private int $literalPositionMask = 0;

    private int $positionMask = 0;

    /**
     * Constructor.
     * @param resource               $fileHandler    File handler, placed at the beginning of the data.
     * @param int                    $dictionarySize Maximum distance that the data can refer to.
     * @param \Closure(string): void $write          Function that receives the uncompressed data, in several parts.
     */
    public function __construct(private $fileHandler, private int $dictionarySize, private \Closure $write)
    {
        if ([] === self::$characters) {
            self::$characters = array_map(chr(...), range(0, 255));
        }
    }

    /**
     * Uncompresses the data. The file handler is placed after it.
     *
     * @throws \UnexpectedValueException When the data is not valid.
     */
    public function decode(): void
    {
        $needsDictionaryReset = true;
        $needsProperties = true;

        while (0 !== $control = ord($this->read(1))) {
            if (1 === $control || $control >= 0xe0) {
                $this->resetDictionary();
                $needsDictionaryReset = false;
                $needsProperties = true;
            } elseif ($needsDictionaryReset) {
                throw new \UnexpectedValueException('The dictionary is missing');
            }

            if ($control < 0x80) {
                if ($control > 2) {
                    throw new \UnexpectedValueException('Unknown type of data');
                }
                // not compressed
                $data = $this->read(unpack('n', $this->read(2))[1] + 1);
                $this->output .= $data;
                $this->total += strlen($data);
                $this->writeParts();

                continue;
            }

            $sizes = unpack('nsize/ncompressed', $this->read(4));
            $size = (($control & 0x1f) << 16) + $sizes['size'] + 1;

            if ($control >= 0xc0) {
                $this->setProperties(ord($this->read(1)));
                $needsProperties = false;
            } elseif ($needsProperties) {
                throw new \UnexpectedValueException('The properties are missing');
            }
            if ($control >= 0xa0) {
                $this->resetState();
            }

            $this->uncompress($this->read($sizes['compressed'] + 1), $size);
            $this->writeParts();
        }

        $this->resetDictionary();
    }

    /**
     * Writes all the pending data, and forgets it.
     */
    private function resetDictionary(): void
    {
        if ('' !== $this->output) {
            ($this->write)($this->output);
        }
        $this->output = '';
        $this->parts = [];
        $this->total = 0;
    }

    /**
     * Writes the parts that are complete. The last one is not, as recent data is faster to find in the output.
     */
    private function writeParts(): void
    {
        while (strlen($this->output) >= 2 * self::PART_SIZE) {
            $number = $this->total - strlen($this->output) >> self::PART_BITS;
            $this->parts[$number] = substr($this->output, 0, self::PART_SIZE);
            $this->output = substr($this->output, self::PART_SIZE);
            ($this->write)($this->parts[$number]);

            // the first byte that may be needed is in the next part
            unset($this->parts[$number - ($this->dictionarySize >> self::PART_BITS) - 1]);
        }
    }

    private function setProperties(int $properties): void
    {
        $this->literalContextBits = $properties % 9;
        $literalPositionBits = intdiv($properties, 9) % 5;
        if ($properties >= 225 || $this->literalContextBits + $literalPositionBits > 4) {
            throw new \UnexpectedValueException('Invalid properties');
        }

        $this->literalPositionMask = (1 << $literalPositionBits) - 1;
        $this->positionMask = (1 << intdiv($properties, 45)) - 1;
    }

    private function resetState(): void
    {
        $this->state = 0;
        $this->distances = [0, 0, 0, 0];
        // all the bits have the same probability, out of 2048
        $literals = ($this->literalPositionMask + 1) << $this->literalContextBits;
        $this->probabilities = array_fill(0, self::LITERAL + 0x300 * $literals, 1024);
    }

    /**
     * Copies data that is not in the output, or not completely.
     * @param string $output   Last uncompressed data.
     * @param int    $distance Distance to the data, longer than the output.
     * @param int    $length   Number of bytes.
     *
     * @return string
     */
    private function copyOld(string $output, int $distance, int $length): string
    {
        // the output starts after the last part
        $start = (count($this->parts) > 0 ? array_key_last($this->parts) + 1 : 0) * self::PART_SIZE + strlen($output) - $distance;
        $number = $start >> self::PART_BITS;
        $data = substr($this->parts[$number], $start & self::PART_SIZE - 1, $length);
        if (strlen($data) < $length) {
            $data .= substr($this->parts[$number + 1] ?? $output, 0, $length - strlen($data));
        }

        return $data;
    }

    /**
     * Uncompresses a chunk.
     * @param string $input     Compressed data.
     * @param int    $chunkSize Size of the uncompressed data.
     *
     * @throws \UnexpectedValueException When the data is not valid.
     */
    private function uncompress(string $input, int $chunkSize): void
    {
        $inputSize = strlen($input);
        if ($inputSize < 5 || "\0" !== $input[0]) {
            throw new \UnexpectedValueException('Invalid data');
        }
        $range = 0xffffffff;
        $code = unpack('N', $input, 1)[1];
        $position = 5;
        // to not check the end for each byte
        $input .= str_repeat("\0", self::PADDING);

        // local variables are faster than properties
        $characters = self::$characters;
        $output = $this->output;
        $size = strlen($output);
        $total = $this->total;
        $end = $total + $chunkSize;
        $probabilities = $this->probabilities;
        $state = $this->state;
        [$distance0, $distance1, $distance2, $distance3] = $this->distances;
        $literalContextBits = $this->literalContextBits;
        $literalPositionMask = $this->literalPositionMask;
        $positionMask = $this->positionMask;
        // with only one reference, they are changed instead of copied
        $this->output = '';
        $this->probabilities = [];

        while ($total < $end) {
            if ($position > $inputSize) {
                throw new \UnexpectedValueException('Unexpected end of data');
            }
            $positionState = $total & $positionMask;

            if ($range < 0x1000000) {
                $range <<= 8;
                $code = $code << 8 | ord($input[$position++]);
            }
            $probability = $probabilities[$index = ($state << 4) + $positionState];
            $bound = ($range >> 11) * $probability;
            if ($code < $bound) {
                $range = $bound;
                $probabilities[$index] = $probability + (2048 - $probability >> 5);
                $tree = self::LITERAL + 0x300 * ((($total & $literalPositionMask) << $literalContextBits)
                    + ($size > 0 ? ord($output[$size - 1]) >> 8 - $literalContextBits : 0));
                $symbol = 1;

                if ($state >= 7) {
                    // after a match, the byte that would continue it is used too, while it is equal
                    $matchByte = ord($distance0 < $size ? $output[$size - $distance0 - 1] : $this->copyOld($output, $distance0 + 1, 1));
                    do {
                        $matchBit = $matchByte >> 7 & 1;
                        $matchByte <<= 1;
                        if ($range < 0x1000000) {
                            $range <<= 8;
                            $code = $code << 8 | ord($input[$position++]);
                        }
                        $probability = $probabilities[$index = $tree + (1 + $matchBit << 8) + $symbol];
                        $bound = ($range >> 11) * $probability;
                        if ($code < $bound) {
                            $range = $bound;
                            $probabilities[$index] = $probability + (2048 - $probability >> 5);
                            $symbol <<= 1;
                            if (1 === $matchBit) {
                                break;
                            }
                        } else {
                            $range -= $bound;
                            $code -= $bound;
                            $probabilities[$index] = $probability - ($probability >> 5);
                            $symbol = $symbol << 1 | 1;
                            if (0 === $matchBit) {
                                break;
                            }
                        }
                    } while ($symbol < 0x100);
                }
                while ($symbol < 0x100) {
                    if ($range < 0x1000000) {
                        $range <<= 8;
                        $code = $code << 8 | ord($input[$position++]);
                    }
                    $probability = $probabilities[$index = $tree + $symbol];
                    $bound = ($range >> 11) * $probability;
                    if ($code < $bound) {
                        $range = $bound;
                        $probabilities[$index] = $probability + (2048 - $probability >> 5);
                        $symbol <<= 1;
                    } else {
                        $range -= $bound;
                        $code -= $bound;
                        $probabilities[$index] = $probability - ($probability >> 5);
                        $symbol = $symbol << 1 | 1;
                    }
                }

                $output .= $characters[$symbol & 0xff];
                $size++;
                $total++;
                $state = $state < 4 ? 0 : ($state < 10 ? $state - 3 : $state - 6);

                continue;
            } else {
                $range -= $bound;
                $code -= $bound;
                $probabilities[$index] = $probability - ($probability >> 5);
            }

            if ($range < 0x1000000) {
                $range <<= 8;
                $code = $code << 8 | ord($input[$position++]);
            }
            $probability = $probabilities[$index = self::IS_REPEATED + $state];
            $bound = ($range >> 11) * $probability;
            if ($code < $bound) {
                $range = $bound;
                $probabilities[$index] = $probability + (2048 - $probability >> 5);
                $distance3 = $distance2;
                $distance2 = $distance1;
                $distance1 = $distance0;
                $isRepeated = false;
                $lengths = self::LENGTHS;
                $state = $state < 7 ? 7 : 10;
            } else {
                $range -= $bound;
                $code -= $bound;
                $probabilities[$index] = $probability - ($probability >> 5);
                if ($range < 0x1000000) {
                    $range <<= 8;
                    $code = $code << 8 | ord($input[$position++]);
                }
                $probability = $probabilities[$index = self::IS_REPEATED_0 + $state];
                $bound = ($range >> 11) * $probability;
                if ($code < $bound) {
                    $range = $bound;
                    $probabilities[$index] = $probability + (2048 - $probability >> 5);
                    if ($range < 0x1000000) {
                        $range <<= 8;
                        $code = $code << 8 | ord($input[$position++]);
                    }
                    $probability = $probabilities[$index = self::IS_REPEATED_0_LONG + ($state << 4) + $positionState];
                    $bound = ($range >> 11) * $probability;
                    if ($code < $bound) {
                        $range = $bound;
                        $probabilities[$index] = $probability + (2048 - $probability >> 5);
                        // a single byte
                        if ($distance0 >= $total || $distance0 >= $this->dictionarySize) {
                            throw new \UnexpectedValueException('Invalid distance');
                        }
                        $output .= $distance0 < $size ? $output[$size - $distance0 - 1] : $this->copyOld($output, $distance0 + 1, 1);
                        $size++;
                        $total++;
                        $state = $state < 7 ? 9 : 11;

                        continue;
                    } else {
                        $range -= $bound;
                        $code -= $bound;
                        $probabilities[$index] = $probability - ($probability >> 5);
                    }
                } else {
                    $range -= $bound;
                    $code -= $bound;
                    $probabilities[$index] = $probability - ($probability >> 5);
                    if ($range < 0x1000000) {
                        $range <<= 8;
                        $code = $code << 8 | ord($input[$position++]);
                    }
                    $probability = $probabilities[$index = self::IS_REPEATED_1 + $state];
                    $bound = ($range >> 11) * $probability;
                    if ($code < $bound) {
                        $range = $bound;
                        $probabilities[$index] = $probability + (2048 - $probability >> 5);
                        $distance = $distance1;
                    } else {
                        $range -= $bound;
                        $code -= $bound;
                        $probabilities[$index] = $probability - ($probability >> 5);
                        if ($range < 0x1000000) {
                            $range <<= 8;
                            $code = $code << 8 | ord($input[$position++]);
                        }
                        $probability = $probabilities[$index = self::IS_REPEATED_2 + $state];
                        $bound = ($range >> 11) * $probability;
                        if ($code < $bound) {
                            $range = $bound;
                            $probabilities[$index] = $probability + (2048 - $probability >> 5);
                            $distance = $distance2;
                        } else {
                            $range -= $bound;
                            $code -= $bound;
                            $probabilities[$index] = $probability - ($probability >> 5);
                            $distance = $distance3;
                            $distance3 = $distance2;
                        }
                        $distance2 = $distance1;
                    }
                    $distance1 = $distance0;
                    $distance0 = $distance;
                }
                $isRepeated = true;
                $lengths = self::REPEATED_LENGTHS;
                $state = $state < 7 ? 8 : 11;
            }

            // length
            if ($range < 0x1000000) {
                $range <<= 8;
                $code = $code << 8 | ord($input[$position++]);
            }
            $probability = $probabilities[$index = $lengths];
            $bound = ($range >> 11) * $probability;
            if ($code < $bound) {
                $range = $bound;
                $probabilities[$index] = $probability + (2048 - $probability >> 5);
                $tree = $lengths + 2 + ($positionState << 3);
                $treeBits = 3;
                $length = 2 - 8;
            } else {
                $range -= $bound;
                $code -= $bound;
                $probabilities[$index] = $probability - ($probability >> 5);
                if ($range < 0x1000000) {
                    $range <<= 8;
                    $code = $code << 8 | ord($input[$position++]);
                }
                $probability = $probabilities[$index = $lengths + 1];
                $bound = ($range >> 11) * $probability;
                if ($code < $bound) {
                    $range = $bound;
                    $probabilities[$index] = $probability + (2048 - $probability >> 5);
                    $tree = $lengths + 130 + ($positionState << 3);
                    $treeBits = 3;
                    $length = 10 - 8;
                } else {
                    $range -= $bound;
                    $code -= $bound;
                    $probabilities[$index] = $probability - ($probability >> 5);
                    $tree = $lengths + 258;
                    $treeBits = 8;
                    $length = 18 - 256;
                }
            }
            for ($symbol = 1; $treeBits > 0; $treeBits--) {
                if ($range < 0x1000000) {
                    $range <<= 8;
                    $code = $code << 8 | ord($input[$position++]);
                }
                $probability = $probabilities[$index = $tree + $symbol];
                $bound = ($range >> 11) * $probability;
                if ($code < $bound) {
                    $range = $bound;
                    $probabilities[$index] = $probability + (2048 - $probability >> 5);
                    $symbol <<= 1;
                } else {
                    $range -= $bound;
                    $code -= $bound;
                    $probabilities[$index] = $probability - ($probability >> 5);
                    $symbol = $symbol << 1 | 1;
                }
            }
            $length += $symbol;

            if (!$isRepeated) {
                $tree = self::DISTANCE_SLOT + (min($length - 2, 3) << 6);
                $symbol = 1;
                do {
                    if ($range < 0x1000000) {
                        $range <<= 8;
                        $code = $code << 8 | ord($input[$position++]);
                    }
                    $probability = $probabilities[$index = $tree + $symbol];
                    $bound = ($range >> 11) * $probability;
                    if ($code < $bound) {
                        $range = $bound;
                        $probabilities[$index] = $probability + (2048 - $probability >> 5);
                        $symbol <<= 1;
                    } else {
                        $range -= $bound;
                        $code -= $bound;
                        $probabilities[$index] = $probability - ($probability >> 5);
                        $symbol = $symbol << 1 | 1;
                    }
                } while ($symbol < 64);
                $slot = $symbol - 64;

                if ($slot < 4) {
                    $distance0 = $slot;
                } else {
                    $bits = ($slot >> 1) - 1;
                    $distance0 = (2 | $slot & 1) << $bits;
                    if ($slot < 14) {
                        $tree = self::DISTANCE_SPECIAL + $distance0 - $slot;
                    } else {
                        // the middle bits do not use probabilities
                        $value = 0;
                        for ($i = $bits - 4; $i > 0; $i--) {
                            if ($range < 0x1000000) {
                                $range <<= 8;
                                $code = $code << 8 | ord($input[$position++]);
                            }
                            $range >>= 1;
                            $value <<= 1;
                            if ($code >= $range) {
                                $code -= $range;
                                $value |= 1;
                            }
                        }
                        $distance0 += $value << 4;
                        $tree = self::DISTANCE_ALIGN;
                        $bits = 4;
                    }

                    // from the lowest bit
                    $symbol = 1;
                    for ($i = 0; $i < $bits; $i++) {
                        if ($range < 0x1000000) {
                            $range <<= 8;
                            $code = $code << 8 | ord($input[$position++]);
                        }
                        $probability = $probabilities[$index = $tree + $symbol];
                        $bound = ($range >> 11) * $probability;
                        if ($code < $bound) {
                            $range = $bound;
                            $probabilities[$index] = $probability + (2048 - $probability >> 5);
                            $symbol <<= 1;
                        } else {
                            $range -= $bound;
                            $code -= $bound;
                            $probabilities[$index] = $probability - ($probability >> 5);
                            $symbol = $symbol << 1 | 1;
                            $distance0 += 1 << $i;
                        }
                    }
                }
            }

            if ($distance0 >= $total || $distance0 >= $this->dictionarySize || $length > $end - $total) {
                throw new \UnexpectedValueException('Invalid distance or length');
            }

            if ($distance0 >= $size) {
                $output .= $this->copyOld($output, $distance0 + 1, $length);
            } elseif ($distance0 + 1 >= $length) {
                $output .= substr($output, $size - $distance0 - 1, $length);
            } else {
                // the copied data includes itself
                $output .= substr(str_repeat(substr($output, -$distance0 - 1), intdiv($length, $distance0 + 1) + 1), 0, $length);
            }
            $size += $length;
            $total += $length;
        }

        if ($range < 0x1000000) {
            $code = $code << 8 | ord($input[$position++]);
        }
        if (0 !== $code || $position !== $inputSize) {
            throw new \UnexpectedValueException('Invalid data');
        }

        $this->output = $output;
        $this->total = $total;
        $this->probabilities = $probabilities;
        $this->state = $state;
        $this->distances = [$distance0, $distance1, $distance2, $distance3];
    }

    /**
     * Reads a number of bytes.
     * @param int $length Number of bytes, greater than zero.
     *
     * @throws \UnexpectedValueException
     *
     * @return string
     */
    private function read(int $length): string
    {
        $data = fread($this->fileHandler, $length);
        if (false === $data || strlen($data) !== $length) {
            throw new \UnexpectedValueException('Unexpected end of file');
        }

        return $data;
    }
}
