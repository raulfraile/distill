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
use function ord;
use function str_repeat;
use function strlen;
use function substr;

/**
 * Uncompresses DEFLATE data, used by gzip and zip files, natively from PHP.
 *
 * Only the last 32 KB are kept in memory, which is the longest distance that the data can refer to.
 *
 * @see https://www.rfc-editor.org/rfc/rfc1951
 *
 * @internal
 */
final class Inflater
{
    private const WINDOW_SIZE = 32768;
    private const OUTPUT_SIZE = 131072;
    private const INPUT_SIZE = 65536;

    /**
     * Codes up to this length are found with a single lookup.
     */
    private const FAST_BITS = 10;

    private const LENGTH_BASE = [
        3, 4, 5, 6, 7, 8, 9, 10, 11, 13, 15, 17, 19, 23, 27, 31, 35, 43, 51, 59, 67, 83, 99, 115, 131, 163, 195, 227, 258,
    ];

    private const LENGTH_EXTRA_BITS = [
        0, 0, 0, 0, 0, 0, 0, 0, 1, 1, 1, 1, 2, 2, 2, 2, 3, 3, 3, 3, 4, 4, 4, 4, 5, 5, 5, 5, 0,
    ];

    private const DISTANCE_BASE = [
        1, 2, 3, 4, 5, 7, 9, 13, 17, 25, 33, 49, 65, 97, 129, 193, 257, 385, 513, 769, 1025, 1537, 2049, 3073, 4097, 6145,
        8193, 12289, 16385, 24577,
    ];

    private const DISTANCE_EXTRA_BITS = [
        0, 0, 0, 0, 1, 1, 2, 2, 3, 3, 4, 4, 5, 5, 6, 6, 7, 7, 8, 8, 9, 9, 10, 10, 11, 11, 12, 12, 13, 13,
    ];

    /**
     * Order of the lengths of the codes that compress the other lengths.
     */
    private const CODE_LENGTHS_ORDER = [16, 17, 18, 0, 8, 7, 9, 6, 10, 5, 11, 4, 12, 3, 13, 2, 14, 1, 15];

    /**
     * @var string[]
     */
    private static array $characters = [];

    /**
     * Tables of the literals and the distances of fixed blocks.
     * @var array{0: array{0: array<int|null>, 1: int[], 2: int, 3: int}, 1: array{0: array<int|null>, 1: int[], 2: int, 3: int}}|null
     */
    private static ?array $fixedTables = null;

    /**
     * Data read from the file.
     */
    private string $input = '';

    /**
     * Position of the next byte of the input.
     */
    private int $position = 0;

    /**
     * Position in the file of the end of the input.
     */
    private int $inputEnd;

    /**
     * Number of zeros added at the end of the input, to not check the end of the file for each code.
     */
    private int $padding = 0;

    /**
     * Bits that have been read, but not used. The next one is the lowest.
     */
    private int $bits = 0;

    private int $bitCount = 0;

    /**
     * Uncompressed data that has not been written, after the window.
     */
    private string $output = '';

    /**
     * Number of bytes at the beginning of the output that have already been written.
     */
    private int $written = 0;

    /**
     * Constructor.
     * @param resource               $fileHandler File handler, which must be seekable, placed at the beginning of the data.
     * @param \Closure(string): void $write       Function that receives the uncompressed data, in several parts.
     */
    public function __construct(private $fileHandler, private \Closure $write)
    {
        $this->inputEnd = (int) ftell($fileHandler);

        if ([] === self::$characters) {
            self::$characters = array_map(chr(...), range(0, 255));
        }
    }

    /**
     * Uncompresses the data. The file handler is placed after it.
     *
     * @throws \UnexpectedValueException When the data is not valid.
     */
    public function inflate(): void
    {
        do {
            $isLastBlock = 1 === $this->readBits(1);

            switch ($this->readBits(2)) {
                case 0:
                    $this->copyStoredBlock();
                    break;
                case 1:
                    self::$fixedTables ??= [
                        $this->createTable([
                            ...array_fill(0, 144, 8), ...array_fill(0, 112, 9), ...array_fill(0, 24, 7), ...array_fill(0, 8, 8),
                        ]),
                        $this->createTable(array_fill(0, 32, 5)),
                    ];
                    $this->uncompressBlock(...self::$fixedTables);
                    break;
                case 2:
                    $this->uncompressBlock(...$this->readTables());
                    break;
                default:
                    throw new \UnexpectedValueException('Unknown compression type');
            }
        } while (!$isLastBlock);

        $end = $this->inputEnd - strlen($this->input) + $this->position - ($this->bitCount >> 3);
        if ($end > $this->inputEnd - $this->padding) {
            throw new \UnexpectedValueException('Unexpected end of file');
        }

        if (strlen($this->output) > $this->written) {
            ($this->write)(substr($this->output, $this->written));
        }
        fseek($this->fileHandler, $end);
    }

    /**
     * Copies a block that is not compressed.
     */
    private function copyStoredBlock(): void
    {
        // it starts at the next byte
        $this->readBits($this->bitCount & 7);
        $length = $this->readBits(16);
        if ($length !== ($this->readBits(16) ^ 0xffff)) {
            throw new \UnexpectedValueException('Invalid length');
        }

        while ($length > 0 && $this->bitCount > 0) {
            $this->output .= self::$characters[$this->readBits(8)];
            $length--;
        }

        while ($length > 0) {
            if ($this->position >= strlen($this->input)) {
                $this->readInput();
            }
            $data = substr($this->input, $this->position, $length);
            $this->output .= $data;
            $this->position += strlen($data);
            $length -= strlen($data);
        }

        $this->output = $this->writeOutput($this->output);
    }

    /**
     * Uncompresses a block.
     * @param array{0: array<int|null>, 1: int[], 2: int, 3: int} $literals  Table of literals and lengths.
     * @param array{0: array<int|null>, 1: int[], 2: int, 3: int} $distances Table of distances.
     */
    private function uncompressBlock(array $literals, array $distances): void
    {
        [$literalCodes, $longLiteralCodes, $literalMask, $literalMaxLength] = $literals;
        [$distanceCodes, $longDistanceCodes, $distanceMask, $distanceMaxLength] = $distances;
        $characters = self::$characters;
        $lengthBase = self::LENGTH_BASE;
        $lengthExtraBits = self::LENGTH_EXTRA_BITS;
        $distanceBase = self::DISTANCE_BASE;
        $distanceExtraBits = self::DISTANCE_EXTRA_BITS;

        // local variables are faster than properties
        $input = $this->input;
        $position = $this->position;
        $lastPosition = strlen($input) - 4;
        $bits = $this->bits;
        $bitCount = $this->bitCount;
        $output = $this->output;

        while (true) {
            // a literal or length and its extra bits have 20 bits at most
            if ($bitCount < 20) {
                if ($position > $lastPosition) {
                    // there may be only literals
                    $output = $this->writeOutput($output);
                    $this->position = $position;
                    $this->readInput();
                    $input = $this->input;
                    $position = $this->position;
                    $lastPosition = strlen($input) - 4;
                }
                $bits |= (ord($input[$position]) | ord($input[$position + 1]) << 8 | ord($input[$position + 2]) << 16
                    | ord($input[$position + 3]) << 24) << $bitCount;
                $position += 4;
                $bitCount += 32;
            }

            // the lowest 4 bits are the length of the code
            $code = $literalCodes[$bits & $literalMask]
                ?? $this->findLongCode($longLiteralCodes, $literalMaxLength, $bits);
            $bits >>= $code & 15;
            $bitCount -= $code & 15;
            $symbol = $code >> 4;

            if ($symbol < 256) {
                $output .= $characters[$symbol];

                continue;
            }

            if (256 === $symbol) {
                break;
            }

            $symbol -= 257;
            if ($symbol > 28) {
                throw new \UnexpectedValueException('Invalid length');
            }
            $length = $lengthBase[$symbol];
            if (0 !== $extraBits = $lengthExtraBits[$symbol]) {
                $length += $bits & ((1 << $extraBits) - 1);
                $bits >>= $extraBits;
                $bitCount -= $extraBits;
            }

            // a distance and its extra bits have 28 bits at most
            if ($bitCount < 28) {
                if ($position > $lastPosition) {
                    $this->position = $position;
                    $this->readInput();
                    $input = $this->input;
                    $position = $this->position;
                    $lastPosition = strlen($input) - 4;
                }
                $bits |= (ord($input[$position]) | ord($input[$position + 1]) << 8 | ord($input[$position + 2]) << 16
                    | ord($input[$position + 3]) << 24) << $bitCount;
                $position += 4;
                $bitCount += 32;
            }

            $code = $distanceCodes[$bits & $distanceMask]
                ?? $this->findLongCode($longDistanceCodes, $distanceMaxLength, $bits);
            $bits >>= $code & 15;
            $bitCount -= $code & 15;
            $symbol = $code >> 4;
            if ($symbol > 29) {
                throw new \UnexpectedValueException('Invalid distance');
            }
            $extraBits = $distanceExtraBits[$symbol];
            $distance = $distanceBase[$symbol] + ($bits & ((1 << $extraBits) - 1));
            $bits >>= $extraBits;
            $bitCount -= $extraBits;

            $outputLength = strlen($output);
            if ($distance > $outputLength) {
                throw new \UnexpectedValueException('Invalid distance');
            }
            if ($distance >= $length) {
                $output .= substr($output, $outputLength - $distance, $length);
            } else {
                // the copied data includes itself
                $output .= substr(str_repeat(substr($output, -$distance), intdiv($length, $distance) + 1), 0, $length);
            }

            if ($outputLength > self::OUTPUT_SIZE) {
                $output = $this->writeOutput($output);
            }
        }

        $this->position = $position;
        $this->bits = $bits;
        $this->bitCount = $bitCount;
        $this->output = $this->writeOutput($output);
    }

    /**
     * Writes the output if there is enough, except the window that the next data may refer to.
     *
     * @return string Output to keep.
     */
    private function writeOutput(string $output): string
    {
        if (strlen($output) <= self::OUTPUT_SIZE) {
            return $output;
        }

        ($this->write)(substr($output, $this->written));
        $this->written = self::WINDOW_SIZE;

        return substr($output, -self::WINDOW_SIZE);
    }

    /**
     * Finds a code that is too long for the table.
     * @param int[] $codes     Long codes.
     * @param int   $maxLength Length of the longest one.
     * @param int   $bits      Next bits.
     *
     * @return int
     */
    private function findLongCode(array $codes, int $maxLength, int $bits): int
    {
        for ($length = self::FAST_BITS + 1; $length <= $maxLength; $length++) {
            $code = $codes[$length << 16 | ($bits & ((1 << $length) - 1))] ?? null;
            if (null !== $code) {
                return $code;
            }
        }

        throw new \UnexpectedValueException('Invalid Huffman code');
    }

    /**
     * Reads the tables of a block.
     *
     * @return array{0: array{0: array<int|null>, 1: int[], 2: int, 3: int}, 1: array{0: array<int|null>, 1: int[], 2: int, 3: int}}
     */
    private function readTables(): array
    {
        $literalsNumber = $this->readBits(5) + 257;
        $distancesNumber = $this->readBits(5) + 1;
        $codeLengthsNumber = $this->readBits(4) + 4;

        $codeLengths = array_fill(0, 19, 0);
        for ($i = 0; $i < $codeLengthsNumber; $i++) {
            $codeLengths[self::CODE_LENGTHS_ORDER[$i]] = $this->readBits(3);
        }
        // these codes have 7 bits at most, so all of them are in the table
        [$codes, , $mask] = $this->createTable($codeLengths);

        $lengths = [];
        $number = $literalsNumber + $distancesNumber;
        while (count($lengths) < $number) {
            $this->fillBits(7);
            $code = $codes[$this->bits & $mask] ?? throw new \UnexpectedValueException('Invalid Huffman code');
            $this->bits >>= $code & 15;
            $this->bitCount -= $code & 15;
            $symbol = $code >> 4;

            if ($symbol < 16) {
                $lengths[] = $symbol;

                continue;
            }

            [$value, $times] = match ($symbol) {
                16 => [
                    [] === $lengths ? throw new \UnexpectedValueException('Invalid code length') : $lengths[count($lengths) - 1],
                    3 + $this->readBits(2),
                ],
                17 => [0, 3 + $this->readBits(3)],
                default => [0, 11 + $this->readBits(7)],
            };
            for (; $times > 0; $times--) {
                $lengths[] = $value;
            }
        }

        if (count($lengths) > $number) {
            throw new \UnexpectedValueException('Invalid code length');
        }

        return [
            $this->createTable(array_slice($lengths, 0, $literalsNumber)),
            $this->createTable(array_slice($lengths, $literalsNumber)),
        ];
    }

    /**
     * Creates a table to find the symbols, from the lengths of their codes. Each value contains the symbol and, in the
     * lowest 4 bits, the length.
     * @param int[] $lengths Length of the code of each symbol, 0 if it is not used.
     *
     * @return array{0: array<int|null>, 1: int[], 2: int, 3: int} Codes, by the next bits; codes that are longer, by their length
     *                                                   and bits; mask for the next bits, and length of the longest code.
     */
    private function createTable(array $lengths): array
    {
        $counts = array_count_values($lengths);
        $maxLength = max($lengths);
        $tableBits = min($maxLength, self::FAST_BITS);
        $size = 1 << $tableBits;

        $nextCodes = [];
        $code = 0;
        for ($length = 1; $length <= $maxLength; $length++) {
            $nextCodes[$length] = $code;
            $code += $counts[$length] ?? 0;
            if ($code > 1 << $length) {
                throw new \UnexpectedValueException('Too many Huffman codes');
            }
            $code <<= 1;
        }

        $codes = array_fill(0, $size, null);
        $longCodes = [];
        foreach ($lengths as $symbol => $length) {
            if (0 === $length) {
                continue;
            }

            // the codes are stored starting from the highest bit
            $code = $nextCodes[$length]++;
            $reversed = 0;
            for ($i = 0; $i < $length; $i++) {
                $reversed = $reversed << 1 | ($code >> $i & 1);
            }

            $value = $symbol << 4 | $length;
            if ($length > $tableBits) {
                $longCodes[$length << 16 | $reversed] = $value;

                continue;
            }
            for ($i = $reversed; $i < $size; $i += 1 << $length) {
                $codes[$i] = $value;
            }
        }

        return [$codes, $longCodes, $size - 1, $maxLength];
    }

    /**
     * Reads some bits.
     * @param int $count Number of bits, up to 16.
     *
     * @return int
     */
    private function readBits(int $count): int
    {
        $this->fillBits($count);
        $value = $this->bits & ((1 << $count) - 1);
        $this->bits >>= $count;
        $this->bitCount -= $count;

        return $value;
    }

    /**
     * Makes sure that there are enough bits.
     * @param int $count Number of bits.
     */
    private function fillBits(int $count): void
    {
        while ($this->bitCount < $count) {
            if ($this->position >= strlen($this->input)) {
                $this->readInput();
            }
            $this->bits |= ord($this->input[$this->position++]) << $this->bitCount;
            $this->bitCount += 8;
        }
    }

    /**
     * Reads more data. There are always at least 4 bytes afterwards.
     *
     * @throws \UnexpectedValueException When all the data has been used, and there is no more.
     */
    private function readInput(): void
    {
        $data = 0 === $this->padding ? fread($this->fileHandler, self::INPUT_SIZE) : '';
        if (false === $data || '' === $data) {
            // the last bits may be needed to find the last code
            if ($this->padding >= 8) {
                throw new \UnexpectedValueException('Unexpected end of file');
            }
            $data = "\0\0\0\0";
            $this->padding += 4;
        }

        $this->inputEnd += strlen($data);
        $this->input = substr($this->input, $this->position).$data;
        $this->position = 0;

        if (strlen($this->input) < 4) {
            $this->readInput();
        }
    }
}
