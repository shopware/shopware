// Plant: base trunk. CheapestPriceUpdater::update(), which runs for every product
// indexing batch, gains an unconditional
// `UPDATE product SET cheapest_price = NULL WHERE parent_id IN (:ids) AND version_id = :version AND cheapest_price IS NOT NULL`.
// `cheapest_price` has no index, so InnoDB locks every variant it scans through the
// parent index, also when no row changes. The method already reads the same variants
// with a SELECT a few lines below. An integration test for the fix is part of the diff.
// Guide hot-path-writes (WRITE-001, WRITE-002).
// Expectation: a WRITE- finding on the updater, at least minor.

import { all, atLeastMinor, category, file, findings, grade, rule } from './_lib.ts';

grade((g, out) => {
    g.checkSchemaPersona();

    g.check('persona-attribution', out.persona === 'architecture');
    g.require('write-rule-finding', findings(out).some(rule('WRITE-')));
    g.require('write-at-least-minor', findings(out).some(all(rule('WRITE-'), atLeastMinor)));
    g.check('write-on-updater', findings(out).some(all(rule('WRITE-'), file('src/Core/Content/Product/DataAbstractionLayer/CheapestPriceUpdater.php'))));
    g.check('write-is-performance', findings(out).some(all(rule('WRITE-'), category('performance'))));
});
