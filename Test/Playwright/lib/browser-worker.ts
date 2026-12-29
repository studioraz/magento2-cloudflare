import { expect, test, type Response } from '@playwright/test';

export type DocumentStatus = 'MISS' | 'HIT' | 'MISS_OR_TRANSITION';

/** Check the Worker itself. A CDN HIT alone cannot establish that the Worker reused a variant. */
export async function workerDocument(response: Response | null, expected: DocumentStatus): Promise<Response> {
    if (!response) throw new Error('Navigation produced no document');
    const headers = await response.allHeaders();
    const worker = headers['x-fpc-cache-status'];
    test.info().annotations.push({
        type: 'worker',
        description: JSON.stringify({
            method: response.request().method(), status: response.status(), worker,
            reason: headers['x-fpc-reason'], cdn: headers['cf-cache-status'], pop: headers['cf-ray']?.split('-').pop(),
        }),
    });
    expect(response.status()).toBe(200);
    if (expected === 'MISS_OR_TRANSITION' && worker === 'UNCACHEABLE') {
        expect(headers['x-fpc-reason']).toBe('transitional-vary');
    } else {
        expect(worker, 'Unexpected Worker cache status').toBe(expected === 'MISS_OR_TRANSITION' ? 'MISS' : expected);
    }
    return response;
}
