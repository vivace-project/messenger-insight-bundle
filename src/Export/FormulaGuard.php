<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Export;

/**
 * Formula injection protection of CSV and XLSX text values: a value whose first character after leading whitespace and
 * control characters is "=", "+", "-" or "@" (also in their full-width forms), or that starts with a tab or a carriage
 * return, is prefixed with an apostrophe so that a spreadsheet shows it as text. Correct CSV quoting alone does not
 * prevent the evaluation. JSON values are never changed.
 *
 * @internal
 */
final class FormulaGuard
{
    private const string PATTERN = '/^(?:[\t\r]|[\s\x00-\x1f\x7f\x{00a0}\x{200b}\x{feff}]*[=+\-@\x{ff1d}\x{ff0b}\x{ff0d}\x{ff20}])/u';

    public static function text(string $value): string
    {
        // invalid UTF-8 cannot be checked: protected as well
        return 0 !== preg_match(self::PATTERN, $value) ? "'".$value : $value;
    }

    /**
     * The value of one CSV or XLSX cell: a list of scalars joined with ", ", other structures as JSON, booleans as
     * true/false, every text protected.
     */
    public static function cell(mixed $value): int|float|string|null
    {
        if (null === $value || \is_int($value) || \is_float($value)) {
            return $value;
        }
        if (\is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (\is_string($value)) {
            return self::text($value);
        }
        if (\is_array($value) && array_is_list($value) && [] === array_filter($value, static fn (mixed $v): bool => !\is_scalar($v))) {
            return self::text(implode(', ', array_map(static fn (mixed $v): string => \is_scalar($v) ? (string) $v : '', $value)));
        }

        return self::text(json_encode($value, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE) ?: '');
    }
}
