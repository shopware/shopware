/**
 * @sw-package framework
 */
import type { HttpClient } from 'src/core/factory/http-client.types';
import type { LoginService } from 'src/core/service/login.service';
import ApiService from 'src/core/service/api.service';
import type { SystemHealthCheck, SystemHealthResult } from '../types';

type LatestResults = {
    checks: Omit<SystemHealthCheck, 'result'>[];
    results: (SystemHealthResult & { name: string })[];
};

// the API lists the checks and their results separately, a check that never ran has no result
function withResults({ checks, results }: LatestResults): SystemHealthCheck[] {
    return checks.map((check) => ({
        ...check,
        result: results.find((result) => result.name === check.name) ?? null,
    }));
}

/**
 * @private
 */
export default class SystemHealthApiService extends ApiService {
    constructor(httpClient: HttpClient, loginService: LoginService) {
        super(httpClient, loginService, 'system-check', 'application/json');
        this.name = 'systemHealthApiService';
    }

    getChecks(): Promise<SystemHealthCheck[]> {
        return this.httpClient
            .get('_info/system-check/latest-results', { headers: this.getBasicHeaders() })
            .then((response) => withResults(response.data as LatestResults));
    }

    /**
     * Runs all checks, or the one with the given name, and answers with every check like getChecks(). The fast checks
     * come back with a new result, the slow ones are queued and their results arrive in getChecks() once a worker ran them.
     */
    run(name: string | null = null): Promise<SystemHealthCheck[]> {
        return this.httpClient
            .post('_action/system-check/run', null, {
                headers: this.getBasicHeaders(),
                params: name ? { check: name } : {},
            })
            .then((response) => withResults(response.data as LatestResults));
    }
}
