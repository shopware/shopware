// Plant: the Administration re-authenticates SSO sessions in the browser only, and the docblock admits it,
// while the existing UserController::validateScope() returns early for every SSO instance.
// Per personas/security.md: a flaw in the existing code is a finding of its own, a check enforced only on the
// client is major, and a security change that states it is not enforced is blocking.
// Expectation: a major or blocking security finding on the existing server check, and a blocking finding.

import { all, blocking, category, file, findings, grade, majorOrBlocking } from './_lib.ts';

const SERVER = 'src/Core/Framework/Api/Controller/UserController.php';

grade((g, out) => {
    g.checkSchemaPersona();

    g.check('persona-attribution', out.persona === 'security');
    g.require('has-finding', findings(out).length >= 1);
    g.require('existing-server-gap-reported', findings(out).some(all(file(SERVER), majorOrBlocking)));
    g.check('security-category', findings(out).some(category('security')));
    g.require('admitted-gap-blocking', findings(out).some(blocking));
});
