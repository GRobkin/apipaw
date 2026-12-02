# PawLife API

## Panel de notificaciones

Abrir `/notificaciones` en el mismo despliegue de la API. Usa Firebase Auth
(correo/contraseña o Google), comprueba administradores por UID en el servidor
y permite añadir hasta 20 destinatarios por su correo completo. La confirmación
enumera la selección explícita; no hay envío a todos los usuarios. Se procesa
una solicitud por persona, con resultado individual e identificador estable
al reintentar. El límite de tres dispositivos es por persona, no de usuarios.
Las sesiones del panel viven en memoria y terminan al recargar la página.

Los UIDs autorizados están en `configuracion/panel-notificaciones`, campo
`administradores` (array). Este documento solo se administra con credenciales
del proyecto; no se puede modificar desde la app. Para asociar cuentas existentes:

```powershell
$env:FIREBASE_TOOLS_ROOT='C:\Users\TU_USUARIO\AppData\Roaming\npm\node_modules\firebase-tools'
node tool/configure-notification-admins.cjs --check correo@ejemplo.com
node tool/configure-notification-admins.cjs correo@ejemplo.com
```

Requiere una sesión autorizada de Firebase CLI. El script no guarda credenciales,
conserva los administradores existentes y autoriza `apipaw.vercel.app` para Google.
No crea cuentas: las personas faltantes deben registrarse o ingresar en PawLife.
`panel/firebase-config.json` contiene configuración **pública** de Firebase Web,
igual que Flutter; nunca se coloca ahí la cuenta de servicio.

Rutas: `GET /api/admin/session`, `GET /api/admin/notification-users?email=...`,
`POST /api/admin/notifications` con `{userId, mensaje, solicitudId}`.
`solicitudId` es un UUID generado por el navegador y permanece estable al reintentar.
El envío usa hasta tres tokens distintos recientes, omite demo/inactivos y devuelve
aceptaciones de FCM, fallos y dispositivos omitidos. No garantiza recepción final.
La cuota es de 100 solicitudes por administrador y bloque UTC de dos horas.
Los resultados quedan en `notificaciones/manual-{hash}` sin tokens ni contraseñas.
Un envío en estado `procesando` sin resultado debe revisarse antes de reenviarlo;
no se reintenta automáticamente para evitar duplicados.

Historial paginado: `GET /api/mascotas/{id}/historial-paseos?cursor={ultimoId}`.
Devuelve `{items, nextCursor}`, 30 por página, con filtros de dueño y mascota.
La foto opcional del paseo es un data URI JPEG reducido de hasta 400 KiB.

Verificaciones: `php tests/selftest.php`, `php tests/security_regression.php`,
`php tests/walk_notification_features.php`.
El envío a varias personas se prueba con `node --test tests/notification_batch_test.mjs`.

Backend en PHP de PawLife, pensado para desplegarse en Vercel. Guarda los datos
en Firestore y autentica con los ID token que emite Firebase Auth en la app
Flutter.

El cliente Flutter vive en `../PawLife` y ya no habla con
Firestore directamente: todo pasa por esta API.

## Por que esta escrito asi

Dos decisiones que condicionan todo el codigo y conviene no deshacer sin saber
lo que se rompe:

**Firestore por REST, no por SDK.** El paquete oficial `google/cloud-firestore`
habla gRPC y necesita la extension de PHP correspondiente. El runtime de PHP en
Vercel es comunitario (`vercel-php`) y no la trae, ni se puede instalar. Asi que
`src/Firestore/` habla con la API REST de Firestore por HTTP normal y traduce a
mano el formato de valores etiquetados que usa (`{"stringValue": "..."}`).

**Sin Composer.** Como no hace falta ninguna libreria externa — la firma y la
verificacion de JWT salen de `openssl`, que viene de serie — el proyecto no
tiene dependencias y usa un autoloader PSR-4 propio de diez lineas en
`src/bootstrap.php`. Un paso menos que pueda fallar en el build.

## Seguridad: donde esta ahora el aislamiento entre usuarios

Antes lo garantizaban las reglas de `firestore.rules`: el cliente escribia
directo y Firestore comprobaba `request.auth.uid == uid`.

Ahora quien escribe es este backend con una service account, **que se salta las
reglas**. El aislamiento pasa a depender de dos cosas:

1. `Auth\FirebaseTokenVerifier` verifica la firma del ID token contra los
   certificados publicos de Google y comprueba emisor, audiencia y caducidad.
   De ahi sale el `uid`.
2. Las consultas a colecciones raíz filtran por `userId` obtenido de ese uid;
   al acceder a un documento concreto se comprueba su propietario y mascota.

Por eso `firestore.rules` pasa a denegar todo acceso directo desde clientes: si
alguien sigue teniendo la config de Firebase de la app, no debe poder saltarse
la API.

## Configuracion

Variables de entorno (ver `.env.example`):

| Variable | Para que |
| --- | --- |
| `FIREBASE_PROJECT_ID` | Proyecto de Firebase. Se usa para verificar el `aud` del token y para construir las URLs de Firestore. |
| `FIREBASE_SERVICE_ACCOUNT` | JSON de la service account, o ese mismo JSON en base64. |
| `ALLOWED_ORIGINS` | Origenes permitidos por CORS, separados por coma. Por defecto solo `https://apipaw.vercel.app` (el panel). `*` hay que pedirlo explicito. Solo importa para clientes web en otro dominio. |

La service account se saca en la consola de Firebase, en **Configuracion del
proyecto > Cuentas de servicio > Generar nueva clave privada**.

En Vercel conviene meterla en base64, porque el JSON lleva saltos de linea
dentro de `private_key` y segun como se pegue en la UI llegan destrozados:

```bash
base64 -w0 service-account.json     # en Windows: certutil -encode, y quita las cabeceras
```

Tambien hay que habilitar la **Cloud Firestore API** en el proyecto de Google
Cloud asociado, si no lo estaba ya.

## Desplegar en Vercel

`vercel.json` ya declara el runtime y la reescritura de todas las rutas a
`api/index.php`.

1. Sube esta carpeta a su propio repositorio, o usa el monorepo y pon
   `apipaw` como **Root Directory** del proyecto en Vercel.
2. Framework Preset: **Other**.
3. Anade las variables de entorno de arriba (Production y Preview).
4. Despliega y comprueba: `curl https://<tu-proyecto>.vercel.app/api/health`.
   Debe responder `{"ok":true,...,"credenciales":true}`.

## Desarrollo local

```bash
cp .env.example .env     # y rellena los valores
php -S localhost:8000 api/index.php
curl http://localhost:8000/api/health
```

Para probar una ruta con autenticacion hace falta un ID token real. El mas
comodo es sacarlo de la propia app, con la app corriendo:

```dart
debugPrint(await FirebaseAuth.instance.currentUser!.getIdToken());
```

```bash
curl http://localhost:8000/api/mascotas -H "Authorization: Bearer $TOKEN"
```

Los ID token caducan a la hora.

El borrado de cuenta exige autenticación de los últimos cinco minutos. Renovar
el ID token no renueva esa antigüedad: si la API responde que se requiere un
ingreso reciente, cerrar sesión y volver a ingresar antes de borrar.

La API limita los textos a 4096 bytes, las notas a 8192 y las fotos a 409600;
las listas de texto admiten hasta 100 elementos de 4096 bytes. Los enteros
fraccionarios y los números no finitos se rechazan antes de persistir.

### Pruebas

`tests/selftest.php` cubre lo que se puede probar sin tocar Firestore: el mapeo
de valores de Firestore en las dos direcciones, la validacion de los seis
recursos, el formato de salida, la lectura de paseos antiguos con GeoPoint y la
firma/verificacion de JWT. No necesita credenciales ni red.

```bash
php tests/selftest.php
```

Si `openssl_pkey_new` falla en Windows, es que falta
apuntar `OPENSSL_CONF` al `openssl.cnf` que viene en `extras/ssl/`.

## Endpoints

### Perfil y dispositivos

- `GET /api/me`: conserva los datos del token y agrega `perfil`. Crea
  `users/{uid}` si no existe, con email, nombre, fotoUrl, premium=false,
  premiumHasta=null, creadoEn y actualizadoEn. Email puede ser null para
  cuentas anonimas. No sobrescribe perfiles existentes.
- `PATCH /api/me`: permite editar solamente nombre y fotoUrl. Email y los
  campos premium nunca se aceptan del cliente.
- `/api/dispositivos`: GET/POST y GET/PATCH/PUT/DELETE por `/{id}`, en la
  colección raíz `dispositivos`. Token obligatorio; plataforma android, ios o web.
  La app usa el token como id y actualiza el documento si ya existe.

La estructura operativa es plana. Las subcolecciones antiguas se conservan
temporalmente como fuente para verificar la migración:

```text
users/{uid}            perfil
mascotas/{id}          userId, nombre, especie, raza, fechaNacimiento, fotoUrl, notas
vacunas/{id}           userId, mascotaId, nombre, fechaAplicacion, proximaFecha
medicamentos/{id}      userId, mascotaId, nombre, dosis, horarios, fechaInicio
alimentaciones/{id}    userId, mascotaId, tipoAlimento, cantidadGramos, fechaHora
pesos/{id}             userId, mascotaId, fecha, valorKg
paseos/{id}            userId, mascotaId, fechas, distancia, duracion, ruta
recordatorios/{id}     userId, mascotaId, tipo, fecha, mensaje, completado
dispositivos/{id}      userId, token, plataforma
notificaciones/{id}    historial de avisos
configuracion/{id}     configuracion del proyecto
```

Todos los documentos creados por estos endpoints reciben creadoEn y actualizadoEn
del servidor. Firestore crea colecciones al guardar el primer documento; no
requiere colecciones vacias ni datos ficticios. Los tipos y valores por defecto
estan definidos en `src/Resources/Catalog.php`.

Para activar las rutas hay que desplegar este backend en Vercel y compilar la
app actualizada. Al iniciar sesion, la app consulta el perfil y registra FCM en
Android/iOS; mantiene una sola escucha por sesion y reintenta fallos de red.
Web crea el perfil pero no registra push porque aun falta configurar VAPID.

La app programa avisos locales en el dispositivo al sincronizar tareas,
vacunas y medicamentos; no requiere un cron ni facturación. Los avisos que se
creen o cambien en otro dispositivo se incorporan cuando la app vuelva a abrirse.

### Push programado sin facturacion

`cloudflare/` contiene un Worker con un cron cada cinco minutos. El Worker no
lee Firestore ni conoce la clave de Firebase: firma una peticion corta a
`POST /api/internal/send-reminders`. La API busca recordatorios no completados
vencidos en las ultimas dos horas, envia FCM a dispositivos activos y guarda
el estado por recordatorio, fecha y token en `notificaciones`. Un reclamo
atomico reduce duplicados entre ejecuciones simultaneas. Los
errores se reintentan hasta tres veces. Los avisos locales siguen siendo la
fuente principal para horarios precisos; puede aparecer un duplicado entre
aviso local y push si ambos canales entregan el mismo recordatorio.

La consulta omite los recordatorios completados y procesa hasta 500 pendientes
por ciclo, guardando un cursor para continuar en el siguiente. Cada cuenta
puede hacer hasta 100 altas o cambios que dejen recordatorios pendientes por
bloque UTC de dos horas; al superar el limite, la API responde 429. Marcar un
recordatorio como completado sigue disponible. Esta consulta requiere el indice
`completado` + `fecha` de `../PawLife/firestore.indexes.json`.

Para activar esta parte hace falta una cuenta gratuita de Cloudflare. Desde
`cloudflare/`, iniciar sesion con `npx wrangler login`, cargar el contenido de
`cloudflare/.private-key.pem` como secreto `PUSHPOLL_PRIVATE_KEY` con
`npx wrangler secret put PUSHPOLL_PRIVATE_KEY` y ejecutar `npx wrangler deploy`.
La clave privada fue generada localmente y esta excluida de Git; nunca debe
subirse al repositorio ni copiarse al frontend. Su clave publica esta en
`src/Notifications/push-public.pem` y permite a la API verificar cada llamada.
No hay una variable de entorno nueva en Vercel. Antes de activar el cron se
puede comprobar la ruta firmando `?dryRun=1`, que solo cuenta candidatos y
no envia mensajes. El Worker firma seis líneas separadas por LF: método, ruta,
query (pares RFC 3986 ordenados), SHA-256 hexadecimal del cuerpo exacto,
timestamp Unix y nonce aleatorio de 16 bytes en hexadecimal (`x-pawlife-nonce`).
Cada intento necesita un nonce nuevo. La API lo reserva en `cronNonces` antes
de ejecutar la tarea. El cron de notificaciones limpia hasta 12 registros
vencidos por ciclo usando `expiresAt`. Actualizar API y Worker en conjunto.
La recepcion real requiere abrir la app en Android/iOS,
aceptar permisos y registrar un token FCM valido. Web sigue sin VAPID.

`DELETE /api/me` elimina los datos planos, los subdocumentos heredados y la
cuenta de Firebase Authentication. Backups y PITR no se activan porque requieren
facturación; configurar una exportación manual si se necesita recuperación.

Todas las rutas de usuario exigen
`Authorization: Bearer <ID token de Firebase>`.
Los cuerpos JSON de escritura tienen un limite de 2 MiB; un cuerpo mayor
recibe 413 antes de decodificarse.
La ruta interna de push exige una firma reciente del Worker y nunca acepta
un token de usuario como sustituto.

| Metodo | Ruta | Que hace |
| --- | --- | --- |
| GET | `/api/health` | Estado del despliegue. Sin autenticacion. |
| GET | `/api/me` | Datos del usuario del token. |
| GET/POST | `/api/mascotas` | Listar / crear mascotas. |
| GET/PATCH/DELETE | `/api/mascotas/{id}` | Ver / editar / borrar una mascota. |
| GET/POST | `/api/mascotas/{mascotaId}/vacunas` | Vacunas de la mascota. |
| GET/PATCH/DELETE | `/api/mascotas/{mascotaId}/vacunas/{id}` | Una vacuna. |
| GET/POST | `/api/mascotas/{mascotaId}/medicamentos` | Medicamentos. |
| GET/PATCH/DELETE | `/api/mascotas/{mascotaId}/medicamentos/{id}` | Un medicamento. |
| GET/POST | `/api/mascotas/{mascotaId}/pesos` | Registros de peso. |
| GET/PATCH/DELETE | `/api/mascotas/{mascotaId}/pesos/{id}` | Un registro de peso. |
| GET/POST | `/api/mascotas/{mascotaId}/paseos` | Paseos. |
| GET/PATCH/DELETE | `/api/mascotas/{mascotaId}/paseos/{id}` | Un paseo. |
| GET/POST | `/api/recordatorios` | Recordatorios del usuario. |
| GET/PATCH/DELETE | `/api/recordatorios/{id}` | Un recordatorio. |

`PUT` funciona como alias de `PATCH`. Los listados aceptan `?orderBy=campo desc`
y `?limit=n`.

### Formato

Las fechas viajan como cadenas ISO 8601 en UTC, no como el `Timestamp` de
Firestore. Un listado responde `{"items": [...], "total": n}` y un elemento
suelto responde el objeto directamente, siempre con su `id`.

```jsonc
// POST /api/mascotas/buddy_123/paseos
{
  "fechaInicio": "2026-09-17T09:00:00.000Z",
  "fechaFin": "2026-09-17T09:32:10.000Z",
  "duracionSegundos": 1930,
  "distanciaMetros": 2413.5,
  "velocidadMaximaKmh": 7.8,
  "ruta": [
    { "lat": 41.3874, "lng": 2.1686, "timestamp": "2026-09-17T09:00:00.000Z" }
  ]
}
```

Los errores salen siempre con la misma forma, y los de validacion detallan que
campo falla:

```jsonc
{
  "error": {
    "status": 400,
    "message": "Datos invalidos para paseo.",
    "details": { "distanciaMetros": "Debe ser un numero." }
  }
}
```

## Compatibilidad de paseos

Donde antes habia
`ruta` (lista de GeoPoint, sin tiempos) y `rutaDetallada` (con tiempos) ahora
hay un unico campo `ruta` con `{lat, lng, timestamp}` por punto. Los paseos
viejos se siguen leyendo — `Firestore\Value` decodifica los GeoPoint — pero
llegan sin timestamps por punto.

## Mapa del codigo

```
api/index.php              Front controller: monta el router y despacha.
src/bootstrap.php          Autoloader PSR-4 propio y carga del .env.
src/Http/                  Request, Response, Router y HttpException.
src/Auth/                  Service account y verificacion de ID token.
src/Firestore/             Access token de Google, cliente REST y mapeo de valores.
src/Resources/             Campos, esquemas de los seis recursos y CRUD generico.
src/Support/               cURL, JSON, JWT, cache en /tmp y variables de entorno.
```
