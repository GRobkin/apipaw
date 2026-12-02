<?php

declare(strict_types=1);

namespace PawLife\Http;

use PawLife\Support\Json;

final class Request
{
    private const MAX_BODY_BYTES = 2 * 1024 * 1024;

    /**
     * @param array<string, string> $query
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers  nombres en minusculas
     */
    private function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        public readonly array $body,
        private readonly array $headers,
        public readonly string $rawBody = '',
    ) {
    }

    public static function fromGlobals(): self
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = parse_url($uri, PHP_URL_PATH);
        $path = is_string($path) ? $path : '/';

        // Normalizamos: sin barra final y siempre empezando por "/", para que
        // "/api/mascotas" y "/api/mascotas/" lleguen a la misma ruta.
        $path = '/' . trim($path, '/');

        $internal = str_starts_with($path, '/api/internal/');
        // PHP puede consumir multipart antes de que php://input exponga los bytes firmados.
        if ($internal && str_starts_with(strtolower(ltrim($_SERVER['CONTENT_TYPE'] ?? '')), 'multipart/form-data')) {
            throw new HttpException(415, 'El cron no admite formularios multipart.');
        }
        $body = [];
        $rawBody = '';
        if (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
            $length = $_SERVER['CONTENT_LENGTH'] ?? null;
            $stream = fopen('php://input', 'rb');
            if ($stream === false) throw HttpException::badRequest('No se pudo leer el cuerpo de la solicitud.');
            try {
                $body = self::readJsonBody($stream, is_string($length) ? $length : null, $rawBody);
            } finally {
                fclose($stream);
            }
        }

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with((string) $key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr((string) $key, 5)));
                $headers[$name] = (string) $value;
            }
        }
        // Algunos SAPI dejan estas dos fuera del prefijo HTTP_.
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
        }
        if (isset($_SERVER['CONTENT_LENGTH'])) {
            $headers['content-length'] = (string) $_SERVER['CONTENT_LENGTH'];
        }

        // El cron firma y consume el mismo mapa, sin las conversiones de nombres ni
        // el truncado de $_GET. Los parámetros repetidos son ambiguos.
        if ($internal) {
            $query = [];
            foreach (explode('&', parse_url($uri, PHP_URL_QUERY) ?? '') as $pair) {
                if ($pair === '') continue;
                [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
                $name = urldecode($name);
                if (array_key_exists($name, $query)) throw HttpException::badRequest('Parámetro de cron repetido.');
                $query[$name] = urldecode($value);
            }
            return new self($method, $path, $query, $body, $headers, $rawBody);
        }
        /** @var array<string, string> $query */
        $query = array_map(static fn ($v) => is_array($v) ? (string) reset($v) : (string) $v, $_GET);

        return new self($method, $path, $query, $body, $headers);
    }

    /** @param resource $stream
     *  @return array<string, mixed>
     */
    private static function readJsonBody($stream, ?string $declaredLength, ?string &$raw = null): array
    {
        if ($declaredLength !== null && ctype_digit($declaredLength) && (int) $declaredLength > self::MAX_BODY_BYTES) {
            throw new HttpException(413, 'El cuerpo de la solicitud es demasiado grande.');
        }
        $raw = stream_get_contents($stream, self::MAX_BODY_BYTES + 1);
        if (!is_string($raw)) {
            throw HttpException::badRequest('No se pudo leer el cuerpo de la solicitud.');
        }
        if (strlen($raw) > self::MAX_BODY_BYTES) {
            throw new HttpException(413, 'El cuerpo de la solicitud es demasiado grande.');
        }
        if (trim($raw) === '') return [];
        try {
            $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw HttpException::badRequest('El cuerpo debe ser un objeto JSON válido.');
        }
        if (!is_array($decoded) || !str_starts_with(ltrim($raw), '{')) {
            throw HttpException::badRequest('El cuerpo debe ser un objeto JSON válido.');
        }
        return $decoded;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /**
     * Token del header Authorization, sin el prefijo "Bearer".
     */
    public function bearerToken(): ?string
    {
        $value = $this->header('authorization');
        if ($value === null || !preg_match('/^Bearer\s+(.+)$/i', trim($value), $m)) {
            return null;
        }

        return trim($m[1]);
    }

    public function queryParam(string $name, ?string $default = null): ?string
    {
        $value = $this->query[$name] ?? null;

        return $value === null || $value === '' ? $default : $value;
    }
}
