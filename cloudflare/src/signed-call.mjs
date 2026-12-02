// Pares RFC 3986 ordenados por sus bytes ASCII, igual que en CronSignature.
function encodeParam(value) {
  return encodeURIComponent(value).replace(/[!'()*]/g, (c) => '%' + c.charCodeAt(0).toString(16).toUpperCase());
}

function hex(bytes) {
  return Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
}

export async function signedCall(key, baseUrl, path, body = '') {
  const url = new URL(path, baseUrl);
  const query = Array.from(url.searchParams, ([k, v]) => encodeParam(k) + '=' + encodeParam(v)).sort().join('&');
  const encoder = new TextEncoder();
  const bytes = encoder.encode(body);
  const bodyHash = hex(new Uint8Array(await crypto.subtle.digest('SHA-256', bytes)));
  const timestamp = Math.floor(Date.now() / 1000).toString();
  const nonce = hex(crypto.getRandomValues(new Uint8Array(16)));
  const payload = ['POST', url.pathname, query, bodyHash, timestamp, nonce].join('\n');
  const signed = await crypto.subtle.sign('RSASSA-PKCS1-v1_5', key, encoder.encode(payload));
  const signature = btoa(String.fromCharCode(...new Uint8Array(signed)))
    .replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  const response = await fetch(url, {
    method: 'POST',
    body: bytes.length ? bytes : undefined,
    headers: { 'x-pawlife-timestamp': timestamp, 'x-pawlife-nonce': nonce, 'x-pawlife-signature': signature },
  });
  if (!response.ok) {
    throw new Error(`La API de PawLife respondio ${response.status} en ${url.pathname}.`);
  }
  console.log(url.pathname, JSON.stringify(await response.json()));
}
