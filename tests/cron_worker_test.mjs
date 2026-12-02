import test from 'node:test';
import assert from 'node:assert/strict';
import { createHash, generateKeyPairSync, verify } from 'node:crypto';
import worker from '../cloudflare/src/index.js';
import { signedCall } from '../cloudflare/src/signed-call.mjs';

const { publicKey, privateKey } = generateKeyPairSync('rsa', { modulusLength: 2048 });
const origin = 'https://worker-test.invalid';

function intercept(t) {
  const requests = [];
  t.mock.method(globalThis, 'fetch', async (url, options) => {
    const request = new Request(url, options);
    requests.push(request);
    return Response.json({});
  });
  return requests;
}

async function checkSignature(request, canonical, expectedBody) {
  const body = Buffer.from(await request.arrayBuffer());
  assert.equal(body.toString(), expectedBody);
  const nonce = request.headers.get('x-pawlife-nonce');
  assert.match(nonce, /^[0-9a-f]{32}$/);
  const stamp = request.headers.get('x-pawlife-timestamp');
  assert.ok(Math.abs(Date.now() / 1000 - Number(stamp)) <= 180);
  const payload = [request.method, new URL(request.url).pathname, canonical,
    createHash('sha256').update(body).digest('hex'), stamp, nonce].join('\n');
  const signature = Buffer.from(request.headers.get('x-pawlife-signature'), 'base64url');
  assert.ok(verify('sha256', Buffer.from(payload), publicKey, signature));
  return nonce;
}

test('el cron firma sus cuatro rutas con nonces distintos', async (t) => {
  const requests = intercept(t);
  let scheduled;
  await worker.scheduled({}, {
    API_URL: origin,
    PUSHPOLL_PRIVATE_KEY: privateKey.export({ type: 'pkcs8', format: 'pem' }),
  }, { waitUntil(job) { scheduled = job; } });
  await scheduled;
  assert.deepEqual(requests.map((r) => new URL(r.url).pathname).sort(), [
    '/api/internal/delete-accounts', '/api/internal/inactivity-reminders',
    '/api/internal/process-notification-jobs', '/api/internal/send-reminders',
  ]);
  const nonces = await Promise.all(requests.map((request) => checkSignature(request, '', '')));
  assert.equal(new Set(nonces).size, 4);
});

test('firma la query canónica y los bytes UTF-8 que envía', async (t) => {
  const requests = intercept(t);
  const key = await crypto.subtle.importKey('pkcs8', privateKey.export({ type: 'pkcs8', format: 'der' }),
    { name: 'RSASSA-PKCS1-v1_5', hash: 'SHA-256' }, false, ['sign']);
  const body = '{ "nota": "ñ" }\n';
  await signedCall(key, origin, '/api/internal/send-reminders?nota=%C3%B1+%2B*&dryRun=1', body);
  await checkSignature(requests[0], 'dryRun=1&nota=%C3%B1%20%2B%2A', body);
});
