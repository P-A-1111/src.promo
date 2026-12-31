'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const net = require('node:net');
const os = require('node:os');
const path = require('node:path');
const { spawn, spawnSync } = require('node:child_process');
const { File } = require('node:buffer');
const vm = require('node:vm');

let document;

class Element {
  constructor(tag = '') {
    this.tagName = tag;
    this.children = [];
    this.hidden = true;
    this.files = [];
    this.listeners = {};
    this.textContent = '';
    this.clickCount = 0;
    this.focusCount = 0;
    this._value = '';
  }
  get value() { return this._value; }
  set value(value) {
    this._value = String(value);
    if (this._value === '') this.files = [];
  }
  addEventListener(name, fn) { this.listeners[name] = fn; }
  appendChild(child) { this.children.push(child); }
  replaceChildren() { this.children = []; }
  click() {
    this.clickCount++;
    if (this.listeners.click) this.listeners.click();
  }
  focus() {
    this.focusCount++;
    document.activeElement = this;
  }
  chooseFile(fakePath, file) {
    this._value = fakePath;
    this.files = [file];
  }
}

const projectRoot = path.resolve(__dirname, '..');
const fixtureScript = path.join(__dirname, 'visual_search_fixture.php');
const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'palv-visual-search-ui-'));
const matchedImagePath = path.join(tempDir, 'matching-fixture.png');
const noMatchImagePath = path.join(tempDir, 'no-match-fixture.png');
const servers = [];
let currentBaseUrl = '';
let currentShipCountry = '';
let failNextRequest = false;
let nextPayloadOverride = null;
const requests = [];
const endpointResponses = [];

function delay(ms) {
  return new Promise(resolve => setTimeout(resolve, ms));
}

function freePort() {
  return new Promise((resolve, reject) => {
    const server = net.createServer();
    server.once('error', reject);
    server.listen(0, '127.0.0.1', () => {
      const port = server.address().port;
      server.close(error => error ? reject(error) : resolve(port));
    });
  });
}

async function waitForServer(child, port, getLogs) {
  const deadline = Date.now() + 10000;
  while (Date.now() < deadline) {
    if (child.exitCode !== null) throw new Error(`PHP fixture server exited early: ${getLogs()}`);
    try {
      await new Promise((resolve, reject) => {
        const socket = net.createConnection({ host: '127.0.0.1', port });
        socket.once('connect', () => { socket.destroy(); resolve(); });
        socket.once('error', reject);
      });
      return;
    } catch (_) {
      await delay(50);
    }
  }
  throw new Error(`PHP fixture server did not start: ${getLogs()}`);
}

async function startFixtureServer(mode) {
  const dbPath = path.join(tempDir, `${mode}.sqlite`);
  const setup = spawnSync('php', [fixtureScript, mode, dbPath, matchedImagePath, noMatchImagePath], {
    cwd: projectRoot,
    encoding: 'utf8',
    timeout: 120000,
    maxBuffer: 2 * 1024 * 1024
  });
  assert.equal(setup.status, 0, `fixture setup failed (${mode}): ${setup.stdout}\n${setup.stderr}`);

  const port = await freePort();
  const child = spawn('php', ['-S', `127.0.0.1:${port}`, '-t', projectRoot, 'index.php'], {
    cwd: projectRoot,
    env: { ...process.env, SRC_DB: dbPath, PALV_FEED_DECIMAL_MARKS: '' },
    stdio: ['ignore', 'pipe', 'pipe']
  });
  let logs = '';
  child.stdout.setEncoding('utf8');
  child.stderr.setEncoding('utf8');
  child.stdout.on('data', chunk => { logs += chunk; });
  child.stderr.on('data', chunk => { logs += chunk; });
  const getLogs = () => logs.slice(-4000);
  const server = {
    child,
    baseUrl: `http://127.0.0.1:${port}`,
    async stop() {
      if (child.exitCode === null) {
        child.kill('SIGTERM');
        await Promise.race([new Promise(resolve => child.once('exit', resolve)), delay(2000)]);
      }
    }
  };
  servers.push(server);
  await waitForServer(child, port, getLogs);
  return server;
}

async function uiFetch(url, options) {
  requests.push({ url, options });
  if (failNextRequest) {
    failNextRequest = false;
    return new Response(JSON.stringify({ error: 'Temporary local failure; retry the same photo.' }), {
      status: 503,
      headers: { 'Content-Type': 'application/json' }
    });
  }
  if (nextPayloadOverride) {
    const payload = nextPayloadOverride;
    nextPayloadOverride = null;
    return new Response(JSON.stringify(payload), { status: 200, headers: { 'Content-Type': 'application/json' } });
  }
  const endpoint = new URL(url, currentBaseUrl);
  if (currentShipCountry) endpoint.searchParams.set('ship_country', currentShipCountry);
  const response = await fetch(endpoint, options);
  const body = await response.clone().json();
  endpointResponses.push({ status: response.status, body, url: endpoint.href });
  return response;
}

const ids = [
  'photo-search', 'photo-search-form', 'photo-search-trigger', 'visual-search-panel',
  'visual-search-status', 'visual-search-results', 'visual-search-close'
];
const nodes = Object.fromEntries(ids.map(id => [id, new Element(id)]));
nodes['photo-search-form'].hidden = false;
document = {
  activeElement: null,
  getElementById: id => nodes[id] || null,
  createElement: tag => new Element(tag)
};
const window = {};
const context = { document, window, FormData, URL, fetch: uiFetch };
vm.runInNewContext(fs.readFileSync(path.join(projectRoot, 'assets/visual-search.js'), 'utf8'), context);

(async () => {
  try {
    assert.equal(nodes['photo-search-form'].hidden, true, 'JavaScript hides the native form only after initialization');
    assert.equal(nodes['photo-search-trigger'].hidden, false, 'JavaScript reveals the enhanced photo button');
    nodes['photo-search-trigger'].click();
    assert.equal(nodes['photo-search'].clickCount, 1, 'the photo button activates the file input');

    const comparisonServer = await startFixtureServer('comparison');
    currentBaseUrl = comparisonServer.baseUrl;
    currentShipCountry = '';
    const sameFile = new File([fs.readFileSync(matchedImagePath)], 'matching-fixture.png', { type: 'image/png' });
    const noMatchFile = new File([fs.readFileSync(noMatchImagePath)], 'no-match-fixture.png', { type: 'image/png' });

    const input = nodes['photo-search'];
    const trigger = nodes['photo-search-trigger'];
    input.chooseFile('C:\\fakepath\\matching-fixture.png', sameFile);
    await window.palvVisualSearch(input);

    let actual = endpointResponses.at(-1);
    assert.equal(actual.status, 200);
    assert.equal(actual.body.method, 'visual-similarity');
    assert.equal(actual.body.search_status, 'comparison_limit_reached');
    assert.equal(actual.body.visual_scan.truncation_reason, 'comparison_limit');
    assert.ok(actual.body.offers.length > 0, 'the fixture endpoint returns a genuine matching catalog offer');
    const apiOffer = actual.body.offers[0];
    assert.equal(typeof apiOffer.url, 'string');
    assert.equal(Object.hasOwn(apiOffer, 'link'), false, 'the fixture response follows the API contract without a link field');
    assert.match(apiOffer.url, /^https:\/\/palv\.org\/(?:[a-z]{2}(?:-[a-z0-9]{2,8})\/)?offer\/\d+-[a-z0-9-]+$/i);
    assert.equal(nodes['visual-search-status'].textContent, actual.body.note);
    assert.equal(nodes['visual-search-panel'].hidden, false);
    assert.equal(nodes['visual-search-results'].children.length, 1);
    const card = nodes['visual-search-results'].children[0];
    const anchor = card.children[0].children[0];
    assert.equal(anchor.tagName, 'a');
    assert.equal(anchor.href, new URL(apiOffer.url).pathname,
      'the card uses the exact API offer path as a same-origin relative destination');
    assert.equal(anchor.textContent, apiOffer.title);
    assert.equal(input.value, '', 'a successful upload clears the file input');
    assert.equal(input.files.length, 0);
    assert.equal(requests[0].options.method, 'POST');
    assert.equal(requests[0].options.headers['X-Palv-Request'], '1');
    assert.equal(requests[0].options.body.get('photo').name, sameFile.name);

    // A duplicate slash must not turn the relative offer destination into a protocol-relative external link.
    nextPayloadOverride = {
      note: 'Malformed path fixture',
      offers: [{ title: 'Unsafe offer', url: 'https://palv.org//evil.example/offer/77-unsafe', price: 1, currency: 'USD' }]
    };
    input.chooseFile('C:\\fakepath\\matching-fixture.png', sameFile);
    await window.palvVisualSearch(input);
    const unsafeHeading = nodes['visual-search-results'].children[0].children[0];
    assert.equal(unsafeHeading.tagName, 'h3');
    assert.equal(unsafeHeading.children.length, 0, 'a non-canonical path is rendered as plain text, not an external link');
    assert.equal(unsafeHeading.textContent, 'Unsafe offer');

    // Keyboard activation of the close button returns focus to the original trigger.
    nodes['visual-search-panel'].hidden = false;
    nodes['visual-search-close'].focus();
    nodes['visual-search-close'].click();
    assert.equal(nodes['visual-search-panel'].hidden, true);
    assert.equal(document.activeElement, trigger);

    // Re-selecting the same file after success sends it again to the local endpoint.
    input.chooseFile('C:\\fakepath\\matching-fixture.png', sameFile);
    await window.palvVisualSearch(input);
    assert.equal(endpointResponses.at(-1).body.search_status, 'comparison_limit_reached');
    assert.equal(input.value, '');

    // A transient HTTP failure clears the control; the identical file can then be retried successfully.
    failNextRequest = true;
    input.chooseFile('C:\\fakepath\\matching-fixture.png', sameFile);
    await window.palvVisualSearch(input);
    assert.equal(nodes['visual-search-status'].textContent, 'Temporary local failure; retry the same photo.');
    assert.equal(input.value, '');
    assert.equal(input.files.length, 0);
    input.chooseFile('C:\\fakepath\\matching-fixture.png', sameFile);
    await window.palvVisualSearch(input);
    assert.equal(endpointResponses.at(-1).body.search_status, 'comparison_limit_reached');
    assert.equal(input.value, '');
    await comparisonServer.stop();

    const completeServer = await startFixtureServer('complete');
    currentBaseUrl = completeServer.baseUrl;
    currentShipCountry = '';
    input.chooseFile('C:\\fakepath\\no-match-fixture.png', noMatchFile);
    await window.palvVisualSearch(input);
    actual = endpointResponses.at(-1);
    assert.equal(actual.status, 200);
    assert.equal(actual.body.search_status, 'no_confident_match');
    assert.equal(actual.body.visual_scan.truncated, false);
    assert.deepEqual(actual.body.offers, []);
    assert.equal(nodes['visual-search-status'].textContent, actual.body.note);
    assert.equal(nodes['visual-search-results'].children.length, 0);
    assert.equal(input.value, '');
    await completeServer.stop();

    const scanLimitServer = await startFixtureServer('scan-limit');
    currentBaseUrl = scanLimitServer.baseUrl;
    currentShipCountry = 'ZZ';
    input.chooseFile('C:\\fakepath\\no-match-fixture.png', noMatchFile);
    await window.palvVisualSearch(input);
    actual = endpointResponses.at(-1);
    assert.equal(actual.status, 200);
    assert.equal(actual.body.search_status, 'incomplete_scan_limit');
    assert.equal(actual.body.visual_scan.truncated, true);
    assert.equal(actual.body.visual_scan.truncation_reason, 'scan_limit');
    assert.deepEqual(actual.body.offers, []);
    assert.equal(nodes['visual-search-status'].textContent, actual.body.note);
    assert.match(actual.body.note, /may exist/i);
    assert.equal(nodes['visual-search-results'].children.length, 0);
    assert.equal(input.value, '');
    await scanLimitServer.stop();

    console.log('PASS: UI consumes real local endpoint responses for matches, complete no-match and scan-limit; offer.url becomes a same-origin path; same-file retry and focus restoration are covered.');
  } finally {
    for (const server of servers) await server.stop();
    fs.rmSync(tempDir, { recursive: true, force: true });
  }
})().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
