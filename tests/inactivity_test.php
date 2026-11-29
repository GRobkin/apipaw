<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
require __DIR__ . '/support/MemoryFirestoreTransport.php';

use PawLife\Firestore\FirestoreClient;
use PawLife\Http\HttpException;
use PawLife\Notifications\InactivityReminderService;
use PawLife\Notifications\InactivityReminderStore;
use PawLife\Privacy\PrivacyService;

function ok(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function bad(callable $action, int $status): void
{
    try { $action(); } catch (HttpException $e) { ok($e->status() === $status, 'estado ' . $e->status()); return; }
    throw new RuntimeException('Debía rechazarse');
}

/** Almacén en memoria con filtros de igualdad (incluye rutas con puntos), orden y límite. */
final class InactivityStore implements InactivityReminderStore
{
    /** @var array<string, array<string, mixed>> */
    public array $documents = [];
    /** Se ejecuta una vez justo después de la primera consulta de paseos. */
    public ?Closure $afterFirstWalkQuery = null;
    public int $creates = 0;

    private static function field(array $data, string $path): mixed
    {
        foreach (explode('.', $path) as $part) {
            if (!is_array($data) || !array_key_exists($part, $data)) return null;
            $data = $data[$part];
        }
        return $data;
    }

    public function queryDocuments(string $collection, array $filters, ?string $orderBy = null, ?int $limit = null, ?string $afterId = null): array
    {
        $rows = [];
        foreach ($this->documents as $path => $data) {
            if (!str_starts_with($path, $collection . '/') || substr_count($path, '/') !== 1) continue;
            foreach ($filters as $field => $value) {
                if (self::field($data, (string) $field) !== $value) continue 2;
            }
            $rows[] = ['id' => substr($path, strlen($collection) + 1), 'data' => $data];
        }
        if ($orderBy !== null) {
            [$field, $dir] = array_pad(explode(' ', $orderBy), 2, 'asc');
            usort($rows, static fn ($a, $b) => ($field === '__name__'
                ? strcmp($a['id'], $b['id'])
                : $a['data'][$field] <=> $b['data'][$field]) * ($dir === 'desc' ? -1 : 1));
        }
        if ($afterId !== null) {
            $rows = array_values(array_filter($rows, static fn ($row) => strcmp($row['id'], $afterId) > 0));
        }
        $rows = array_slice($rows, 0, $limit ?? PHP_INT_MAX);
        if ($collection === 'paseos' && $this->afterFirstWalkQuery !== null) {
            $hook = $this->afterFirstWalkQuery;
            $this->afterFirstWalkQuery = null;
            $hook();
        }
        return $rows;
    }

    public function queryDateWindowPage(string $collection, string $field, DateTimeImmutable $start, DateTimeImmutable $end, int $limit = 100, ?array $after = null): array
    {
        return [];
    }

    public function getDocument(string $documentPath): ?array { return $this->documents[$documentPath] ?? null; }

    public function getDocumentVersioned(string $documentPath): ?array
    {
        $data = $this->getDocument($documentPath);
        return $data === null ? null : ['data' => $data, 'updateTime' => 'v'];
    }

    public function createDocument(string $collectionPath, array $data, ?string $documentId = null): array
    {
        $path = $collectionPath . '/' . $documentId;
        if (isset($this->documents[$path])) throw new HttpException(409, 'duplicado');
        $this->documents[$path] = $data;
        if ($collectionPath === 'recordatorios') $this->creates++;
        return ['id' => (string) $documentId, 'data' => $data];
    }

    public function patchDocument(string $documentPath, array $data, ?string $expectedUpdateTime = null): array
    {
        ok(isset($this->documents[$documentPath]), 'PATCH sobre documento inexistente');
        $this->documents[$documentPath] = array_merge($this->documents[$documentPath], $data);
        return ['id' => basename($documentPath), 'data' => $this->documents[$documentPath]];
    }

    public function reminders(): array
    {
        return array_filter(
            $this->documents,
            static fn (array $data): bool => ($data['tipo'] ?? null) === 'inactividad',
        );
    }
}

$t0 = new DateTimeImmutable('2026-10-20T10:00:00Z');
$on = ['recordatoriosCuidados' => true, 'inactividad' => ['habilitada' => true, 'intervaloHoras' => 48]];

function seed(InactivityStore $s, array $prefs, ?DateTimeImmutable $lastWalkEnd, array $userExtra = []): void
{
    $s->documents['users/ana'] = ['nombre' => 'Ana', 'preferencias' => $prefs] + $userExtra;
    $s->documents['mascotas/luna'] = ['userId' => 'ana', 'nombre' => 'Luna', 'creadoEn' => new DateTimeImmutable('2026-10-01T00:00:00Z')];
    if ($lastWalkEnd !== null) {
        $s->documents['paseos/p1'] = ['userId' => 'ana', 'mascotaId' => 'luna',
            'fechaInicio' => $lastWalkEnd->modify('-30 minutes'), 'fechaFin' => $lastWalkEnd];
    }
}

// Antes del umbral: nada.
$s = new InactivityStore(); seed($s, $on, $t0);
$svc = new InactivityReminderService($s);
$r = $svc->run($t0->modify('+47 hours'));
ok($r['creados'] === 0 && $s->reminders() === [], 'antes del umbral no debe avisar');

// En el umbral: uno; repetir el cron no duplica.
$r = $svc->run($t0->modify('+48 hours'));
ok($r['creados'] === 1 && count($s->reminders()) === 1, 'en el umbral debe crear un aviso');
$id = InactivityReminderService::reminderId('ana', 'luna', $t0);
$rem = $s->documents['recordatorios/' . $id] ?? null;
ok($rem !== null && $rem['tipo'] === 'inactividad' && $rem['userId'] === 'ana' && $rem['mascotaId'] === 'luna'
    && $rem['completado'] === false && $rem['entidadId'] === 'p1' && str_contains($rem['mensaje'], 'Luna'), 'aviso mal formado');
for ($i = 1; $i <= 5; $i++) $svc->run($t0->modify("+{$i}0 hours")->modify('+48 hours'));
ok(count($s->reminders()) === 1 && $s->creates === 1, 'el cron repetido no debe duplicar el episodio');

// Paseo nuevo: completa el aviso viejo y abre otro episodio.
$s->documents['paseos/p2'] = ['userId' => 'ana', 'mascotaId' => 'luna',
    'fechaInicio' => $t0->modify('+60 hours'), 'fechaFin' => $t0->modify('+61 hours')];
$r = $svc->run($t0->modify('+62 hours'));
ok($r['completados'] === 1 && $s->documents['recordatorios/' . $id]['completado'] === true, 'un paseo nuevo debe completar el aviso previo');
ok(count($s->reminders()) === 1, 'tras el paseo aún no corresponde otro aviso');
$r = $svc->run($t0->modify('+61 hours')->modify('+48 hours'));
ok($r['creados'] === 1 && count($s->reminders()) === 2, 'el nuevo episodio genera su propio aviso');

// Paseo que aparece mientras se prepara el aviso: no se crea.
$s = new InactivityStore(); seed($s, $on, $t0);
$s->afterFirstWalkQuery = static function () use ($s, $t0): void {
    $s->documents['paseos/p9'] = ['userId' => 'ana', 'mascotaId' => 'luna',
        'fechaInicio' => $t0->modify('+49 hours'), 'fechaFin' => $t0->modify('+50 hours')];
};
$r = (new InactivityReminderService($s))->run($t0->modify('+50 hours'));
ok($s->creates === 0, 'un paseo concurrente debe impedir el aviso');

// Preferencias: apagado, recordatorios apagados, cuenta no activa.
foreach ([
    ['preferencias apagadas', ['inactividad' => ['habilitada' => false, 'intervaloHoras' => 48]], []],
    ['cuidados apagados', ['recordatoriosCuidados' => false] + $on, []],
    ['cuenta no activa', $on, ['estadoCuenta' => 'eliminando']],
] as [$label, $prefs, $extra]) {
    $s = new InactivityStore(); seed($s, $prefs, $t0, $extra);
    (new InactivityReminderService($s))->run($t0->modify('+200 hours'));
    ok($s->creates === 0, 'no debe avisar con ' . $label);
}

// Intervalo inválido guardado: se usa el predeterminado (72 h), no el valor roto.
$s = new InactivityStore(); seed($s, ['inactividad' => ['habilitada' => true, 'intervaloHoras' => 1]], $t0);
$svc = new InactivityReminderService($s);
$svc->run($t0->modify('+71 hours')); ok($s->creates === 0, 'intervalo inválido: antes de 72 h no avisa');
$svc->run($t0->modify('+72 hours')); ok($s->creates === 1, 'intervalo inválido: a las 72 h avisa');

// Mascota sin paseos: solo si la persona lo pidió.
$s = new InactivityStore(); seed($s, $on, null);
(new InactivityReminderService($s))->run($t0->modify('+90 days'));
ok($s->creates === 0, 'sin paseos y sin opt-in no avisa');
$s = new InactivityStore(); seed($s, ['recordatoriosCuidados' => true, 'inactividad' => ['habilitada' => true, 'intervaloHoras' => 48, 'incluirSinPaseos' => true]], null);
(new InactivityReminderService($s))->run($t0->modify('+90 days'));
ok($s->creates === 1, 'sin paseos y con opt-in avisa desde el alta');

// Mascota ajena o borrada: sin mascotas no hay avisos.
$s = new InactivityStore(); seed($s, $on, $t0);
$s->documents['mascotas/luna']['userId'] = 'otra';
(new InactivityReminderService($s))->run($t0->modify('+200 hours'));
ok($s->creates === 0, 'una mascota de otra cuenta no genera avisos');
$s = new InactivityStore(); seed($s, $on, $t0); unset($s->documents['mascotas/luna']);
(new InactivityReminderService($s))->run($t0->modify('+200 hours'));
ok($s->creates === 0, 'sin mascota no hay aviso');

// dryRun no escribe.
$s = new InactivityStore(); seed($s, $on, $t0);
$r = (new InactivityReminderService($s))->run($t0->modify('+100 hours'), dryRun: true);
ok($r['creados'] === 1 && $s->creates === 0, 'dryRun cuenta pero no escribe');

// Con 250 usuarios, el tope de 50 avisos requiere cinco ejecuciones.
$memory = new MemoryFirestoreTransport();
$due = $t0->modify('+48 hours');
for ($i = 1; $i <= 250; $i++) {
    $uid = sprintf('user-%03d', $i);
    $memory->put('users/' . $uid, ['preferencias' => $on]);
    $memory->put('mascotas/' . $uid, ['userId' => $uid, 'nombre' => 'Luna']);
    $memory->put('paseos/' . $uid, ['userId' => $uid, 'mascotaId' => $uid, 'fechaInicio' => $t0, 'fechaFin' => $t0]);
}
for ($i = 1; $i <= 5; $i++) {
    $svc = new InactivityReminderService(new FirestoreClient('test-project', null, $memory));
    $r = $svc->run($due);
    ok($r['usuarios'] <= 200 && $r['creados'] <= 50, 'el cron debe respetar ambos topes');
    if ($i === 1) {
        $before = $memory->records;
        $r = $svc->run($due, dryRun: true);
        ok($r['creados'] === 50 && $memory->records === $before, 'dryRun usa el cursor sin escribir');
    }
}
$reminders = array_filter(array_column($memory->records, 'data'), static fn ($data) => ($data['tipo'] ?? null) === 'inactividad');
$counts = array_count_values(array_column($reminders, 'userId'));
ok(count($counts) === 250 && max($counts) === 1, 'los 250 usuarios deben recibir un aviso cada uno; recibieron ' . count($counts));
$memory->beforeQuery = static function (MemoryFirestoreTransport $transport): void {
    $transport->put('system/cron-inactividad', ['ultimoUsuarioId' => 'user-250']);
};
$r = $svc->run($due);
ok($r['usuarios'] === 200 && $r['creados'] === 0, 'al volver al principio respeta el tope y no duplica avisos');
ok($memory->records['system/cron-inactividad']['data']['ultimoUsuarioId'] === 'user-250', 'el cron no pisa un cursor concurrente');
$r = $svc->run($due);
ok($r['usuarios'] === 200 && $r['creados'] === 0, 'un cursor al final vuelve al inicio en la misma ejecucion');

// Si el tope se alcanza a mitad de un usuario, el siguiente cron debe retomarlo.
$s = new InactivityStore();
seed($s, $on, $t0);
$prefs = $on;
$prefs['inactividad']['incluirSinPaseos'] = true;
$s->documents['users/zoe'] = ['preferencias' => $prefs];
for ($i = 1; $i <= 50; $i++) {
    $s->documents['mascotas/zoe-' . $i] = ['userId' => 'zoe', 'creadoEn' => $t0];
}
$svc = new InactivityReminderService($s);
ok($svc->run($due)['creados'] === 50, 'se limita la primera tanda');
ok($svc->run($due)['creados'] === 1 && count($s->reminders()) === 51, 'se retoma la mascota pendiente');

// Preferencias vía PrivacyService.
$memory = new MemoryFirestoreTransport();
$db = new FirestoreClient('test-project', null, $memory);
$memory->put('users/a', ['nombre' => 'A']);
$privacy = new PrivacyService($db);
$p = $privacy->info('a')['preferencias'];
ok($p['inactividad'] === ['habilitada' => false, 'intervaloHoras' => 72, 'incluirSinPaseos' => false], 'la inactividad debe estar apagada por defecto');
bad(fn () => $privacy->updatePreferences('a', ['inactividad' => true]), 400);
bad(fn () => $privacy->updatePreferences('a', ['inactividad' => []]), 400);
bad(fn () => $privacy->updatePreferences('a', ['inactividad' => ['habilitada' => 'si']]), 400);
bad(fn () => $privacy->updatePreferences('a', ['inactividad' => ['intervaloHoras' => 5]]), 400);
bad(fn () => $privacy->updatePreferences('a', ['inactividad' => ['intervaloHoras' => 721]]), 400);
bad(fn () => $privacy->updatePreferences('a', ['inactividad' => ['intervaloHoras' => '48']]), 400);
bad(fn () => $privacy->updatePreferences('a', ['inactividad' => ['otro' => 1]]), 400);
$after = $privacy->updatePreferences('a', ['inactividad' => ['habilitada' => true, 'intervaloHoras' => 96]])['preferencias'];
ok($after['inactividad']['habilitada'] === true && $after['inactividad']['intervaloHoras'] === 96 && $after['recordatoriosCuidados'] === true, 'no se guardó la inactividad');
$after = $privacy->updatePreferences('a', ['inactividad' => ['incluirSinPaseos' => true]])['preferencias'];
ok($after['inactividad'] === ['habilitada' => true, 'intervaloHoras' => 96, 'incluirSinPaseos' => true], 'la actualización parcial debe conservar lo demás');

// ---- idioma de los avisos ----
$n = new DateTimeImmutable('2026-10-23T10:00:00Z'); $o = new DateTimeImmutable('2026-10-20T10:00:00Z');
ok(InactivityReminderService::message('Luna', $o, $n, 'es') === 'Luna lleva 3 días sin pasear.', 'es');
ok(InactivityReminderService::message('Luna', $o, $n, 'en') === "Luna hasn't been walked for 3 days.", 'en');
ok(InactivityReminderService::message('Luna', $o, $n, 'pt') === 'Luna está há 3 dias sem passear.', 'pt');
ok(InactivityReminderService::message('', $o->modify('+71 hours'), $n, 'en') === "Your pet hasn't been walked for 1 hour.", 'singular en sin nombre');
ok(InactivityReminderService::message('Luna', $o->modify('+71 hours'), $n, 'pt') === 'Luna está há 1 hora sem passear.', 'singular pt');
ok(InactivityReminderService::message('Luna', $o, $n, 'xx') === 'Luna lleva 3 días sin pasear.', 'idioma desconocido: español');
$s = new InactivityStore();
seed($s, ['recordatoriosCuidados' => true, 'idioma' => 'pt', 'inactividad' => ['habilitada' => true, 'intervaloHoras' => 48]], $t0);
(new InactivityReminderService($s))->run($t0->modify('+72 hours'));
ok(str_contains(array_values($s->reminders())[0]['mensaje'], 'está há'), 'el aviso se genera en el idioma elegido');
bad(fn () => $privacy->updatePreferences('a', ['idioma' => 'fr']), 400);
bad(fn () => $privacy->updatePreferences('a', ['idioma' => true]), 400);
ok($privacy->info('a')['preferencias']['idioma'] === 'es', 'idioma por defecto');
ok($privacy->updatePreferences('a', ['idioma' => 'en'])['preferencias']['idioma'] === 'en', 'guardar el idioma');
ok($privacy->updatePreferences('a', ['avisosEquipo' => false])['preferencias']['idioma'] === 'en', 'otras preferencias no pisan el idioma');

echo "TODO OK: inactividad (umbral, episodios sin duplicados, paseo nuevo, carrera, preferencias, opt-in, dryRun)\n";
