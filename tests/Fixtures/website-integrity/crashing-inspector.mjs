// Fake inspector for tests: emits a valid page line for every page, then ends without the "done"
// line. A page key ending in "-crash" makes it exit with code 3, as a crash or kill would.
let input = '';
process.stdin.on('data', (chunk) => { input += chunk; });
process.stdin.on('end', () => {
    const job = JSON.parse(input);
    process.stdout.write(JSON.stringify({ type: 'started', browser_version: 'fake' }) + '\n');
    for (const page of job.pages) {
        process.stdout.write(JSON.stringify({ type: 'page', key: page.key, url: page.url, outcome: 'ok', status: 200, settled: true }) + '\n');
    }
    process.exit(job.pages.some((p) => p.key.endsWith('-crash')) ? 3 : 0);
});
