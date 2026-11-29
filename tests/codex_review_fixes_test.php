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
check($code === 409 || $code === 404, 'La carrera debe terminar en conflicto, no en exito silencioso');

// 2) Respuestas uniformes: id inexistente e id ajeno se ven igual.
$memory->put('mascotas/ajena', ['userId' => 'b', 'nombre' => 'Rex', 'especie' => 'perro']);
$missing = httpStatus(fn () => $controller->destroy(req('DELETE'), ['id' => 'no-existe'], new AuthenticatedUser('a')));
$foreign = httpStatus(fn () => $controller->destroy(req('DELETE'), ['id' => 'ajena'], new AuthenticatedUser('a')));
check($missing === $foreign, "Borrar: inexistente ($missing) y ajeno ($foreign) responden distinto");
$msg = static function (callable $op): string { try { $op(); } catch (HttpException $e) { return $e->getMessage(); } return ''; };
$m1 = $msg(fn () => $controller->show(req('GET'), ['id' => 'no-existe'], new AuthenticatedUser('a')));
$m2 = $msg(fn () => $controller->show(req('GET'), ['id' => 'ajena'], new AuthenticatedUser('a')));
check($m1 === $m2, 'Leer: inexistente y ajeno devuelven mensajes distintos');
check(isset($memory->records['mascotas/ajena']), 'La mascota ajena no debe borrarse');

// 3) Listados sin paginar tienen tope.
for ($i = 0; $i < 5; $i++) $memory->put("pesos/p$i", ['userId' => 'a', 'mascotaId' => 'x', 'fecha' => new DateTimeImmutable(), 'valorKg' => 4]);
$code = httpStatus(fn () => (new ResourceController(Catalog::pesos(), $client, static fn (): string => 'pesos', scope: $scope))
    ->index(req('GET', ['limit' => '3001']), [], new AuthenticatedUser('a')));
check($code === 400, 'Un limite mayor al maximo debe rechazarse');

echo "codex_review_fixes_test OK\n";
