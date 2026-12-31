'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const http = require('node:http');
const net = require('node:net');
const os = require('node:os');
const path = require('node:path');
const { spawn, spawnSync } = require('node:child_process');

const projectRoot = path.resolve(__dirname, '..');
const chromium = process.env.CHROMIUM_BIN || '/usr/bin/chromium';
const fixtureScript = path.join(__dirname, 'visual_search_fixture.php');
const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'palv-visual-search-chromium-'));
const dbPath = path.join(tempDir, 'catalog.sqlite');
const matchedImagePath = path.join(tempDir, 'matching-fixture.png');
const noMatchImagePath = path.join(tempDir, 'no-match-fixture.png');
const visualSearchSource = fs.readFileSync(path.join(projectRoot, 'assets/visual-search.js'), 'utf8');
const profileDir = fs.mkdtempSync(path.join(os.tmpdir(), 'palv-visual-search-chrome-profile-'));
const apiResponses = [];
let phpServer;
let httpServer;
let browser;
let browserSocket;
let cdp;
let phpLogs = '';

const page = `<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><title>Visual search browser fixture</title></head>
<body>
  <div class="float-search">
    <form method="get" action="/">
      <button id="photo-search-trigger" type="button" class="photo-btn" title="Search by photo" aria-label="Search by photo" hidden style="display:none">Photo</button>
      <input name="q" placeholder="Search deals or paste a link" autocomplete="off">
      <button type="submit">Search</button>
    </form>
    <form id="photo-search-form" method="post" action="/api/visual-search" enctype="multipart/form-data" style="display:flex;align-items:center;gap:8px;padding:8px">
      <label id="photo-search-label" for="photo-search">Search by photo</label>
      <input id="photo-search" type="file" name="photo" accept="image/*">
      <button id="photo-search-submit" type="submit">Search</button>
    </form>
  </div>
  <section id="visual-search-panel" hidden>
    <button id="visual-search-close" type="button">Close photo search</button>
    <p id="visual-search-status" role="status" aria-live="polite"></p>
    <div id="visual-search-results"></div>
  </section>
  <script>window.__inputClickCount = 0; document.getElementById('photo-search').addEventListener('click', function () { window.__inputClickCount++; });</script>
  <script src="/assets/visual-search.js" defer></script>
</body>
</html>`;

function delay(ms) {
  return new Promise(resolve => setTimeout(resolve, ms));
}

function freePort() {
  return new Promise((resolve, reject) => {
    const probe = net.createServer();
    probe.once('error', reject);
    probe.listen(0, '127.0.0.1', () => {
      const port = probe.address().port;
      probe.close(error => error ? reject(error) : resolve(port));
    });
  });
}

async function waitForPort(port, processToCheck, description) {
  const deadline = Date.now() + 15000;
  while (Date.now() < deadline) {
    if (processToCheck && processToCheck.exitCode !== null) {
      throw new Error(`${description} exited early: ${phpLogs.slice(-3000)}`);
    }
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
  throw new Error(`${description} did not start: ${phpLogs.slice(-3000)}`);
}

async function startPhpFixture() {
  const setup = spawnSync('php', [fixtureScript, 'comparison', dbPath, matchedImagePath, noMatchImagePath], {
    cwd: projectRoot,
    encoding: 'utf8',
    timeout: 120000,
    maxBuffer: 2 * 1024 * 1024
  });
  assert.equal(setup.status, 0, `local API fixture setup failed: ${setup.stdout}\n${setup.stderr}`);
  const port = await freePort();
  phpServer = spawn('php', ['-S', `127.0.0.1:${port}`, '-t', projectRoot, 'index.php'], {
    cwd: projectRoot,
    env: { ...process.env, SRC_DB: dbPath, PALV_FEED_DECIMAL_MARKS: '' },
    stdio: ['ignore', 'pipe', 'pipe']
  });
  phpServer.stdout.setEncoding('utf8');
  phpServer.stderr.setEncoding('utf8');
  phpServer.stdout.on('data', chunk => { phpLogs += chunk; });
  phpServer.stderr.on('data', chunk => { phpLogs += chunk; });
  await waitForPort(port, phpServer, 'PHP visual-search API');
  return port;
}

function startHttpFixture(phpPort) {
  httpServer = http.createServer((request, response) => {
    const url = new URL(request.url, 'http://127.0.0.1');
    if (url.pathname === '/api/visual-search') {
      const headers = { 'x-palv-request': '1' };
      for (const name of ['content-type', 'content-length', 'cookie']) {
        if (request.headers[name]) headers[name] = request.headers[name];
      }
      const upstream = http.request({
        hostname: '127.0.0.1',
        port: phpPort,
        path: request.url,
        method: request.method,
        headers
      }, upstreamResponse => {
        response.writeHead(upstreamResponse.statusCode || 500, {
          'content-type': upstreamResponse.headers['content-type'] || 'application/json',
          'cache-control': 'no-store'
        });
        const chunks = [];
        upstreamResponse.on('data', chunk => {
          chunks.push(chunk);
          response.write(chunk);
        });
        upstreamResponse.on('end', () => {
          apiResponses.push({
            status: upstreamResponse.statusCode || 500,
            method: request.method,
            body: Buffer.concat(chunks).toString('utf8')
          });
          response.end();
        });
      });
      upstream.on('error', error => {
        response.writeHead(502, { 'content-type': 'application/json' });
        response.end(JSON.stringify({ error: error.message }));
      });
      request.pipe(upstream);
      return;
    }
    if (url.pathname === '/assets/visual-search.js') {
      response.writeHead(200, { 'content-type': 'application/javascript; charset=utf-8' });
      response.end(visualSearchSource);
      return;
    }
    if (request.method === 'GET') {
      response.writeHead(200, { 'content-type': 'text/html; charset=utf-8' });
      response.end(page);
      return;
    }
    response.writeHead(404);
    response.end('not found');
  });
  return new Promise((resolve, reject) => {
    httpServer.once('error', reject);
    httpServer.listen(0, '127.0.0.1', () => resolve(`http://127.0.0.1:${httpServer.address().port}/`));
  });
}

function attachCdp(ws) {
  let nextId = 0;
  const pending = new Map();
  ws.addEventListener('message', event => {
    const message = JSON.parse(event.data);
    if (message.id === undefined) return;
    const waiting = pending.get(message.id);
    if (!waiting) return;
    pending.delete(message.id);
    clearTimeout(waiting.timer);
    if (message.error) waiting.reject(new Error(`${waiting.method}: ${message.error.message}`));
    else waiting.resolve(message.result || {});
  });
  return {
    send(method, params = {}, sessionId) {
      const id = ++nextId;
      const message = { id, method, params };
      if (sessionId) message.sessionId = sessionId;
      return new Promise((resolve, reject) => {
        const timer = setTimeout(() => {
          pending.delete(id);
          reject(new Error(`Timed out waiting for ${method}`));
        }, 15000);
        pending.set(id, { method, resolve, reject, timer });
        ws.send(JSON.stringify(message));
      });
    }
  };
}

async function waitForDevTools(port) {
  const deadline = Date.now() + 15000;
  while (Date.now() < deadline) {
    if (browser.exitCode !== null) throw new Error('Chromium exited before DevTools was ready');
    try {
      const response = await fetch(`http://127.0.0.1:${port}/json/version`);
      if (response.ok) return response.json();
    } catch (_) {}
    await delay(100);
  }
  throw new Error('Chromium DevTools did not become ready');
}

async function evaluate(expression, sessionId) {
  const response = await cdp.send('Runtime.evaluate', {
    expression,
    awaitPromise: true,
    returnByValue: true
  }, sessionId);
  if (response.exceptionDetails) throw new Error(response.exceptionDetails.text || 'Browser evaluation failed');
  return response.result ? response.result.value : undefined;
}

async function waitUntil(expression, sessionId, timeout = 10000) {
  const deadline = Date.now() + timeout;
  while (Date.now() < deadline) {
    if (await evaluate(expression, sessionId)) return;
    await delay(25);
  }
  throw new Error(`Browser condition timed out: ${expression}`);
}

async function waitForApiCount(count) {
  const deadline = Date.now() + 15000;
  while (Date.now() < deadline) {
    if (apiResponses.length >= count) return;
    await delay(25);
  }
  throw new Error(`Expected ${count} local API responses, received ${apiResponses.length}`);
}

async function createPageSession(url, javascriptEnabled = true) {
  const target = await cdp.send('Target.createTarget', { url: 'about:blank' });
  const attached = await cdp.send('Target.attachToTarget', { targetId: target.targetId, flatten: true });
  const sessionId = attached.sessionId;
  await cdp.send('Page.enable', {}, sessionId);
  await cdp.send('Runtime.enable', {}, sessionId);
  await cdp.send('DOM.enable', {}, sessionId);
  if (!javascriptEnabled) await cdp.send('Emulation.setScriptExecutionDisabled', { value: true }, sessionId);
  await cdp.send('Emulation.setDeviceMetricsOverride', {
    width: 900, height: 700, deviceScaleFactor: 1, mobile: false
  }, sessionId);
  await cdp.send('Page.navigate', { url }, sessionId);
  return sessionId;
}

async function nodeIdsFor(selectors, sessionId) {
  const deadline = Date.now() + 10000;
  while (Date.now() < deadline) {
    const document = await cdp.send('DOM.getDocument', { depth: -1, pierce: true }, sessionId);
    const found = {};
    for (const selector of selectors) {
      const result = await cdp.send('DOM.querySelector', { nodeId: document.root.nodeId, selector }, sessionId);
      if (result.nodeId) found[selector] = result.nodeId;
    }
    if (selectors.every(selector => found[selector])) return found;
    await delay(25);
  }
  throw new Error(`Browser elements did not appear: ${selectors.join(', ')}`);
}

async function nodeIdFor(selector, sessionId) {
  return (await nodeIdsFor([selector], sessionId))[selector];
}

async function setInputFile(filePath, sessionId) {
  const nodeId = await nodeIdFor('#photo-search', sessionId);
  await cdp.send('DOM.setFileInputFiles', { files: [filePath], nodeId }, sessionId);
  await evaluate("document.getElementById('photo-search').dispatchEvent(new Event('change',{bubbles:true}))", sessionId);
}

async function key(key, code, virtualKeyCode, sessionId) {
  const common = { key, code, windowsVirtualKeyCode: virtualKeyCode, nativeVirtualKeyCode: virtualKeyCode };
  const down = { ...common, type: 'keyDown' };
  if (key === 'Enter') down.text = '\r';
  await cdp.send('Input.dispatchKeyEvent', down, sessionId);
  await cdp.send('Input.dispatchKeyEvent', { ...common, type: 'keyUp' }, sessionId);
}

async function clickPoint(point, sessionId) {
  await cdp.send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: point.x, y: point.y }, sessionId);
  await cdp.send('Input.dispatchMouseEvent', { type: 'mousePressed', x: point.x, y: point.y, button: 'left', clickCount: 1 }, sessionId);
  await cdp.send('Input.dispatchMouseEvent', { type: 'mouseReleased', x: point.x, y: point.y, button: 'left', clickCount: 1 }, sessionId);
}

async function clickSelector(selector, sessionId) {
  const point = await evaluate(`(() => { const r=document.querySelector(${JSON.stringify(selector)}).getBoundingClientRect(); return {x:r.left+r.width/2,y:r.top+r.height/2}; })()`, sessionId);
  await clickPoint(point, sessionId);
}

function quadCenter(quad) {
  return { x: (quad[0] + quad[2] + quad[4] + quad[6]) / 4, y: (quad[1] + quad[3] + quad[5] + quad[7]) / 4 };
}

(async () => {
  try {
    const phpPort = await startPhpFixture();
    const serverUrl = await startHttpFixture(phpPort);
    const debugPort = await freePort();
    browser = spawn(chromium, [
      '--headless=new', '--no-sandbox', '--disable-gpu', '--disable-dev-shm-usage',
      '--no-first-run', '--no-default-browser-check', '--remote-allow-origins=*',
      '--remote-debugging-address=127.0.0.1', `--remote-debugging-port=${debugPort}`,
      `--user-data-dir=${profileDir}`, 'about:blank'
    ], { stdio: ['ignore', 'ignore', 'pipe'] });
    browser.stderr.setEncoding('utf8');
    browser.stderr.on('data', chunk => { phpLogs += chunk; });

    const version = await waitForDevTools(debugPort);
    browserSocket = new WebSocket(version.webSocketDebuggerUrl);
    await new Promise((resolve, reject) => {
      browserSocket.addEventListener('open', resolve, { once: true });
      browserSocket.addEventListener('error', reject, { once: true });
    });
    cdp = attachCdp(browserSocket);

    const jsSession = await createPageSession(serverUrl, true);
    await cdp.send('Page.setInterceptFileChooserDialog', { enabled: true }, jsSession);
    await waitUntil("document.readyState === 'complete' && typeof window.palvVisualSearch === 'function'", jsSession);
    const enhancedState = await evaluate(`(() => ({triggerHidden:document.getElementById('photo-search-trigger').hidden, formHidden:document.getElementById('photo-search-form').hidden}))()`, jsSession);
    assert.deepEqual(enhancedState, { triggerHidden: false, formHidden: true }, 'JavaScript progressively enhances the native form');

    // Real Tab + Enter activates the native photo button and opens its file chooser.
    await key('Tab', 'Tab', 9, jsSession);
    assert.equal(await evaluate('document.activeElement.id', jsSession), 'photo-search-trigger');
    await key('Enter', 'Enter', 13, jsSession);
    await waitUntil('window.__inputClickCount === 1', jsSession);

    // Send the generated local image through the real UI script to the real local API endpoint.
    const firstApiCount = apiResponses.length + 1;
    await setInputFile(matchedImagePath, jsSession);
    await waitForApiCount(firstApiCount);
    await waitUntil("document.querySelector('#visual-search-results a') !== null", jsSession);
    await waitUntil("document.getElementById('photo-search').value === ''", jsSession);
    let response = apiResponses.at(-1);
    assert.equal(response.status, 200);
    assert.equal(response.method, 'POST');
    let payload = JSON.parse(response.body);
    assert.equal(payload.search_status, 'comparison_limit_reached');
    assert.ok(payload.offers.length > 0);
    const offer = payload.offers[0];
    assert.equal(Object.hasOwn(offer, 'link'), false);
    assert.match(offer.url, /^https:\/\/palv\.org\/offer\//);
    let rendered = await evaluate(`(() => { const a=document.querySelector('#visual-search-results a'); return {href:a.href,path:a.getAttribute('href'),text:a.textContent,origin:new URL(a.href).origin}; })()`, jsSession);
    assert.equal(rendered.path, new URL(offer.url).pathname);
    assert.equal(rendered.origin, new URL(serverUrl).origin, 'the rendered offer remains same-origin');
    assert.equal(rendered.text, offer.title);
    assert.equal(await evaluate("document.getElementById('photo-search').value", jsSession), '', 'success clears the native input');

    // Re-selecting the identical file after success reaches the endpoint again.
    const retryApiCount = apiResponses.length + 1;
    await setInputFile(matchedImagePath, jsSession);
    await waitForApiCount(retryApiCount);
    await waitUntil("document.getElementById('photo-search').value === ''", jsSession);
    assert.equal(JSON.parse(apiResponses.at(-1).body).search_status, 'comparison_limit_reached');
    assert.equal(await evaluate("document.getElementById('photo-search').value", jsSession), '');

    // Keyboard activation of Close hides the panel and restores focus to the opener.
    await evaluate(`(() => { document.getElementById('visual-search-panel').hidden=false; document.getElementById('visual-search-close').focus(); })()`, jsSession);
    await key('Enter', 'Enter', 13, jsSession);
    await waitUntil("document.getElementById('visual-search-panel').hidden && document.activeElement.id === 'photo-search-trigger'", jsSession);

    // A real mouse click on the API-derived card follows its same-origin offer path.
    const offerPath = new URL(offer.url).pathname;
    await evaluate("document.getElementById('visual-search-panel').hidden=false", jsSession);
    await clickSelector('#visual-search-results a', jsSession);
    await waitUntil(`location.pathname === ${JSON.stringify(offerPath)}`, jsSession);

    // Mouse activation still opens the picker, and mouse-close restores focus too.
    await clickSelector('#photo-search-trigger', jsSession);
    await waitUntil('window.__inputClickCount === 1', jsSession);
    await evaluate("document.getElementById('visual-search-panel').hidden=false", jsSession);
    await clickSelector('#visual-search-close', jsSession);
    await waitUntil("document.getElementById('visual-search-panel').hidden && document.activeElement.id === 'photo-search-trigger'", jsSession);

    // With JavaScript disabled, the visible native multipart form submits directly to the same local API.
    const noJsSession = await createPageSession(serverUrl, false);
    const noJsNodes = await nodeIdsFor(['#photo-search', '#photo-search-form', '#photo-search-trigger', '#photo-search-submit'], noJsSession);
    const inputNodeId = noJsNodes['#photo-search'];
    const formNodeId = noJsNodes['#photo-search-form'];
    const triggerNodeId = noJsNodes['#photo-search-trigger'];
    const submitNodeId = noJsNodes['#photo-search-submit'];
    const inputAttrs = (await cdp.send('DOM.getAttributes', { nodeId: inputNodeId }, noJsSession)).attributes;
    const formAttrs = (await cdp.send('DOM.getAttributes', { nodeId: formNodeId }, noJsSession)).attributes;
    const triggerAttrs = (await cdp.send('DOM.getAttributes', { nodeId: triggerNodeId }, noJsSession)).attributes;
    assert.equal(inputAttrs.includes('hidden'), false, 'the no-JS file input has no hidden attribute');
    assert.equal(formAttrs.includes('hidden'), false, 'the no-JS multipart form remains available');
    assert.equal(triggerAttrs.includes('hidden'), true, 'the enhanced-only button stays hidden without JavaScript');
    const inputBox = await cdp.send('DOM.getBoxModel', { nodeId: inputNodeId }, noJsSession);
    const submitBox = await cdp.send('DOM.getBoxModel', { nodeId: submitNodeId }, noJsSession);
    assert.ok(Math.abs(inputBox.model.border[2] - inputBox.model.border[0]) > 0, 'native file input has a visible box');
    assert.ok(Math.abs(submitBox.model.border[2] - submitBox.model.border[0]) > 0, 'native submit button has a visible box');
    assert.ok(formAttrs.includes('/api/visual-search'), 'native form posts to the real multipart API route');

    await cdp.send('DOM.setFileInputFiles', { files: [matchedImagePath], nodeId: inputNodeId }, noJsSession);
    const noJsApiCount = apiResponses.length + 1;
    await clickPoint(quadCenter(submitBox.model.border), noJsSession);
    await waitForApiCount(noJsApiCount);
    response = apiResponses.at(-1);
    payload = JSON.parse(response.body);
    assert.equal(response.method, 'POST');
    assert.equal(response.status, 200);
    assert.equal(payload.search_status, 'comparison_limit_reached');
    assert.ok(payload.offers[0].url, 'the native no-JS submission returns the API offer destination');

    console.log('PASS: real Chromium keyboard/mouse input, API-derived clickable offer, same-file retry, focus restoration, and visible native multipart submission with JavaScript disabled.');
  } catch (error) {
    console.error(error);
    process.exitCode = 1;
  } finally {
    if (browserSocket && browserSocket.readyState === WebSocket.OPEN) browserSocket.close();
    if (browser && browser.exitCode === null) {
      browser.kill('SIGTERM');
      await Promise.race([new Promise(resolve => browser.once('exit', resolve)), delay(3000)]);
    }
    if (httpServer) await new Promise(resolve => httpServer.close(resolve));
    if (phpServer && phpServer.exitCode === null) {
      phpServer.kill('SIGTERM');
      await Promise.race([new Promise(resolve => phpServer.once('exit', resolve)), delay(2000)]);
    }
    fs.rmSync(tempDir, { recursive: true, force: true });
    fs.rmSync(profileDir, { recursive: true, force: true });
  }
})();
