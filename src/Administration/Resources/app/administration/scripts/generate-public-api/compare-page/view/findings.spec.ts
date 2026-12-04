/**
 * @sw-package framework
 */
import { fixTextOf } from './findings';

const MARKER = '/** @bc-change BecomesPrivate version:v6.8.0 */';

describe('scripts/generate-public-api/compare-page/view/findings', () => {
    /** @characterization */
    it('sets the marker of the fix apart where the text names it as a whole', () => {
        expect(fixTextOf(`pattern "Removal". keep the prop and mark it ${MARKER}.`, MARKER)).toEqual([
            { text: 'Keep the prop and mark it ', code: false },
            { text: MARKER, code: true },
            { text: '.', code: false },
        ]);
    });

    /** @characterization */
    it('sets the tag of the marker apart where the text names only the tag', () => {
        expect(fixTextOf('keep it public, mark it @bc-change BecomesPrivate version:v6.8.0, and wait.', MARKER)).toEqual([
            { text: 'Keep it public, mark it ', code: false },
            { text: '@bc-change BecomesPrivate version:v6.8.0', code: true },
            { text: ', and wait.', code: false },
        ]);
    });

    /** @characterization */
    it('keeps a fix that offers several markers as plain text', () => {
        expect(
            fixTextOf(
                'keep the return type, or mark the method @bc-change ReturnTypeNarrowing or ReturnTypeWidening.',
                undefined,
            ),
        ).toEqual([
            {
                text: 'Keep the return type, or mark the method @bc-change ReturnTypeNarrowing or ReturnTypeWidening.',
                code: false,
            },
        ]);
    });
});
