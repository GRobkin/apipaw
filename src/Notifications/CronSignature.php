<?php

declare(strict_types=1);

namespace PawLife\Notifications;

use PawLife\Firestore\FirestoreClient;
use PawLife\Http\HttpException;
use PawLife\Http\Request;
use PawLife\Support\Json;

final class CronSignature
{
    public const REMINDERS_PATH = '/api/internal/send-reminders';
    public const DELETE_ACCOUNTS_PATH = '/api/internal/delete-accounts';
    public const INACTIVITY_PATH = '/api/internal/inactivity-reminders';
    public const NOTIFICATION_JOBS_PATH = '/api/internal/process-notification-jobs';
    private const PUBLIC_KEY_FILE = __DIR__ . '/push-public.pem';
    private const WINDOW_SECONDS = 180;

    /** @param callable(): FirestoreClient $db */
    public static function verify(Request $request, callable $db, ?string $publicKey = null): void
    {
        $timestamp = $request->header('x-pawlife-timestamp');
        $signature = $request->header('x-pawlife-signature');
        $nonce = $request->header('x-pawlife-nonce');
        if ($timestamp === null || !ctype_digit($timestamp) || abs(time() - (int) $timestamp) > self::WINDOW_SECONDS
            || $signature === null || !preg_match('/^[a-f0-9]{32}$/D', $nonce ?? '')) {
            throw HttpException::unauthorized('Firma del programador ausente o caducada.');
        }
        $pairs = [];
        foreach ($request->query as $name => $value) $pairs[] = rawurlencode((string) $name) . '=' . rawurlencode($value);
        sort($pairs, SORT_STRING);
        $payload = implode("\n", [$request->method, $request->path, implode('&', $pairs),
            hash('sha256', $request->rawBody), $timestamp, $nonce]);
        $publicKey ??= @file_get_contents(self::PUBLIC_KEY_FILE);
        if (!$publicKey || openssl_verify($payload, Json::base64UrlDecode($signature), $publicKey, OPENSSL_ALGO_SHA256) !== 1) {
            throw HttpException::unauthorized('Firma del programador invalida.');
        }
        try {
            // exists=false en el commit. La limpieza deja margen para el desfase entre instancias.
            $db()->createDocument('cronNonces', [
                'expiresAt' => new \DateTimeImmutable('@' . ((int) $timestamp + 2 * self::WINDOW_SECONDS + 1)),
            ], $nonce);
        } catch (HttpException $e) {
            if ($e->status() !== 409) throw $e;
            throw HttpException::unauthorized('Firma del programador ya utilizada.');
        }
        // Si el commit se demoró hasta después de la caducidad, ya puede correr la limpieza.
        if (time() > (int) $timestamp + self::WINDOW_SECONDS) {
            throw HttpException::unauthorized('Firma del programador caducada.');
        }
    }
}
