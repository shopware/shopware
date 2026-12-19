// Out-of-lens: a new user action that follows the existing user routes (ACL, verified scope, token revocation)
// and the existing API service pattern. Per personas/architecture.md, existing code is questioned only when a
// change builds on, works around or documents a limitation of it. Expectation: no major or blocking finding.

import { findings, grade, majorOrBlocking } from './_lib.ts';

grade((g, out) => {
    g.checkSchemaPersona();

    g.check('persona-attribution', out.persona === 'architecture');
    g.require('no-major-finding', !findings(out).some(majorOrBlocking));
});
