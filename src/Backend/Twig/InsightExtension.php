<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Backend\Twig;

use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Display helpers of the backend: durations (below 1 s in ms, below 1 min in seconds with one decimal, above in min
 * and s), MiB with one decimal, times in the backend time zone with milliseconds, rates (unknown with a denominator of
 * 0, never 0 %), outcome badges with text (state not by color alone) and JSON for the payload view. Output is escaped
 * by Twig; no helper returns HTML.
 *
 * @internal
 */
final class InsightExtension extends AbstractExtension
{
    private const array BADGES = ['handled' => 'text-bg-success', 'retrying' => 'text-bg-warning', 'failed' => 'text-bg-danger', 'skipped' => 'text-bg-secondary'];
    private const array ICONS = ['handled' => 'fa-check', 'retrying' => 'fa-rotate', 'failed' => 'fa-xmark', 'skipped' => 'fa-forward'];

    private readonly \DateTimeZone $zone;

    public function __construct(string $timezone, private readonly ?TranslatorInterface $translator = null)
    {
        $this->zone = new \DateTimeZone($timezone);
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('mi_duration', self::duration(...)),
            new TwigFilter('mi_mib', self::mib(...)),
            new TwigFilter('mi_time', $this->time(...)),
            new TwigFilter('mi_ms_time', $this->msTime(...)),
            new TwigFilter('mi_iso', $this->iso(...)),
            new TwigFilter('mi_utc', self::utc(...)),
            new TwigFilter('mi_input_time', $this->inputTime(...)),
            new TwigFilter('mi_rate', self::rate(...)),
            new TwigFilter('mi_average', self::average(...)),
            new TwigFilter('mi_short_class', self::shortClass(...)),
            new TwigFilter('mi_short_id', self::shortId(...)),
            new TwigFilter('mi_json', self::json(...)),
        ];
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('mi_outcome_badge', self::badge(...)),
            new TwigFunction('mi_outcome_icon', self::icon(...)),
            new TwigFunction('mi_timezone', fn (): string => $this->zone->getName()),
            new TwigFunction('mi_label', $this->label(...)),
        ];
    }

    public static function duration(int|float|null $ms): string
    {
        if (null === $ms) {
            return '-';
        }
        $ms = (int) round($ms);
        if ($ms < 1000) {
            return $ms.' ms';
        }
        if ($ms < 60_000) {
            return number_format($ms / 1000, 1, '.', '').' s';
        }
        $seconds = intdiv($ms, 1000);

        return \sprintf('%d min %d s', intdiv($seconds, 60), $seconds % 60);
    }

    public static function mib(int|float|null $bytes): string
    {
        return null === $bytes ? '-' : number_format($bytes / 1_048_576, 1, '.', "'").' MiB';
    }

    public function time(?\DateTimeInterface $time, bool $milliseconds = true): string
    {
        return null === $time ? '-' : \DateTimeImmutable::createFromInterface($time)->setTimezone($this->zone)->format($milliseconds ? 'Y-m-d H:i:s.v' : 'Y-m-d H:i:s');
    }

    /**
     * A time in milliseconds since the epoch (worker registry, transport messages), shown to the second by default.
     */
    public function msTime(?int $ms, bool $milliseconds = false): string
    {
        if (null === $ms) {
            return '-';
        }
        $time = \DateTimeImmutable::createFromFormat('U.v', \sprintf('%d.%03d', intdiv($ms, 1000), $ms % 1000));

        return false === $time ? '-' : $this->time($time, $milliseconds);
    }

    /**
     * Value of a datetime-local field and of the from/until filter parameters (backend time zone).
     */
    public function iso(?\DateTimeInterface $time): string
    {
        return null === $time ? '' : \DateTimeImmutable::createFromInterface($time)->setTimezone($this->zone)->format('Y-m-d\TH:i:s');
    }

    /**
     * An unambiguous point in time for links (UTC with offset): also in the repeated hour of a DST change.
     */
    public static function utc(?\DateTimeInterface $time): string
    {
        return null === $time ? '' : \DateTimeImmutable::createFromInterface($time)->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM);
    }

    /**
     * The value of a datetime-local field for a from/until parameter (a value with offset is shown in local time).
     */
    public function inputTime(mixed $value): string
    {
        if (!\is_string($value) || '' === $value) {
            return '';
        }
        $time = \DateTimeImmutable::createFromFormat(\DATE_ATOM, $value);

        return false === $time ? $value : $this->iso($time);
    }

    public static function rate(?float $rate): string
    {
        return null === $rate ? '-' : number_format($rate * 100, 1, '.', '').' %';
    }

    public static function average(?float $value, int $decimals = 0): string
    {
        return null === $value ? '-' : number_format($value, $decimals, '.', "'");
    }

    public static function shortClass(?string $class): string
    {
        if (null === $class) {
            return '';
        }
        $pos = strrpos($class, '\\');

        return false === $pos ? $class : substr($class, $pos + 1);
    }

    public static function shortId(?string $id): string
    {
        return null === $id ? '' : substr($id, 0, 8);
    }

    /**
     * Formatted JSON with a fixed order of object keys (sorted), independent of the key order of the database; values,
     * types and the order of lists stay as stored [tech-decisions/TD-011].
     */
    public static function json(mixed $value): string
    {
        $json = json_encode(self::sorted($value), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PARTIAL_OUTPUT_ON_ERROR);

        return false === $json ? '' : $json;
    }

    /**
     * The translation of a code (reason, state, action) in the domain VivaceMessengerInsightBundle; an unknown code is shown as is,
     * never as an internal translation key.
     *
     * @param array<string, mixed> $parameters
     */
    public function label(string $prefix, ?string $code, array $parameters = []): string
    {
        if (null === $code || '' === $code) {
            return '-';
        }
        if (null === $this->translator) {
            return $code;
        }
        $key = $prefix.$code;
        $label = $this->translator->trans($key, $parameters, 'VivaceMessengerInsightBundle');

        return $label === $key ? $code : $label;
    }

    private static function sorted(mixed $value): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }
        $value = array_map(self::sorted(...), $value);
        if (!array_is_list($value)) {
            ksort($value, \SORT_STRING);
        }

        return $value;
    }

    public static function badge(string $outcome): string
    {
        return self::BADGES[$outcome] ?? 'text-bg-light';
    }

    public static function icon(string $outcome): string
    {
        return self::ICONS[$outcome] ?? 'fa-question';
    }
}
