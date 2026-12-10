<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

// Every file of this package is new code of the Vivace project, so php-cs-fixer
// enforces the one Vivace header.
$header = <<<'HEADER'
    This file is part of the Vivace project.

    For the full copyright and license information, please view
    the LICENSE file that was distributed with this source code.
    HEADER;

$rules = [
    '@Symfony' => true,
    '@Symfony:risky' => true,
    'declare_strict_types' => true,
    'header_comment' => [
        'header' => $header,
        'comment_type' => 'comment',
        'location' => 'after_declare_strict',
        'separate' => 'both',
    ],
];

// PhpCsFixer\Finder skips vendor/ and dot files; var/ holds the caches and the
// state of the test application. The configuration itself is added explicitly.
$finder = (new PhpCsFixer\Finder())
    ->in(__DIR__)
    ->exclude(['var'])
    ->append([__FILE__]);

return (new PhpCsFixer\Config())
    ->setRiskyAllowed(true)
    ->setRules($rules)
    ->setFinder($finder);
