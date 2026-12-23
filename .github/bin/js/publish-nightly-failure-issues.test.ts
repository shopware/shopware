import { describe, it } from 'node:test';
import assert from 'node:assert/strict';

import { findTrackedIssue, pickIntakeOption } from './publish-nightly-failure-issues.ts';

const CONTENT = {
    issueTitle: '[nightly] Nightly 6.6.x test failures: domain/checkout',
    issueMarker: '<!-- nightly-phpunit-failures:domain/checkout -->',
    issueBody: '',
    commentBody: '',
    label: 'domain/checkout',
};

function issue(number: number, title: string, body: string | null) {
    return { number, node_id: `I_${number}`, title, body };
}

describe('findTrackedIssue', () => {
    it('returns the open issue that has both the title and the marker', () => {
        const tracked = issue(2, CONTENT.issueTitle, `${CONTENT.issueMarker}\nfailing tests`);

        assert.equal(findTrackedIssue([issue(1, 'Unrelated', 'body'), tracked], CONTENT), tracked);
    });

    it('ignores an issue whose title matches but whose body lacks the marker', () => {
        assert.equal(findTrackedIssue([issue(1, CONTENT.issueTitle, 'copied title, no marker')], CONTENT), undefined);
    });

    it('ignores an issue whose body has the marker but whose title differs', () => {
        const renamed = issue(1, '[nightly] Nightly test failures: domain/checkout', CONTENT.issueMarker);

        assert.equal(findTrackedIssue([renamed], CONTENT), undefined);
    });

    it('ignores an issue without a body', () => {
        assert.equal(findTrackedIssue([issue(1, CONTENT.issueTitle, null)], CONTENT), undefined);
    });
});

describe('pickIntakeOption', () => {
    it('prefers a refine column over a triage column', () => {
        const options = [
            { id: '1', name: 'Todo' },
            { id: '2', name: 'Triage' },
            { id: '3', name: 'Needs refinement' },
        ];

        assert.deepEqual(pickIntakeOption(options), { id: '3', name: 'Needs refinement' });
    });

    it('takes a triage column when no refine column exists', () => {
        const options = [
            { id: '1', name: 'Todo' },
            { id: '2', name: 'In triage' },
        ];

        assert.deepEqual(pickIntakeOption(options), { id: '2', name: 'In triage' });
    });

    it('falls back to the leftmost option', () => {
        const options = [
            { id: '1', name: 'Backlog' },
            { id: '2', name: 'Done' },
        ];

        assert.deepEqual(pickIntakeOption(options), { id: '1', name: 'Backlog' });
    });

    it('returns nothing for a board without options', () => {
        assert.equal(pickIntakeOption([]), undefined);
    });
});
