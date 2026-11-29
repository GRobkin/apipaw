<?php
// Regresiones de la revision de seguridad del 29/11/2026 (Codex + verificacion de Claude).
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
require __DIR__ . '/support/MemoryFirestoreTransport.php';

use PawLife\Auth\AuthenticatedUser;
use PawLife\Firestore\FirestoreClient;
use PawLife\Http\HttpException;
use PawLife\Http\Request;
use PawLife\Resources\Catalog;
use PawLife\Resources\ResourceController;

function check(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
function req(string $method, array $query = []): Request {
    $r = new ReflectionClass(Request::class);
    $i = $r->newInstanceWithoutConstructor();
    $r->getConstructor()->invoke($i, $method, '/', $query, [], []);
    return $i;
}
function httpStatus(callable $op): int {
    try { $op(); } catch (HttpException $e) { return $e->status(); }
    return 0;
}

$memory = new MemoryFirestoreTransport();
$client = new FirestoreClient('test-project', null, $memory);
$scope = static fn (AuthenticatedUser $u): array => ['userId' => $u->uid];
// Borrado con cascada: la consulta de la cascada ocurre entre el chequeo de dueño y el borrado final.
$controller = new ResourceController(Catalog::mascotas(), $client, static fn (): string => 'mascotas',
    scope: $scope,
    cascadePlan: static fn ($u, $p, string $id): array => ['pesos' => ['filters' => ['userId' => $u->uid, 'mascotaId' => $id]]]);

// 1) Carrera: mientras A borra su mascota, el documento se reemplaza por uno de B con el mismo id.
$memory->put('mascotas/x', ['userId' => 'a', 'nombre' => 'Luna', 'especie' => 'perro']);
$memory->beforeQuery = static function ($m): void {
    unset($m->records['mascotas/x']);
    $m->put('mascotas/x', ['userId' => 'b', 'nombre' => 'Toby', 'especie' => 'gato']);
};
$code = httpStatus(fn () => $controller->destroy(req('DELETE'), ['id' => 'x'], new AuthenticatedUser('a')));
check(isset($memory->records['mascotas/x']) && $memory->records['mascotas/x']['data']['userId'] === 'b',
    'El borrado de A elimino la mascota de B (carrera entre chequeo y borrado)');
check($code === 409, "La carrera debe terminar en 409, fue $code");

// 2) Respuestas uniformes: id inexistente e id ajeno se ven igual.
$memory->put('mascotas/ajena', ['userId' => 'b', 'nombre' => 'Rex', 'especie' => 'perro']);
$missing = $controller->destroy(req('DELETE'), ['id' => 'no-existe'], new AuthenticatedUser('a'))->status;
$foreign = $controller->destroy(req('DELETE'), ['id' => 'ajena'], new AuthenticatedUser('a'))->status;
check($missing === 204 && $foreign === 204, "Borrar: inexistente ($missing) y ajeno ($foreign) deben ser 204");
$msg = static function (callable $op): string { try { $op(); } catch (HttpException $e) { return $e->getMessage(); } return ''; };
$m1 = $msg(fn () => $controller->show(req('GET'), ['id' => 'no-existe'], new AuthenticatedUser('a')));
$m2 = $msg(fn () => $controller->show(req('GET'), ['id' => 'ajena'], new AuthenticatedUser('a')));
check($m1 !== '' && $m1 === $m2, 'Leer: inexistente y ajeno devuelven mensajes distintos');
check(httpStatus(fn () => $controller->show(req('GET'), ['id' => 'ajena'], new AuthenticatedUser('a'))) === 404, 'Leer un id ajeno debe ser 404');
check(isset($memory->records['mascotas/ajena']), 'La mascota ajena no debe borrarse');

// 2b) La cascada relee cada hijo: si cambio de vinculo entre la consulta y el borrado, no se borra.
$memory->put('vacunas/v1', ['userId' => 'a', 'mascotaId' => 'x', 'nombre' => 'Rabia']);
$memory->put('recordatorios/r1', ['userId' => 'a', 'entidadId' => 'v1', 'titulo' => 'Rabia']);
$client2 = new FirestoreClient('test-project', null, static function (string $method, string $url, ?array $body) use ($memory) {
    static $swapped = false;
    if (!$swapped && $method === 'GET' && str_contains($url, '/recordatorios/r1')) {
        $swapped = true;
        $memory->put('recordatorios/r1', ['userId' => 'a', 'entidadId' => 'otra', 'titulo' => 'Otra']);
    }
    return $memory($method, $url, $body);
});
$conRecordatorios2 = new ResourceController(Catalog::vacunas(), $client2, static fn (): string => 'vacunas', scope: $scope,
    cascadePlan: static fn ($u, $p, string $id): array => ['recordatorios' => ['filters' => ['userId' => $u->uid], 'matches' => ['entidadId' => $id]]]);
$memory->beforeQuery = null;
$conRecordatorios2->destroy(req('DELETE'), ['id' => 'v1'], new AuthenticatedUser('a'));
check(isset($memory->records['recordatorios/r1']) && $memory->records['recordatorios/r1']['data']['entidadId'] === 'otra',
    'La cascada borro un recordatorio que ya pertenecia a otra vacuna');
check(!isset($memory->records['vacunas/v1']), 'La vacuna debia borrarse');

// 3) Listados sin paginar tienen tope.
for ($i = 0; $i < 5; $i++) $memory->put("pesos/p$i", ['userId' => 'a', 'mascotaId' => 'x', 'fecha' => new DateTimeImmutable(), 'valorKg' => 4]);
$code = httpStatus(fn () => (new ResourceController(Catalog::pesos(), $client, static fn (): string => 'pesos', scope: $scope))
    ->index(req('GET', ['limit' => '3001']), [], new AuthenticatedUser('a')));
check($code === 400, 'Un limite mayor al maximo debe rechazarse');

$list = (new ResourceController(Catalog::pesos(), $client, static fn (): string => 'pesos', scope: $scope))
    ->index(req('GET'), [], new AuthenticatedUser('a'));
check(($list->payload['truncado'] ?? null) === false, 'Un listado chico sin limit debe devolver truncado false');

echo "codex_review_fixes_test OK\n";
