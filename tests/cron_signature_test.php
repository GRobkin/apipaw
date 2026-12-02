<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once __DIR__ . '/support/MemoryFirestoreTransport.php';

use PawLife\Firestore\FirestoreClient;
use PawLife\Http\HttpException;
use PawLife\Http\Request;
use PawLife\Notifications\CronSignature;
use PawLife\Support\Json;

$options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
$config = dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf';
if (getenv('OPENSSL_CONF') === false && is_file($config)) $options['config'] = $config;
$key = openssl_pkey_new($options);
$public = openssl_pkey_get_details($key)['key'];
$memory = new MemoryFirestoreTransport();
$client = new FirestoreClient('test-project', null, $memory);
$path = CronSignature::REMINDERS_PATH;
$stamp = time() + 60; // El registro debe durar toda la ventana del timestamp firmado.
$nonce = bin2hex(random_bytes(16));
$uri = $path . '?nota=%C3%B1+%2B%2A&dryRun=1';
$canonical = 'dryRun=1&nota=%C3%B1%20%2B%2A';
$sign = static function (string $payload) use ($key): string {
    if (!openssl_sign($payload, $raw, $key, OPENSSL_ALGO_SHA256)) throw new RuntimeException('Falló la firma de prueba.');
    return Json::base64UrlEncode($raw);
};
$headersFor = static function (string $path, int $stamp, string $nonce, string $body = '') use ($sign, $canonical): array {
    $payload = implode("\n", ['POST', $path, $canonical, hash('sha256', $body), $stamp, $nonce]);
    return ['HTTP_X_PAWLIFE_TIMESTAMP' => (string) $stamp, 'HTTP_X_PAWLIFE_NONCE' => $nonce,
        'HTTP_X_PAWLIFE_SIGNATURE' => $sign($payload)];
};
$verify = static function (string $uri, array $headers, string $method = 'POST') use ($client, $public): void {
    $saved = $_SERVER;
    try {
        $_SERVER = ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $uri] + $headers;
        CronSignature::verify(Request::fromGlobals(), static fn () => $client, $public);
    } finally {
        $_SERVER = $saved;
    }
};
$reject = static function (callable $attempt, string $reason, int $status = 401): void {
    try { $attempt(); } catch (HttpException $e) {
        if ($e->status() !== $status) throw $e;
        return;
    }
    throw new RuntimeException("Se aceptó $reason.");
};

$headers = $headersFor($path, $stamp, $nonce);
$deleteUri = str_replace($path, CronSignature::DELETE_ACCOUNTS_PATH, $uri);
// Antes del primer uso: el rechazo tiene que deberse a la firma, no al nonce consumido.
$reject(fn () => $verify(str_replace('dryRun=1', 'dryRun=0', $uri), $headers), 'el cambio de dryRun');
$reject(fn () => $verify($path, $headers), 'la eliminación de la query');
$reject(fn () => $verify($uri . '&otra=1', $headers), 'un parámetro agregado');
$reject(fn () => $verify($uri . '&%64ryRun=0', $headers), 'un parámetro repetido', 400);
$reject(fn () => $verify($deleteUri, $headers), 'el cambio a la ruta de borrado');
$reject(fn () => $verify($uri, $headers, 'GET'), 'el cambio de método');
$reject(fn () => $verify($uri, $headersFor($path, $stamp, $nonce, '{}')), 'el cambio de cuerpo');
$reject(fn () => $verify($uri, ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'] + $headers), 'un cuerpo multipart', 415);
$reject(fn () => $verify($uri, ['HTTP_X_PAWLIFE_NONCE' => bin2hex(random_bytes(16))] + $headers), 'el cambio de nonce');
$reject(fn () => $verify($uri, array_diff_key($headers, ['HTTP_X_PAWLIFE_NONCE' => true])), 'la falta de nonce');
$reject(fn () => $verify($uri, ['HTTP_X_PAWLIFE_SIGNATURE' => $sign("POST\n$path\n$stamp")] + $headers), 'el formato anterior');
foreach ([-181, 240] as $offset) {
    $reject(fn () => $verify($uri, $headersFor($path, time() + $offset, $nonce)), 'una firma fuera de la ventana');
}
if ($memory->requests !== []) throw new RuntimeException('La verificación hizo I/O con una solicitud inválida.');

$verify($path . '?' . $canonical, $headers);
$reject(fn () => $verify($uri, $headers), 'el reuso');
$expires = $memory->records['cronNonces/' . $nonce]['data']['expiresAt'] ?? null;
if (!$expires instanceof DateTimeImmutable || $expires->getTimestamp() <= $stamp + 180) {
    throw new RuntimeException('La reserva no cubre el último segundo válido.');
}
$deleteHeaders = $headersFor(CronSignature::DELETE_ACCOUNTS_PATH, $stamp, bin2hex(random_bytes(16)));
$reject(fn () => $verify($uri, $deleteHeaders), 'una firma de borrado en recordatorios');
$verify($deleteUri, $deleteHeaders);

$raceHeaders = $headersFor($path, $stamp, bin2hex(random_bytes(16)));
$memory->beforeCommit = static fn () => $verify($uri, $raceHeaders);
$reject(fn () => $verify($uri, $raceHeaders), 'una segunda reserva concurrente');

$retryHeaders = $headersFor($path, $stamp, bin2hex(random_bytes(16)));
$memory->loseCommitResponse = true;
try {
    $verify($uri, $retryHeaders);
    throw new RuntimeException('Se autorizó una solicitud con resultado de commit desconocido.');
} catch (RuntimeException $e) {
    if ($e->getMessage() !== 'Respuesta de commit perdida (fixture).') throw $e;
}
$reject(fn () => $verify($uri, $retryHeaders), 'el reuso tras perder la respuesta del commit');

$expiredPath = 'cronNonces/' . bin2hex(random_bytes(16));
$memory->put($expiredPath, ['expiresAt' => new DateTimeImmutable('-1 hour')]);
$client->purgeExpiredCronNonces();
if (isset($memory->records[$expiredPath]) || count($memory->records) !== 4) {
    throw new RuntimeException('La limpieza debe borrar solo los nonces vencidos.');
}
$memory->put($expiredPath, ['expiresAt' => new DateTimeImmutable('-1 hour')]);
$memory->beforeCommit = static function (MemoryFirestoreTransport $memory) use ($expiredPath): void {
    $memory->put($expiredPath, ['expiresAt' => new DateTimeImmutable('+1 hour')]);
};
$client->purgeExpiredCronNonces();
if (!isset($memory->records[$expiredPath])) throw new RuntimeException('Se borró una versión nueva del nonce.');

echo "TODO OK: firma del cron, parámetros, ruta, ventana y reserva de un solo uso\n";
