<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * A reader over a BIFF8 record and its CONTINUE records ({@see Spreadsheet}): a string's characters may run on into the next
 * record, which then starts with a fresh option byte (compressed Latin-1 or UTF-16LE); rich-text runs and extended data are
 * skipped across the boundary without one.
 */
final class BiffText
{
    private int $part = 0;
    private int $at   = 0;

    /** @param list<string> $parts */
    public function __construct(private readonly array $parts)
    {
    }

    public function done(): bool
    {
        return ! isset($this->parts[$this->part]) || ($this->at >= strlen($this->parts[$this->part]) && ! isset($this->parts[$this->part + 1]));
    }

    public function u16(): int
    {
        return (int) unpack('v', $this->bytes(2))[1];
    }

    public function u32(): int
    {
        return (int) unpack('V', $this->bytes(4))[1];
    }

    public function skip(int $count): void
    {
        $this->bytes($count);
    }

    /** An XLUnicodeRichExtendedString of `$length` characters, the option byte next. */
    public function string(int $length): string
    {
        $flags = ord($this->bytes(1));
        $runs  = ($flags & 0x08) !== 0 ? $this->u16() : 0;
        $ext   = ($flags & 0x04) !== 0 ? $this->u32() : 0;
        $wide  = ($flags & 0x01) !== 0;
        $text  = '';

        while ($length > 0 && isset($this->parts[$this->part])) {
            if ($this->at >= strlen($this->parts[$this->part])) {
                if (! isset($this->parts[$this->part + 1])) {
                    break;
                }

                $this->part++;
                $this->at = 0;
                $wide     = (ord($this->bytes(1)) & 0x01) !== 0;
            }

            $left  = intdiv(strlen($this->parts[$this->part]) - $this->at, $wide ? 2 : 1);
            $take  = min($length, $left);
            $raw   = substr($this->parts[$this->part], $this->at, $take * ($wide ? 2 : 1));
            $text .= (string) iconv($wide ? 'UTF-16LE' : 'ISO-8859-1', 'UTF-8', $raw);
            $this->at += strlen($raw);
            $length   -= $take;

            if ($take === 0 && $left === 0 && strlen($raw) === 0 && $this->at < strlen($this->parts[$this->part])) {
                $this->at++; // an odd byte at a wide boundary
            }
        }

        $this->skip($runs * 4 + $ext);

        return $text;
    }

    private function bytes(int $count): string
    {
        $out = '';

        while ($count > 0 && isset($this->parts[$this->part])) {
            $left = strlen($this->parts[$this->part]) - $this->at;

            if ($left <= 0) {
                $this->part++;
                $this->at = 0;
                continue;
            }

            $take      = min($left, $count);
            $out      .= substr($this->parts[$this->part], $this->at, $take);
            $this->at += $take;
            $count    -= $take;
        }

        return str_pad($out, strlen($out) + $count, "\0");
    }
}
