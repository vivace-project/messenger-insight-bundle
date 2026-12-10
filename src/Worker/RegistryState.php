<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Worker;

/**
 * Reader state of the worker registry. "ok" means: index readable, no currently known
 * incompleteness - never a guarantee that every running worker is listed.
 */
enum RegistryState: string
{
    case Ok = 'ok';
    /** Index readable, a recent index change failed: workers may be missing or already stopped. */
    case Incomplete = 'incomplete';
    /** Index missing (reset, eviction, never created): unknown, not empty. */
    case IndexMissing = 'index_missing';
    /** Cache not readable. */
    case Unavailable = 'unavailable';
}
