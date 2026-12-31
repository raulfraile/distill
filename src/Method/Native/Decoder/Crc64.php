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

/**
 * Calculates the CRC-64 of xz files (ECMA-182), which the hash extension does not have.
 *
 * @internal
 */
final class Crc64
{
    private const POLYNOMIAL = -3932672073523589310; // 0xc96c5795d7870f42

    /**
     * Tables to process 8 bytes at the same time.
     * @var int[][]
     */
    private static array $tables = [];

    private int $crc = -1;

    /**
     * Bytes that do not complete a group of 8.
     */
    private string $pending = '';

    /**
     * Adds data.
     */
    public function update(string $data): void
    {
        $data = $this->pending.$data;
        $length = strlen($data) & ~7;
        $this->pending = substr($data, $length);

        [$table0, $table1, $table2, $table3, $table4, $table5, $table6, $table7] = self::getTables();
        $crc = $this->crc;
        // converting everything at once would need much more memory
        for ($position = 0; $position < $length; $position += 8192) {
            foreach (unpack('P*', substr($data, $position, min(8192, $length - $position))) as $number) {
                $number ^= $crc;
                $crc = $table7[$number & 255] ^ $table6[$number >> 8 & 255] ^ $table5[$number >> 16 & 255]
                    ^ $table4[$number >> 24 & 255] ^ $table3[$number >> 32 & 255] ^ $table2[$number >> 40 & 255]
                    ^ $table1[$number >> 48 & 255] ^ $table0[$number >> 56 & 255];
            }
        }
        $this->crc = $crc;
    }

    /**
     * Gets the result, as it is stored in the files.
     *
     * @return string 8 bytes.
     */
    public function finish(): string
    {
        $table = self::getTables()[0];
        $crc = $this->crc;
        for ($i = 0; $i < strlen($this->pending); $i++) {
            $crc = $table[($crc ^ ord($this->pending[$i])) & 255] ^ self::shift($crc);
        }

        return pack('P', ~$crc);
    }

    /**
     * @return int[][]
     */
    private static function getTables(): array
    {
        if ([] === self::$tables) {
            for ($i = 0; $i < 256; $i++) {
                $crc = $i;
                for ($bit = 0; $bit < 8; $bit++) {
                    $crc = ($crc >> 1 & PHP_INT_MAX) ^ (1 === ($crc & 1) ? self::POLYNOMIAL : 0);
                }
                self::$tables[0][$i] = $crc;
            }
            for ($table = 1; $table < 8; $table++) {
                for ($i = 0; $i < 256; $i++) {
                    $crc = self::$tables[$table - 1][$i];
                    self::$tables[$table][$i] = self::shift($crc) ^ self::$tables[0][$crc & 255];
                }
            }
        }

        return self::$tables;
    }

    /**
     * Moves the bits one byte to the right, filling with zeros as the number is not signed.
     */
    private static function shift(int $number): int
    {
        return $number >> 8 & 0xffffffffffffff;
    }
}
