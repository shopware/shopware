/**
 * @sw-package framework
 */

const { inTemplate, testComponent } = require('./spec-helper');

testComponent('mt-floating-ui', {
    valid: [
        {
            name: '"sw-popover" usage is allowed',
            code: inTemplate('<sw-popover />'),
        },
        {
            name: '"mt-floating-ui" set "isOpened" prop to "true" when not exists to maintain backward compatibility',
            code: inTemplate('<mt-floating-ui :isOpened="true" />'),
        },
        {
            name: '"mt-floating-ui" set "isOpened" prop to "true" when not exists to maintain backward compatibility',
            code: inTemplate('<mt-floating-ui isOpened="true" />'),
        },
        {
            name: '"mt-floating-ui" set "isOpened" prop to "true" when not exists to maintain backward compatibility',
            code: inTemplate('<mt-floating-ui isOpened />'),
        },
    ],
    invalid: [
        {
            name: '"mt-floating-ui" set "isOpened" prop to "true" when not exists to maintain backward compatibility',
            code: inTemplate('<mt-floating-ui />'),
            output: inTemplate('<mt-floating-ui :isOpened="true" />'),
            errors: [
                '[mt-floating-ui] The floating-ui is not opened by default. Please set the "isOpened" prop to "true" to maintain backward compatibility.',
            ],
            checkDisableFix: true,
        },
    ],
});
