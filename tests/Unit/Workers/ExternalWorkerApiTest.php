<?php

declare(strict_types=1);

namespace Tests\Unit\Workers;

use App\Domain\Workers\Exceptions\ExternalWorkerApiException;
use App\Domain\Workers\ExternalWorkerApi;
use App\Domain\Workers\ExternalWorkerRepository;
use Illuminate\Http\Request;
use Tests\TestCase;

final class ExternalWorkerApiTest extends TestCase
{
    public function testResponseHeadersExposeLatestWorkerVersionAndNoStorePolicy(): void
    {
        $headers = ExternalWorkerApi::responseHeaders();

        self::assertSame('application/json; charset=utf-8', $headers['Content-Type']);
        self::assertSame('no-store', $headers['Cache-Control']);
        self::assertSame('nosniff', $headers['X-Content-Type-Options']);
        self::assertSame('grupizo-worker/1.3', $headers['X-Grupizo-Worker-Latest']);
    }

    public function testDecodeWorkerPayloadHandlesEmptyValidInvalidAndOversizedBodies(): void
    {
        $api = new ExternalWorkerApi(
            workers: $this->app->make(ExternalWorkerRepository::class),
            callbackToken: 'cb-secret',
            apiToken: 'api-secret',
        );

        self::assertSame([], $api->decodeWorkerPayload(''));
        self::assertSame(['version' => 'grupizo-worker/1.3'], $api->decodeWorkerPayload('{"version":"grupizo-worker/1.3"}'));

        try {
            $api->decodeWorkerPayload('"scalar"');
            self::fail('Expected scalar JSON payload to be rejected.');
        } catch (ExternalWorkerApiException $exception) {
            self::assertSame(400, $exception->statusCode());
            self::assertSame('invalid_json', $exception->errorCode());
            self::assertSame(['error' => 'invalid_json'], $exception->responseBody());
        }

        try {
            $api->decodeWorkerPayload(str_repeat('a', ExternalWorkerApi::MAX_WORKER_PAYLOAD_BYTES + 1));
            self::fail('Expected oversized payload to be rejected.');
        } catch (ExternalWorkerApiException $exception) {
            self::assertSame(400, $exception->statusCode());
        }
    }

    public function testVerifyAndDecodeInternalPayloadChecksHmacSignatureAndTokenFallback(): void
    {
        $api = new ExternalWorkerApi(
            workers: $this->app->make(ExternalWorkerRepository::class),
            callbackToken: '',
            apiToken: 'connector-shared-secret',
        );

        $raw = '{"token":"abc","version":"grupizo-worker/1.3"}';
        $signature = strtoupper(hash_hmac('sha256', $raw, 'connector-shared-secret'));

        $decoded = $api->verifyAndDecodeInternalPayload($raw, $signature);
        self::assertSame('abc', $decoded['token']);

        try {
            $api->verifyAndDecodeInternalPayload($raw, str_repeat('0', 64));
            self::fail('Expected invalid HMAC signature to be rejected.');
        } catch (ExternalWorkerApiException $exception) {
            self::assertSame(403, $exception->statusCode());
            self::assertSame('forbidden', $exception->errorCode());
        }

        $nonObjectRaw = '"not-an-object"';
        $validSigForScalar = hash_hmac('sha256', $nonObjectRaw, 'connector-shared-secret');
        try {
            $api->verifyAndDecodeInternalPayload($nonObjectRaw, $validSigForScalar);
            self::fail('Expected signed non-array JSON to fail with 400.');
        } catch (ExternalWorkerApiException $exception) {
            self::assertSame(400, $exception->statusCode());
            self::assertSame('invalid_json', $exception->errorCode());
        }
    }

    public function testExtractAuthorizationHeaderSupportsHeadersAndApacheServerVariables(): void
    {
        $direct = Request::create('/api/worker/claim', 'POST');
        $direct->headers->set('Authorization', 'Bearer direct-token');
        self::assertSame('Bearer direct-token', ExternalWorkerApi::extractAuthorizationHeader($direct));

        $redirect = Request::create('/api/worker/claim', 'POST', [], [], [], [
            'REDIRECT_HTTP_AUTHORIZATION' => 'Bearer redirect-token',
        ]);
        $redirect->headers->remove('Authorization');
        self::assertSame('Bearer redirect-token', ExternalWorkerApi::extractAuthorizationHeader($redirect));

        $empty = Request::create('/api/worker/claim', 'POST');
        self::assertNull(ExternalWorkerApi::extractAuthorizationHeader($empty));
    }
}
