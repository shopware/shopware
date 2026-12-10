<?php declare(strict_types=1);

// Emits the `strategy.matrix` object only — `fail-fast` is set statically by the calling
// workflow, because zizmor cannot audit a file whose whole `strategy:` is an expression.
//
// argv[1] is the run profile: '' (PR), 'nightly' or 'release'. Nightly widens the whole matrix,
// release only adds the PHP 8.2 arm.
$profile = $_SERVER['argv'][1] ?? '';
$nightly = $profile === 'nightly';
$release = $profile === 'release';
$major = filter_var($_SERVER['argv'][2] ?? false, \FILTER_VALIDATE_BOOLEAN);

// Integration shards: the paths + the checkout, content and framework batches together cover the whole tests/integration tree.
$integrationTests = [
    ['testsuite' => 'core-checkout-batch1'],
    ['testsuite' => 'core-checkout-batch2'],
    ['testsuite' => 'core-content-batch1'],
    ['testsuite' => 'core-content-batch2'],
    ['testsuite' => 'core-framework-batch1'],
    ['testsuite' => 'core-framework-batch2'],
    ['testsuite' => 'core-framework-batch3'],
    ['path' => 'Storefront'],
    ['path' => '{Administration,Elasticsearch}'],
    ['path' => '{Core/Installer,Core/Maintenance,Core/Service,Core/System}'],
];

if ($major) {
    // Major-flag run: each integration shard once on a single PHP/DB (migration excluded — php.yml already runs it major).
    // 6.8 requires PHP 8.5, which also resolves PHPUnit 13 from the root composer constraint.
    echo \json_encode([
        'test' => $integrationTests,
        'php' => ['8.5'],
        'db' => ['mysql:8.0'],
        'opensearch' => ['opensearchproject/opensearch:3'],
    ], \JSON_THROW_ON_ERROR);

    return;
}

// PHP 8.5 resolves PHPUnit 13 from the root composer constraint; PHP 8.2 keeps PHPUnit 11.
// Pull requests run 8.5 only. The nightly and the release gate add 8.2, the declared floor,
// so no release is tagged without a run on it.
$php = ['8.5'];
$db = ['mysql:8.0'];

if ($nightly || $release) {
    $php = ['8.2', '8.5'];
}

$includes = [
    [
        'test' => ['testsuite' => 'devops'],
        'php' => '8.5',
        'db' => 'mariadb:11',
    ],
];

if ($nightly) {
    // MySQL 8.4 defaults restrict_fk_on_non_standard_key to ON; NonStandardFkGuardTest
    // skips without it. php.yml covers it on PRs with the devops suite on PHPUnit 13.
    $includes[] = [
        'test' => ['testsuite' => 'devops'],
        'php' => '8.2',
        'db' => 'mysql:8.4',
    ];
    // The DB spread runs on PHP 8.2 only and the PHP spread (8.5) on mysql:8.0 only:
    // DB behaviour does not depend on the PHP version, so the full cross product
    // adds jobs but no signal.
    $nightlyDbs = ['mysql:9.7', 'mariadb:11', 'mariadb:12.3', 'quay.io/mariadb-foundation/mariadb-devel:verylatest'];
    foreach ($nightlyDbs as $nightlyDb) {
        foreach (array_merge($integrationTests, [['testsuite' => 'migration']]) as $test) {
            $includes[] = [
                'test' => $test,
                'php' => '8.2',
                'db' => $nightlyDb,
                'opensearch' => 'opensearchproject/opensearch:3',
            ];
        }
    }
} else {
    // Covered by the nightly DB spread above; PR/release runs need the explicit lane.
    $includes[] = [
        'test' => ['testsuite' => 'migration'],
        'php' => '8.5',
        'db' => 'mariadb:11',
    ];
}

$matrix = [
    'test' => array_merge($integrationTests, [
        ['testsuite' => 'migration'],
    ]),
    'php' => $php,
    'db' => $db,
    'opensearch' => ['opensearchproject/opensearch:3'],
    'include' => $includes,
];

if ($nightly) {
    $matrix['include'][] = [
        'test' => ['path' => '{Administration,Elasticsearch}'],
        'php' => '8.4',
        'db' => 'mysql:8.0',
        'opensearch' => 'opensearchproject/opensearch:2',
    ];
    /** @deprecated tag:v6.8.0 - Support for OpenSearch 1 will be removed in v6.8.0 (update the docs as well!) */
    $matrix['include'][] = [
        'test' => ['path' => '{Administration,Elasticsearch}'],
        'php' => '8.4',
        'db' => 'mysql:8.0',
        'opensearch' => 'opensearchproject/opensearch:1',
    ];
}

echo \json_encode($matrix, \JSON_THROW_ON_ERROR);
