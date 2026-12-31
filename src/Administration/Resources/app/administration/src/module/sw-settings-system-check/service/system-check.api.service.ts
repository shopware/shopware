/**
 * @sw-package framework
 */
import type { HttpClient } from 'src/core/factory/http-client.types';
import type { LoginService } from 'src/core/service/login.service';
import ApiService from 'src/core/service/api.service';
import type { SystemCheck, SystemCheckResult } from '../types';

type LatestResults = {
    checks: Omit<SystemCheck, 'result'>[];
    results: SystemCheckResult[];
};

// the API lists the checks and their results separately, a check that never ran has no result
function withResults({ checks, results }: LatestResults): SystemCheck[] {
    return checks.map((check) => ({
        ...check,
        result: results.find((result) => result.name === check.name) ?? null,
    }));
}

/**
 * @private
 */
export default class SystemCheckApiService extends ApiService {
    constructor(httpClient: HttpClient, loginService: LoginService) {
        super(httpClient, loginService, 'system-check', 'application/json');
        this.name = 'systemCheckApiService';
    }

    /**
     * The checks with the given names, or all checks without names, each with its latest result.
     */
    getChecks(names: string[] | null = null): Promise<SystemCheck[]> {
        return this.httpClient
            .get('_info/system-check/latest-results', {
                headers: this.getBasicHeaders(),
                params: names ? { checks: names } : undefined,
            })
            .then((response) => withResults(response.data as LatestResults));
    }

    /**
     * Queues the checks with the given names, or all checks without names. Their results arrive in getChecks() once a
     * worker ran them.
     */
    run(names: string[] | null = null): Promise<void> {
        return this.httpClient
            .post('_action/system-check/run', names ? { checks: names } : undefined, { headers: this.getBasicHeaders() })
            .then(() => undefined);
    }
}
