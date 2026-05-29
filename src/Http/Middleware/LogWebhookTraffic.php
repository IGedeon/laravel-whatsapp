<?php

namespace LaravelWhatsApp\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class LogWebhookTraffic
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('whatsapp.webhook_log.enabled', false)) {
            return $next($request);
        }

        $traceId = (string) Str::uuid();
        $startedAt = microtime(true);

        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            $this->logWebhook($request, null, $traceId, $startedAt, [
                'exception' => $exception::class,
                'exception_message' => $exception->getMessage(),
            ]);

            throw $exception;
        }

        $this->logWebhook($request, $response, $traceId, $startedAt);

        return $response;
    }

    protected function logWebhook(Request $request, ?Response $response, string $traceId, float $startedAt, array $extraContext = []): void
    {
        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

        $statusCode = $response?->getStatusCode();
        $isRedirect = $statusCode !== null && $statusCode >= 300 && $statusCode < 400;

        $context = array_merge([
            'trace_id' => $traceId,
            'method' => $request->method(),
            'path' => '/'.$request->path(),
            'query' => $request->query(),
            'request_headers' => $this->extractHeaders($request),
            'request_body' => $this->extractRequestBody($request),
            'response_status' => $statusCode,
            'is_redirect' => $isRedirect,
            'redirect_location' => $isRedirect ? $response?->headers->get('Location') : null,
            'response_body' => $this->extractResponseBody($response),
            'duration_ms' => $durationMs,
        ], $extraContext);

        Log::driver(config('whatsapp.log_driver', 'single'))->info('Webhook request handled', $context);
    }

    protected function extractHeaders(Request $request): array
    {
        return [
            'content_type' => $request->header('Content-Type'),
            'x_hub_signature_256' => $request->header('X-Hub-Signature-256'),
            'user_agent' => $request->header('User-Agent'),
        ];
    }

    protected function extractRequestBody(Request $request): mixed
    {
        $rawBody = $request->getContent();

        if ($rawBody === '' || $rawBody === null) {
            return null;
        }

        if ($request->isJson()) {
            $decoded = json_decode($rawBody, true);

            if (json_last_error() === JSON_ERROR_NONE) {
                return $decoded;
            }
        }

        return $rawBody;
    }

    protected function extractResponseBody(?Response $response): mixed
    {
        if ($response === null) {
            return null;
        }

        if ($response instanceof StreamedResponse || $response instanceof BinaryFileResponse) {
            return '[streamed-response]';
        }

        return $response->getContent();
    }
}
