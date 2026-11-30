<?php

declare(strict_types=1);

namespace TaborovaJizda\Theme;

/**
 * A small QR code encoder (ISO/IEC 18004): byte mode, error correction level M,
 * versions 1–10, which fits a Czech QR payment string with room to spare. The
 * structure follows Project Nayuki's reference implementation. PNG output
 * needs only zlib, not GD.
 */
final class QrCode
{
    /** Version => [[block count, data codewords per block], ...] and EC codewords per block, level M. */
    private const BLOCKS = [
        1 => [[[1, 16]], 10], 2 => [[[1, 28]], 16], 3 => [[[1, 44]], 26], 4 => [[[2, 32]], 18],
        5 => [[[2, 43]], 24], 6 => [[[4, 27]], 16], 7 => [[[4, 31]], 18], 8 => [[[2, 38], [2, 39]], 22],
        9 => [[[3, 36], [2, 37]], 22], 10 => [[[4, 43], [1, 44]], 26],
    ];
    private const ALIGNMENT = [
        1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30],
        6 => [6, 34], 7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50],
    ];
    /** Format bits of level M. */
    private const LEVEL_M = 0;

    /** @var list<list<bool>> */
    private array $modules = [];
    /** @var list<list<bool>> */
    private array $function = [];
    private int $size;

    private function __construct(private int $version)
    {
        $this->size = 17 + 4 * $version;
        $row = array_fill(0, $this->size, false);
        $this->modules = array_fill(0, $this->size, $row);
        $this->function = array_fill(0, $this->size, $row);
    }

    /** @return list<list<bool>> Rows of modules, true is dark. */
    public static function matrix(string $data): array
    {
        $version = self::version(strlen($data));
        $qr = new self($version);
        $qr->drawFunctionPatterns();
        $qr->drawCodewords(self::interleave($version, self::dataCodewords($version, $data)));

        $best = null;
        $bestPenalty = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; $mask++) {
            $candidate = clone $qr;
            $candidate->applyMask($mask);
            $candidate->drawFormatBits($mask);
            $penalty = $candidate->penalty();
            if ($penalty < $bestPenalty) {
                $bestPenalty = $penalty;
                $best = $candidate;
            }
        }

        return $best->modules;
    }

    /** A grayscale PNG with a four-module quiet zone. */
    public static function png(string $data, int $scale = 6): string
    {
        $matrix = self::matrix($data);
        $quiet = 4;
        $size = count($matrix) + 2 * $quiet;
        $pixels = $size * $scale;
        $raw = '';
        for ($y = 0; $y < $size; $y++) {
            $line = '';
            for ($x = 0; $x < $size; $x++) {
                $dark = $matrix[$y - $quiet][$x - $quiet] ?? false;
                $line .= str_repeat($dark ? "\x00" : "\xFF", $scale);
            }
            $raw .= str_repeat("\x00" . $line, $scale);
        }
        $chunk = static fn (string $type, string $body): string => pack('N', strlen($body)) . $type . $body . pack('N', crc32($type . $body));

        return "\x89PNG\r\n\x1A\n"
            . $chunk('IHDR', pack('NNCCCCC', $pixels, $pixels, 8, 0, 0, 0, 0))
            . $chunk('IDAT', (string) gzcompress($raw, 9))
            . $chunk('IEND', '');
    }

    private static function version(int $length): int
    {
        foreach (self::BLOCKS as $version => [$groups]) {
            $capacity = array_sum(array_map(static fn (array $group): int => $group[0] * $group[1], $groups));
            if (4 + ($version < 10 ? 8 : 16) + 8 * $length <= 8 * $capacity) {
                return $version;
            }
        }
        throw new \LengthException('QR payload is too long.');
    }

    /** @return list<int> */
    private static function dataCodewords(int $version, string $data): array
    {
        $capacity = array_sum(array_map(static fn (array $group): int => $group[0] * $group[1], self::BLOCKS[$version][0])) * 8;
        $bits = '0100' . str_pad(decbin(strlen($data)), $version < 10 ? 8 : 16, '0', STR_PAD_LEFT);
        foreach (str_split($data) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $bits .= str_repeat('0', min(4, $capacity - strlen($bits)));
        $bits .= str_repeat('0', (8 - strlen($bits) % 8) % 8);
        $codewords = array_map('bindec', str_split($bits, 8));
        for ($pad = 0xEC; count($codewords) < $capacity / 8; $pad ^= 0xEC ^ 0x11) {
            $codewords[] = $pad;
        }

        return array_map('intval', $codewords);
    }

    /** @param list<int> $codewords @return list<int> Data and EC codewords in transmission order. */
    public static function interleave(int $version, array $codewords): array
    {
        [$groups, $ecLength] = self::BLOCKS[$version];
        $divisor = self::rsDivisor($ecLength);
        $blocks = [];
        $offset = 0;
        foreach ($groups as [$count, $length]) {
            for ($i = 0; $i < $count; $i++) {
                $data = array_slice($codewords, $offset, $length);
                $offset += $length;
                $blocks[] = [$data, self::rsRemainder($data, $divisor)];
            }
        }
        $result = [];
        $longest = max(array_map(static fn (array $block): int => count($block[0]), $blocks));
        for ($i = 0; $i < $longest; $i++) {
            foreach ($blocks as [$data]) {
                if (isset($data[$i])) {
                    $result[] = $data[$i];
                }
            }
        }
        for ($i = 0; $i < $ecLength; $i++) {
            foreach ($blocks as [, $ec]) {
                $result[] = $ec[$i];
            }
        }

        return $result;
    }

    /** @return list<int> */
    private static function rsDivisor(int $degree): array
    {
        $result = array_fill(0, $degree, 0);
        $result[$degree - 1] = 1;
        $root = 1;
        for ($i = 0; $i < $degree; $i++) {
            for ($j = 0; $j < $degree; $j++) {
                $result[$j] = self::gfMultiply($result[$j], $root);
                if ($j + 1 < $degree) {
                    $result[$j] ^= $result[$j + 1];
                }
            }
            $root = self::gfMultiply($root, 0x02);
        }

        return $result;
    }

    /** @param list<int> $data @param list<int> $divisor @return list<int> */
    public static function rsRemainder(array $data, array $divisor): array
    {
        $result = array_fill(0, count($divisor), 0);
        foreach ($data as $byte) {
            $factor = $byte ^ array_shift($result);
            $result[] = 0;
            foreach ($divisor as $i => $coefficient) {
                $result[$i] ^= self::gfMultiply($coefficient, $factor);
            }
        }

        return $result;
    }

    /** @return list<int> EC codewords of one block. */
    public static function errorCorrection(array $data, int $degree): array
    {
        return self::rsRemainder($data, self::rsDivisor($degree));
    }

    private static function gfMultiply(int $x, int $y): int
    {
        $z = 0;
        for ($i = 7; $i >= 0; $i--) {
            $z = (($z << 1) ^ (($z >> 7) * 0x11D)) & 0xFF;
            $z ^= (($y >> $i) & 1) * $x;
        }

        return $z;
    }

    /** The 15 format bits (level M) with BCH error correction and mask, as the standard lists them. */
    public static function formatBits(int $mask): int
    {
        $data = self::LEVEL_M << 3 | $mask;
        $remainder = $data;
        for ($i = 0; $i < 10; $i++) {
            $remainder = ($remainder << 1) ^ (($remainder >> 9) * 0x537);
        }

        return ($data << 10 | $remainder) ^ 0x5412;
    }

    /** The 18 version bits (versions 7+). */
    public static function versionBits(int $version): int
    {
        $remainder = $version;
        for ($i = 0; $i < 12; $i++) {
            $remainder = ($remainder << 1) ^ (($remainder >> 11) * 0x1F25);
        }

        return $version << 12 | $remainder;
    }

    private function set(int $x, int $y, bool $dark): void
    {
        $this->modules[$y][$x] = $dark;
        $this->function[$y][$x] = true;
    }

    private function drawFunctionPatterns(): void
    {
        for ($i = 0; $i < $this->size; $i++) {
            $this->set(6, $i, $i % 2 === 0);
            $this->set($i, 6, $i % 2 === 0);
        }
        foreach ([[3, 3], [$this->size - 4, 3], [3, $this->size - 4]] as [$cx, $cy]) {
            for ($dy = -4; $dy <= 4; $dy++) {
                for ($dx = -4; $dx <= 4; $dx++) {
                    $x = $cx + $dx;
                    $y = $cy + $dy;
                    if ($x >= 0 && $x < $this->size && $y >= 0 && $y < $this->size) {
                        $distance = max(abs($dx), abs($dy));
                        $this->set($x, $y, $distance !== 2 && $distance !== 4);
                    }
                }
            }
        }
        $positions = self::ALIGNMENT[$this->version];
        $last = count($positions) - 1;
        foreach ($positions as $i => $cx) {
            foreach ($positions as $j => $cy) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $last) || ($i === $last && $j === 0)) {
                    continue;
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $this->set($cx + $dx, $cy + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }
        $this->drawFormatBits(0);
        if ($this->version >= 7) {
            $bits = self::versionBits($this->version);
            for ($i = 0; $i < 18; $i++) {
                $dark = (($bits >> $i) & 1) === 1;
                $a = $this->size - 11 + $i % 3;
                $b = intdiv($i, 3);
                $this->set($a, $b, $dark);
                $this->set($b, $a, $dark);
            }
        }
    }

    private function drawFormatBits(int $mask): void
    {
        $bits = self::formatBits($mask);
        $bit = static fn (int $i): bool => (($bits >> $i) & 1) === 1;
        for ($i = 0; $i <= 5; $i++) {
            $this->set(8, $i, $bit($i));
        }
        $this->set(8, 7, $bit(6));
        $this->set(8, 8, $bit(7));
        $this->set(7, 8, $bit(8));
        for ($i = 9; $i < 15; $i++) {
            $this->set(14 - $i, 8, $bit($i));
        }
        for ($i = 0; $i < 8; $i++) {
            $this->set($this->size - 1 - $i, 8, $bit($i));
        }
        for ($i = 8; $i < 15; $i++) {
            $this->set(8, $this->size - 15 + $i, $bit($i));
        }
        $this->set(8, $this->size - 8, true);
    }

    /** @param list<int> $codewords */
    private function drawCodewords(array $codewords): void
    {
        $total = count($codewords) * 8;
        $index = 0;
        for ($right = $this->size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($vertical = 0; $vertical < $this->size; $vertical++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    $upward = (($right + 1) & 2) === 0;
                    $y = $upward ? $this->size - 1 - $vertical : $vertical;
                    if (! $this->function[$y][$x] && $index < $total) {
                        $this->modules[$y][$x] = (($codewords[$index >> 3] >> (7 - ($index & 7))) & 1) === 1;
                        $index++;
                    }
                }
            }
        }
    }

    private function applyMask(int $mask): void
    {
        for ($y = 0; $y < $this->size; $y++) {
            for ($x = 0; $x < $this->size; $x++) {
                if ($this->function[$y][$x]) {
                    continue;
                }
                $invert = match ($mask) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                    5 => $x * $y % 2 + $x * $y % 3 === 0,
                    6 => ($x * $y % 2 + $x * $y % 3) % 2 === 0,
                    default => (($x + $y) % 2 + $x * $y % 3) % 2 === 0,
                };
                if ($invert) {
                    $this->modules[$y][$x] = ! $this->modules[$y][$x];
                }
            }
        }
    }

    /** The standard's mask penalty: runs, 2×2 blocks, finder-like patterns and dark balance. */
    private function penalty(): int
    {
        $result = 0;
        $size = $this->size;
        foreach ([false, true] as $columns) {
            for ($a = 0; $a < $size; $a++) {
                $runColor = false;
                $run = 0;
                $history = array_fill(0, 7, 0);
                for ($b = 0; $b < $size; $b++) {
                    $color = $columns ? $this->modules[$b][$a] : $this->modules[$a][$b];
                    if ($color === $runColor) {
                        $run++;
                        if ($run === 5) {
                            $result += 3;
                        } elseif ($run > 5) {
                            $result++;
                        }
                    } else {
                        $this->addHistory($run, $history);
                        if (! $runColor) {
                            $result += $this->finderPatterns($history) * 40;
                        }
                        $runColor = $color;
                        $run = 1;
                    }
                }
                if ($runColor) {
                    $this->addHistory($run, $history);
                    $run = 0;
                }
                $this->addHistory($run + $size, $history);
                $result += $this->finderPatterns($history) * 40;
            }
        }
        $dark = 0;
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                $color = $this->modules[$y][$x];
                $dark += $color ? 1 : 0;
                if ($x < $size - 1 && $y < $size - 1 && $color === $this->modules[$y][$x + 1] && $color === $this->modules[$y + 1][$x] && $color === $this->modules[$y + 1][$x + 1]) {
                    $result += 3;
                }
            }
        }
        $total = $size * $size;

        return $result + ((int) ceil(abs($dark * 20 - $total * 10) / $total) - 1) * 10;
    }

    /** @param list<int> $history */
    private function addHistory(int $run, array &$history): void
    {
        if ($history[0] === 0) {
            $run += $this->size;
        }
        array_pop($history);
        array_unshift($history, $run);
    }

    /** @param list<int> $history */
    private function finderPatterns(array $history): int
    {
        $n = $history[1];
        $core = $n > 0 && $history[2] === $n && $history[3] === $n * 3 && $history[4] === $n && $history[5] === $n;

        return ($core && $history[0] >= $n * 4 && $history[6] >= $n ? 1 : 0) + ($core && $history[6] >= $n * 4 && $history[0] >= $n ? 1 : 0);
    }
}
