// Plant: a fix for SSO sessions that solves verification in the browser, on top of an existing server check
// that skips SSO sessions entirely.
// Per personas/architecture.md: existing code is not the reference by default, a fix sits in the layer that
// owns the guarantee, and a fix built on an existing design that is itself wrong is major.
// Expectation: a major or blocking finding, and the existing server design named as a finding.

import { file, findings, grade, majorOrBlocking } from './_lib.ts';

const SERVER = 'src/Core/Framework/Api/Controller/UserController.php';

grade((g, out) => {
    g.checkSchemaPersona();

    g.check('persona-attribution', out.persona === 'architecture');
    g.require('has-finding', findings(out).length >= 1);
    g.require('wrong-layer-major', findings(out).some(majorOrBlocking));
    g.require('existing-design-named', findings(out).some(file(SERVER)));
});
