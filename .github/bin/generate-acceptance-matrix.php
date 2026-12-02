<?php declare(strict_types=1);

$php = ['8.5'];

// Emits the `strategy.matrix` object only — `fail-fast` is set statically by the calling
// workflow, because zizmor cannot audit a file whose whole `strategy:` is an expression.
//
// argv[1] is the run profile: '' (PR), 'nightly' or 'release' (patch release gate).
$mode = \strtolower($_SERVER['argv'][1] ?? '');
$nightly = $mode === 'nightly';
$major = \strtolower($_SERVER['argv'][2] ?? '') === 'true';

// Controls which "major" variants end up in the matrix:
//   ''        -> default behaviour (both non-major and major when applicable)
//   'exclude' -> only non-major variants (used by the regular nightly)
//   'only'    -> only major variants (used by the dedicated major nightly)
$majorFilter = \strtolower($_SERVER['argv'][3] ?? '');

$majorVariants = ($major || $nightly) ? ['', 'major'] : [''];
if ($majorFilter === 'exclude') {
    $majorVariants = [''];
} elseif ($majorFilter === 'only') {
    $majorVariants = ['major'];
}

$matrix = [
    'name' => ['Platform'],
    'major' => $majorVariants,
    'php-version' => $php,
    'shard' => ['1', '2', '3'],
    'shard-count' => [3],
    'no-currents' => [!($nightly && $majorVariants === [''])],
    'include' => [],
];

// The install test is not a major test, so it only belongs to the non-major run.
if ($majorFilter !== 'only') {
    $matrix['include'][] = [
        'name' => 'Install',
        'php-version' => '8.5',
        'shard' => 1,
        'shard-count' => 1,
        'no-currents' => !$nightly,
    ];
}

echo \json_encode($matrix, \JSON_THROW_ON_ERROR);
