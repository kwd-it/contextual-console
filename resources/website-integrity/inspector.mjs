// Contextual Console website integrity inspector.
//
// Reads one JSON job from stdin, renders each page in a fresh, isolated browser context and writes
// one JSON line per page to stdout, then a final "done" line. Pages are untrusted: every request is
// routed through an allowlist (site hosts for all GET requests, script hosts for scripts only),
// non-GET methods are refused, private network addresses are refused unless the job explicitly
// allows them (local fixtures only), and every redirect hop is fetched here and validated before
// the browser may follow it. Nothing is clicked, typed or submitted.
//
// Exit codes: 0 when the batch ran (individual pages may still have failed), 2 for an invalid job,
// 3 when the browser could not be launched.

import { createHash } from 'node:crypto';
import dns from 'node:dns/promises';
import net from 'node:net';
import process from 'node:process';

const MAX_STDIN_BYTES = 1024 * 1024;
const BLOCKED_RESOURCE_TYPES = new Set(['image', 'media', 'font', 'manifest', 'texttrack', 'eventsource', 'websocket', 'ping', 'other']);

function emit(line) {
    process.stdout.write(JSON.stringify(line) + '\n');
}

function fail(code, type, message) {
    emit({ type: 'fatal', error: type, message: String(message).slice(0, 500) });
    process.exit(code);
}

async function readJob() {
    const chunks = [];
    let size = 0;
    for await (const chunk of process.stdin) {
        size += chunk.length;
        if (size > MAX_STDIN_BYTES) {
            fail(2, 'invalid_job', 'Job exceeds the maximum size.');
        }
        chunks.push(chunk);
    }
    try {
        return JSON.parse(Buffer.concat(chunks).toString('utf8'));
    } catch (error) {
        fail(2, 'invalid_job', 'Job is not valid JSON.');
    }
}

function positiveInt(value, fallback, max) {
    const n = Number.parseInt(value, 10);
    if (!Number.isFinite(n) || n <= 0) {
        return fallback;
    }
    return Math.min(n, max);
}

function lowerList(value) {
    return Array.isArray(value) ? value.filter((v) => typeof v === 'string' && v.trim() !== '').map((v) => v.trim().toLowerCase()) : [];
}

const privateRanges = new net.BlockList();
for (const [address, prefix] of [
    ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8], ['169.254.0.0', 16],
    ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24], ['192.168.0.0', 16], ['198.18.0.0', 15],
    ['198.51.100.0', 24], ['203.0.113.0', 24], ['224.0.0.0', 4], ['240.0.0.0', 4],
]) {
    privateRanges.addSubnet(address, prefix, 'ipv4');
}
for (const [address, prefix] of [
    ['::', 128], ['::1', 128], ['fc00::', 7], ['fe80::', 10], ['ff00::', 8], ['2001:db8::', 32], ['64:ff9b::', 96], ['100::', 64],
]) {
    privateRanges.addSubnet(address, prefix, 'ipv6');
}

function isPrivateAddress(address) {
    const family = net.isIP(address);
    if (family === 4) {
        return privateRanges.check(address, 'ipv4');
    }
    if (family === 6) {
        const mapped = address.toLowerCase().match(/^::ffff:(\d+\.\d+\.\d+\.\d+)$/);
        if (mapped) {
            return privateRanges.check(mapped[1], 'ipv4');
        }
        return privateRanges.check(address, 'ipv6');
    }
    return true;
}

function createPolicy(job) {
    const siteHosts = new Set(lowerList(job.allowed_hosts));
    const scriptHosts = new Set(lowerList(job.allowed_script_hosts));
    const blockedPatterns = lowerList(job.blocked_url_patterns);
    const allowPrivate = job.allow_private_network === true;
    const resolved = new Map();

    async function networkAllowed(hostname) {
        if (allowPrivate) {
            return true;
        }
        const host = hostname.replace(/^\[|\]$/g, '');
        if (net.isIP(host)) {
            return !isPrivateAddress(host);
        }
        if (!resolved.has(host)) {
            resolved.set(host, dns.lookup(host, { all: true, verbatim: true })
                .then((addresses) => addresses.length > 0 && addresses.every((a) => !isPrivateAddress(a.address)))
                .catch(() => false));
        }
        return resolved.get(host);
    }

    // Returns null when the URL may be requested, otherwise the reason it is refused.
    async function refuse(rawUrl, resourceType, method) {
        let url;
        try {
            url = new URL(rawUrl);
        } catch {
            return 'invalid_url';
        }
        if (url.protocol !== 'http:' && url.protocol !== 'https:') {
            return 'scheme';
        }
        if (url.username !== '' || url.password !== '') {
            return 'credentials_in_url';
        }
        if (method !== 'GET' && method !== 'HEAD') {
            return 'method';
        }
        const host = url.hostname.toLowerCase();
        const siteHost = siteHosts.has(host);
        const scriptHost = scriptHosts.has(host) && resourceType === 'script';
        if (!siteHost && !scriptHost) {
            return 'host';
        }
        if (BLOCKED_RESOURCE_TYPES.has(resourceType)) {
            return 'resource_type';
        }
        const lowered = rawUrl.toLowerCase();
        if (blockedPatterns.some((pattern) => lowered.includes(pattern))) {
            return 'pattern';
        }
        if (!(await networkAllowed(host))) {
            return 'private_network';
        }
        return null;
    }

    return { refuse, siteHosts, scriptHosts };
}

function hostOf(rawUrl) {
    try {
        return new URL(rawUrl).hostname.toLowerCase();
    } catch {
        return 'invalid';
    }
}

function sha256(text) {
    return createHash('sha256').update(text, 'utf8').digest('hex');
}

async function inspectPage(browser, job, policy, spec) {
    const started = Date.now();
    const navigationTimeout = positiveInt(job.navigation_timeout_ms, 30000, 120000);
    const settleTimeout = positiveInt(job.settle_timeout_ms, 8000, 60000);
    const stableWindow = positiveInt(job.stable_window_ms, 1500, 15000);
    const maxHtmlBytes = positiveInt(job.max_html_bytes, 3_000_000, 10_000_000);
    const maxBlockBytes = positiveInt(job.max_block_bytes, 65536, 1_000_000);
    const maxBlocks = positiveInt(job.max_blocks, 30, 200);
    const maxMatches = positiveInt(job.max_matches, 5, 50);
    const requiredScripts = Array.isArray(job.required_script_prefixes) ? job.required_script_prefixes.filter((p) => typeof p === 'string' && p !== '') : [];

    const result = {
        type: 'page',
        key: spec.key,
        url: spec.url,
        final_url: null,
        status: null,
        outcome: 'failed',
        failure: null,
        redirects: [],
        settled: false,
        original: null,
        rendered: null,
        required_scripts: requiredScripts.map((prefix) => ({ prefix, loaded: false, status: null })),
        blocked: { count: 0, by_reason: {}, hosts: {} },
        failed_requests: 0,
        console_errors: 0,
        page_errors: 0,
        timings: {},
    };

    const pageRefusal = await policy.refuse(spec.url, 'document', 'GET');
    if (pageRefusal !== null) {
        result.failure = { type: 'blocked', message: `Page URL refused (${pageRefusal}).` };
        return result;
    }

    const context = await browser.newContext({
        viewport: { width: 1366, height: 900 },
        userAgent: typeof job.user_agent === 'string' && job.user_agent !== '' ? job.user_agent : undefined,
        javaScriptEnabled: true,
        acceptDownloads: false,
        serviceWorkers: 'block',
        bypassCSP: false,
        ignoreHTTPSErrors: false,
        permissions: [],
        locale: 'en-GB',
        timezoneId: 'Europe/London',
    });

    const page = await context.newPage();
    let originalHtml = null;
    let inflight = 0;

    const noteBlocked = (reason, url) => {
        result.blocked.count += 1;
        result.blocked.by_reason[reason] = (result.blocked.by_reason[reason] || 0) + 1;
        const host = hostOf(url);
        result.blocked.hosts[host] = (result.blocked.hosts[host] || 0) + 1;
    };

    await context.routeWebSocket(/.*/, (ws) => {
        noteBlocked('websocket', ws.url());
        ws.close();
    });

    // Every request is fetched here with redirects disabled, so each hop is validated before it is
    // requested. Playwright does not route the request that follows a fulfilled redirect, so the
    // browser is never handed a redirect: a main-frame redirect ends this navigation and the page is
    // navigated again (routed) to the validated target; a subresource redirect is followed here.
    let pendingRedirect = null;
    const redirectLocation = (response, url) => {
        const location = response.headers()['location'];
        if (!location) {
            return null;
        }
        try {
            return new URL(location, url).toString();
        } catch {
            return null;
        }
    };

    await context.route('**/*', async (route, request) => {
        const url = request.url();
        const type = request.resourceType();
        const isDocument = request.isNavigationRequest();
        const isMainDocument = isDocument && request.frame() === page.mainFrame();
        if (isDocument && !isMainDocument) {
            noteBlocked('subframe', url);
            return route.abort('blockedbyclient');
        }
        const reason = await policy.refuse(url, isDocument ? 'document' : type, request.method());
        if (reason !== null) {
            noteBlocked(reason, url);
            return route.abort('blockedbyclient');
        }
        let response;
        try {
            response = await route.fetch({ maxRedirects: 0, timeout: navigationTimeout });
        } catch (error) {
            result.failed_requests += 1;
            return route.abort('failed');
        }
        let status = response.status();
        let finalUrl = url;

        if (status >= 300 && status < 400 && isMainDocument) {
            const target = redirectLocation(response, url);
            const targetReason = target === null ? 'redirect_without_location' : await policy.refuse(target, 'document', 'GET');
            result.redirects.push({ from: url, to: target, status, allowed: targetReason === null });
            if (targetReason !== null) {
                noteBlocked('redirect_' + targetReason, target ?? url);
            } else {
                pendingRedirect = target;
                // ERR_ABORTED ends the navigation without committing an error page.
                return route.abort('aborted');
            }
            return route.abort('blockedbyclient');
        }

        for (let hop = 0; status >= 300 && status < 400; hop++) {
            const target = redirectLocation(response, finalUrl);
            const targetReason = hop >= 3 ? 'redirect_limit' : (target === null ? 'redirect_without_location' : await policy.refuse(target, type, 'GET'));
            if (targetReason !== null) {
                noteBlocked('redirect_' + targetReason, target ?? finalUrl);
                return route.abort('blockedbyclient');
            }
            try {
                response = await context.request.get(target, { headers: request.headers(), maxRedirects: 0, timeout: navigationTimeout, failOnStatusCode: false });
            } catch (error) {
                result.failed_requests += 1;
                return route.abort('failed');
            }
            status = response.status();
            finalUrl = target;
        }

        if (isMainDocument) {
            const body = await response.body();
            originalHtml = body.length > maxHtmlBytes ? null : body.toString('utf8');
            result.original_bytes = body.length;
        }
        for (const entry of result.required_scripts) {
            if (url.startsWith(entry.prefix) || finalUrl.startsWith(entry.prefix)) {
                entry.status = status;
                entry.loaded = status >= 200 && status < 300;
            }
        }
        return route.fulfill({ response });
    });

    page.on('request', () => { inflight += 1; });
    page.on('requestfinished', () => { inflight = Math.max(0, inflight - 1); });
    page.on('requestfailed', () => { inflight = Math.max(0, inflight - 1); });
    page.on('console', (message) => { if (message.type() === 'error') { result.console_errors += 1; } });
    page.on('pageerror', () => { result.page_errors += 1; });
    page.on('dialog', (dialog) => dialog.dismiss().catch(() => {}));

    const selectors = spec.selectors && typeof spec.selectors === 'object' ? spec.selectors : {};

    const snapshot = () => page.evaluate(({ selectors, maxMatches, maxBlockBytes, maxBlocks }) => {
        const isLd = (script) => (script.getAttribute('type') || '').trim().toLowerCase().startsWith('application/ld+json');
        const allBlocks = [...document.querySelectorAll('script')].filter(isLd);
        const blocks = allBlocks.slice(0, maxBlocks).map((s) => {
            const text = s.textContent || '';
            return { text: text.length > maxBlockBytes ? null : text, bytes: text.length, truncated: text.length > maxBlockBytes, in_head: s.closest('head') !== null };
        });
        const extracts = {};
        for (const [name, selector] of Object.entries(selectors)) {
            if (typeof selector !== 'string' || selector.trim() === '') {
                continue;
            }
            try {
                const all = [...document.querySelectorAll(selector)];
                extracts[name] = {
                    selector,
                    total: all.length,
                    matches: all.slice(0, maxMatches).map((el) => {
                        const text = (el.innerText || el.textContent || '').replace(/\s+/g, ' ').trim();
                        return {
                            text: text.slice(0, 500),
                            clipped: text.length > 500,
                            visible: typeof el.checkVisibility === 'function' ? el.checkVisibility({ visibilityProperty: true, opacityProperty: true }) : true,
                        };
                    }),
                };
            } catch (error) {
                extracts[name] = { selector, total: 0, matches: [], invalid: true };
            }
        }
        const canonical = document.querySelector('link[rel~="canonical" i]');
        const robots = document.querySelector('meta[name="robots" i]');
        return {
            jsonld: blocks,
            jsonld_total: allBlocks.length,
            extracts,
            meta: {
                title: (document.title || '').slice(0, 300),
                canonical: canonical ? canonical.getAttribute('href') : null,
                robots: robots ? robots.getAttribute('content') : null,
            },
        };
    }, { selectors, maxMatches, maxBlockBytes, maxBlocks });

    try {
        const navStart = Date.now();
        let response = null;
        let target = spec.url;
        for (let hop = 0; ; hop++) {
            pendingRedirect = null;
            try {
                response = await page.goto(target, { waitUntil: 'load', timeout: navigationTimeout });
                break;
            } catch (error) {
                if (pendingRedirect === null) {
                    throw error;
                }
                if (hop >= 5) {
                    result.failure = { type: 'redirect_blocked', message: 'Too many redirects.' };
                    throw error;
                }
                target = pendingRedirect;
            }
        }
        result.timings.navigation_ms = Date.now() - navStart;
        result.status = response ? response.status() : null;
        result.final_url = page.url();

        if (response === null) {
            result.failure = { type: 'no_response', message: 'The page produced no response.' };
        } else if (result.status >= 400) {
            result.failure = { type: 'http_error', message: `The page returned HTTP ${result.status}.` };
        }

        const settleStart = Date.now();
        let lastSignature = null;
        let stableSince = Date.now();
        let current = await snapshot();
        while (Date.now() - settleStart < settleTimeout) {
            const signature = sha256(JSON.stringify([current.jsonld, current.extracts]));
            if (signature !== lastSignature) {
                lastSignature = signature;
                stableSince = Date.now();
            } else if (inflight === 0 && Date.now() - stableSince >= stableWindow) {
                result.settled = true;
                break;
            }
            await page.waitForTimeout(250);
            current = await snapshot();
        }
        result.timings.settle_ms = Date.now() - settleStart;

        const renderedHtml = await page.content();
        result.rendered = {
            sha256: sha256(renderedHtml),
            bytes: Buffer.byteLength(renderedHtml, 'utf8'),
            jsonld: current.jsonld,
            jsonld_total: current.jsonld_total,
            extracts: current.extracts,
            meta: current.meta,
        };

        if (originalHtml !== null) {
            // Parse the server response with the browser's own HTML parser; DOMParser never runs scripts.
            const parsed = await page.evaluate(({ html, selectors, maxMatches, maxBlockBytes, maxBlocks }) => {
                const doc = new DOMParser().parseFromString(html, 'text/html');
                const isLd = (script) => (script.getAttribute('type') || '').trim().toLowerCase().startsWith('application/ld+json');
                const allBlocks = [...doc.querySelectorAll('script')].filter(isLd);
                const blocks = allBlocks.slice(0, maxBlocks).map((s) => {
                    const text = s.textContent || '';
                    return { text: text.length > maxBlockBytes ? null : text, bytes: text.length, truncated: text.length > maxBlockBytes, in_head: s.closest('head') !== null };
                });
                const extracts = {};
                for (const [name, selector] of Object.entries(selectors)) {
                    if (typeof selector !== 'string' || selector.trim() === '') {
                        continue;
                    }
                    try {
                        const all = [...doc.querySelectorAll(selector)];
                        extracts[name] = { selector, total: all.length, matches: all.slice(0, maxMatches).map((el) => { const text = (el.textContent || '').replace(/\s+/g, ' ').trim(); return { text: text.slice(0, 500), clipped: text.length > 500, visible: null }; }) };
                    } catch (error) {
                        extracts[name] = { selector, total: 0, matches: [], invalid: true };
                    }
                }
                return { jsonld: blocks, jsonld_total: allBlocks.length, extracts };
            }, { html: originalHtml, selectors, maxMatches, maxBlockBytes, maxBlocks });
            result.original = { sha256: sha256(originalHtml), bytes: Buffer.byteLength(originalHtml, 'utf8'), jsonld: parsed.jsonld, jsonld_total: parsed.jsonld_total, extracts: parsed.extracts };
        } else if (result.original_bytes !== undefined) {
            result.original = { sha256: null, bytes: result.original_bytes, too_large: true, jsonld: [], extracts: {} };
        }

        if (result.failure === null) {
            result.outcome = 'ok';
        }
    } catch (error) {
        const message = String(error && error.message ? error.message : error);
        const blockedRedirect = result.redirects.some((r) => r.allowed === false);
        result.failure = result.failure ?? {
            type: blockedRedirect ? 'redirect_blocked' : (/timeout/i.test(message) ? 'navigation_timeout' : 'navigation_error'),
            message: message.split('\n')[0].slice(0, 300),
        };
        result.final_url = page.url() === 'about:blank' ? null : page.url();
    } finally {
        result.timings.total_ms = Date.now() - started;
        delete result.original_bytes;
        await context.close().catch(() => {});
    }

    return result;
}

async function main() {
    const job = await readJob();
    const probe = job && job.probe === true;
    if (probe) {
        job.pages = [];
    } else if (!job || !Array.isArray(job.pages) || job.pages.length === 0) {
        fail(2, 'invalid_job', 'Job has no pages.');
    }
    const maxPages = positiveInt(job.max_pages, 50, 500);
    if (job.pages.length > maxPages) {
        fail(2, 'invalid_job', `Job has ${job.pages.length} pages; the limit is ${maxPages}.`);
    }

    let chromium;
    try {
        ({ chromium } = await import('playwright-core'));
    } catch (error) {
        fail(3, 'runtime_missing', 'playwright-core is not installed (npm install --omit=dev).');
    }

    const policy = createPolicy(job);
    const siteHostList = [...policy.siteHosts];
    const scriptHostList = [...policy.scriptHosts];
    // Second layer under the request routing: names outside the allowlist do not resolve at all.
    const resolverRules = ['MAP * ~NOTFOUND', ...[...siteHostList, ...scriptHostList].map((h) => `EXCLUDE ${h}`)].join(' , ');

    let browser;
    try {
        browser = await chromium.launch({
            headless: true,
            // Playwright switches the Chromium sandbox off unless this is true. It stays on: if it cannot
            // start (for example restricted user namespaces), launching fails instead of running unsandboxed.
            chromiumSandbox: true,
            executablePath: typeof job.executable_path === 'string' && job.executable_path !== '' ? job.executable_path : undefined,
            args: [
                `--host-resolver-rules=${resolverRules}`,
                '--disable-background-networking',
                '--disable-component-update',
                '--disable-default-apps',
                '--disable-domain-reliability',
                '--disable-sync',
                '--metrics-recording-only',
                '--no-first-run',
                '--no-pings',
                '--mute-audio',
            ],
            timeout: positiveInt(job.launch_timeout_ms, 30000, 120000),
        });
    } catch (error) {
        fail(3, 'browser_launch_failed', String(error && error.message ? error.message : error).split('\n')[0]);
    }

    emit({ type: 'started', browser_version: browser.version(), pages: job.pages.length });

    const pageDelay = Math.min(Math.max(Number.parseInt(job.page_delay_ms, 10) || 0, 0), 60000);
    for (const [index, spec] of job.pages.entries()) {
        if (index > 0 && pageDelay > 0) {
            await new Promise((resolve) => setTimeout(resolve, pageDelay));
        }
        let result;
        try {
            result = await inspectPage(browser, job, policy, spec);
        } catch (error) {
            result = { type: 'page', key: spec.key, url: spec.url, outcome: 'failed', failure: { type: 'inspector_error', message: String(error && error.message ? error.message : error).split('\n')[0].slice(0, 300) } };
        }
        emit(result);
    }

    await browser.close().catch(() => {});
    emit({ type: 'done' });
}

main().catch((error) => fail(1, 'inspector_error', error && error.message ? error.message : error));
