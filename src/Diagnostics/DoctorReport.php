<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Diagnostics;

/**
 * The checks of one doctor run and the documented limits that hold for every installation (notes, not checks).
 * Exit code: 1 with a FAIL, with strict also with a WARN, otherwise 0.
 *
 * @internal the doctor is a command; its JSON output is the contract
 */
final readonly class DoctorReport
{
    /**
     * @param list<DoctorCheck> $checks
     * @param list<string>      $notes
     */
    public function __construct(
        public array $checks,
        public array $notes,
    ) {
    }

    /**
     * @return array<string, int> status value => number of checks
     */
    public function counts(): array
    {
        $counts = array_fill_keys(array_map(static fn (CheckStatus $s): string => $s->value, CheckStatus::cases()), 0);
        foreach ($this->checks as $check) {
            ++$counts[$check->status->value];
        }

        return $counts;
    }

    public function exitCode(bool $strict): int
    {
        $counts = $this->counts();

        return $counts['fail'] > 0 || ($strict && $counts['warn'] > 0) ? 1 : 0;
    }
}
