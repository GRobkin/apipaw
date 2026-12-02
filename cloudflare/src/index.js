import { signedCall } from './signed-call.mjs';

const REMINDERS_PATH = '/api/internal/send-reminders';
const DELETE_ACCOUNTS_PATH = '/api/internal/delete-accounts';
const INACTIVITY_PATH = '/api/internal/inactivity-reminders';
const NOTIFICATION_JOBS_PATH = '/api/internal/process-notification-jobs';

async function importKey(pem) {
  const keyBytes = Uint8Array.from(
    atob(pem.replace(/-----[^-]+-----/g, '').replace(/\s/g, '')),
    (char) => char.charCodeAt(0),
  );
  return crypto.subtle.importKey(
    'pkcs8', keyBytes, { name: 'RSASSA-PKCS1-v1_5', hash: 'SHA-256' }, false, ['sign'],
  );
}

export default {
  async fetch() {
    return new Response('Not found', { status: 404 });
  },

  async scheduled(_event, env, ctx) {
    ctx.waitUntil((async () => {
      if (!env.PUSHPOLL_PRIVATE_KEY) {
        throw new Error('Falta PUSHPOLL_PRIVATE_KEY en Cloudflare.');
      }
      const key = await importKey(env.PUSHPOLL_PRIVATE_KEY);
      const baseUrl = new URL(env.API_URL).origin;
      // Un fallo en una tarea no debe impedir la otra.
      const results = await Promise.allSettled([
        signedCall(key, baseUrl, REMINDERS_PATH),
        signedCall(key, baseUrl, DELETE_ACCOUNTS_PATH),
        // El aviso generado aquí lo envía la siguiente ejecución de REMINDERS_PATH.
        signedCall(key, baseUrl, INACTIVITY_PATH),
        // Envío a todos en curso (no hace nada si no hay).
        signedCall(key, baseUrl, NOTIFICATION_JOBS_PATH),
      ]);
      const failed = results.filter((result) => result.status === 'rejected');
      if (failed.length > 0) {
        throw new Error(failed.map((result) => result.reason.message).join(' | '));
      }
    })());
  },
};
