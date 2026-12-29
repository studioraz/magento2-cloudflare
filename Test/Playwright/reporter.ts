import type { Reporter, TestCase, TestResult, FullResult } from '@playwright/test/reporter';
import { mkdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { tmpdir } from 'node:os';

// Keep response bodies, account data, URLs and cookie values out of the report.
export default class WorkerReporter implements Reporter {
    private rows: object[] = [];
    private counts: Record<string, number> = {};

    onTestEnd(test: TestCase, result: TestResult) {
        const project = test.parent.project()?.name;
        const id = test.title.split(' ')[0];
        const status = result.status;
        const skipped = result.annotations.find(a => a.type === 'skip')?.description;
        const reason = skipped?.replace(/https?:\/\/[^\s]+/g, '[URL]').slice(0, 130);
        const observations = result.annotations.filter(a => a.type === 'worker').map(a => JSON.parse(a.description!));
        const source = result.error?.stack?.match(/(specs\/(?:browser|request)\/[\w.-]+\.ts:\d+)/)?.[1];
        this.rows.push({ project, title: test.title, status, source, reason, observations });
        this.counts[status] = (this.counts[status] || 0) + 1;
        console.log(project, id, status, reason || source || '');
    }

    onError(error: { message?: string }) {
        console.error(error.message?.split('\n')[0]);
    }

    onEnd(result: FullResult) {
        const dir = process.env.WORKER_RESULTS_DIR || join(tmpdir(), 'sr-cloudflare-playwright');
        mkdirSync(dir, { recursive: true });
        const file = join(dir, 'results.json');
        writeFileSync(file, JSON.stringify({ status: result.status, counts: this.counts, tests: this.rows }, null, 2));
        console.log(this.counts, file);
    }
}
