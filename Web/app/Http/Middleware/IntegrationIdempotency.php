<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Idempotencia de escrituras de la API de integración por cabecera `Idempotency-Key`.
 * La misma clave con el mismo contenido devuelve la respuesta original (sin repetir la
 * operación); con otro contenido se rechaza. Vigencia: config('integrations.idempotency_hours').
 */
final class IntegrationIdempotency
{
    public const HEADER = 'Idempotency-Key';

    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->header(self::HEADER);
        if ($key === null || $key === '') {
            return $next($request);
        }
        if (strlen($key) > 100 || preg_match('/^[A-Za-z0-9._:\-]+$/', $key) !== 1) {
            return AuthenticateIntegrationClient::error('invalid_idempotency_key', 'Idempotency-Key admite hasta 100 caracteres: letras, números, punto, guion y dos puntos.', 400);
        }

        $client = AuthenticateIntegrationClient::client($request);
        $cacheKey = 'integration-idempotency:'.$client->id.':'.hash('sha256', $key);
        $fingerprint = $this->fingerprint($request);

        $stored = self::stored(Cache::get($cacheKey));
        if ($stored !== null) {
            return $this->replay($stored, $fingerprint);
        }

        $lock = Cache::lock($cacheKey.':lock', 120);
        if (! $lock->get()) {
            return AuthenticateIntegrationClient::error('idempotency_in_progress', 'Ya se está procesando una petición con esta Idempotency-Key.', 409);
        }

        try {
            $stored = self::stored(Cache::get($cacheKey));
            if ($stored !== null) {
                return $this->replay($stored, $fingerprint);
            }

            $response = $next($request);
            $status = $response->getStatusCode();
            if ($status < 500 && ! in_array($status, [401, 403, 409, 429], true)) {
                Cache::put($cacheKey, [
                    'fingerprint' => $fingerprint,
                    'status' => $status,
                    'body' => (string) $response->getContent(),
                    'content_type' => (string) $response->headers->get('Content-Type', 'application/json'),
                ], now()->addHours((int) config('integrations.idempotency_hours', 24)));
            }

            return $response;
        } finally {
            $lock->release();
        }
    }

    /**
     * Respuesta guardada con la forma esperada (o null si no hay o está dañada).
     *
     * @return array{fingerprint:string, status:int, body:string, content_type:string}|null
     */
    private static function stored(mixed $value): ?array
    {
        if (! is_array($value) || ! is_string($value['fingerprint'] ?? null) || ! is_int($value['status'] ?? null)
            || ! is_string($value['body'] ?? null) || ! is_string($value['content_type'] ?? null)) {
            return null;
        }

        return ['fingerprint' => $value['fingerprint'], 'status' => $value['status'], 'body' => $value['body'], 'content_type' => $value['content_type']];
    }

    /**
     * @param  array{fingerprint:string, status:int, body:string, content_type:string}  $stored
     */
    private function replay(array $stored, string $fingerprint): Response
    {
        if (! hash_equals($stored['fingerprint'], $fingerprint)) {
            return AuthenticateIntegrationClient::error('idempotency_key_reused', 'Esta Idempotency-Key ya se usó con otro contenido.', 422);
        }

        return response($stored['body'], $stored['status'])
            ->header('Content-Type', $stored['content_type'])
            ->header('Idempotent-Replayed', 'true');
    }

    private function fingerprint(Request $request): string
    {
        $files = [];
        foreach ($request->allFiles() as $name => $file) {
            foreach (is_array($file) ? $file : [$file] as $i => $f) {
                $files[$name.'.'.$i] = (string) hash_file('sha256', $f->getRealPath() ?: '');
            }
        }
        $input = $request->except(array_keys($request->allFiles()));
        ksort($input);

        return hash('sha256', $request->method().'|'.$request->path().'|'.json_encode($input).'|'.json_encode($files));
    }
}
