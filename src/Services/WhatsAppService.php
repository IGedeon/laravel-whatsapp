<?php

namespace LaravelWhatsApp\Services;

use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use LaravelWhatsApp\Enums\MessageStatus;
use LaravelWhatsApp\Models\ApiPhoneNumber;
use LaravelWhatsApp\Models\Contact;
use LaravelWhatsApp\Models\MessageTypes\Template;
use LaravelWhatsApp\Models\WhatsAppMessage;

/**
 * Servicio de alto nivel para enviar mensajes salientes y marcar mensajes entrantes como leídos.
 * Encapsula la construcción de payloads de la Cloud API y el registro en base de datos.
 */
class WhatsAppService
{
    /**
     * Envía un mensaje de texto sencillo.
     *
     * @param  WhatsAppMessage  $whatsAppMessage  Mensaje de WhatsApp a enviar
     */
    public function send(WhatsAppMessage $whatsAppMessage)
    {
        $whatsAppMessage = $whatsAppMessage->changeStatus(MessageStatus::SENDING);

        $type = strtolower($whatsAppMessage->type->value);

        $data = [
            'messaging_product' => 'whatsapp',
            'type' => $type,
            $type => $whatsAppMessage->content,
        ];

        if (is_array($whatsAppMessage->context) && ! empty($whatsAppMessage->context)) {
            $data['context'] = $whatsAppMessage->context;
        }

        // Use phone number when available; fall back to BSUID (user_id) when phone is absent
        // (e.g. user enabled username feature). From May 2026 the API accepts 'recipient' for BSUIDs.
        if (! empty($whatsAppMessage->contact->wa_id)) {
            $data['to'] = $whatsAppMessage->contact->wa_id;
        } else {
            $data['recipient'] = $whatsAppMessage->contact->user_id;
        }

        $token = $whatsAppMessage->apiPhoneNumber->businessAccount->latestAccessToken();

        $response = self::apiPostRequest(access_token: $token, uri: '/'.$whatsAppMessage->apiPhoneNumber->whatsapp_id.'/messages', payload: $data, idempotent: false);
        if (Arr::get($response, 'error')) {
            $whatsAppMessage = $whatsAppMessage->changeStatus(MessageStatus::FAILED);

            $whatsAppMessage->errors()->create([
                'code' => Arr::get($response, 'error.code', null),
                'title' => Arr::get($response, 'error.type', null),
                'message' => Arr::get($response, 'error.message', null),
                'error_data' => Arr::get($response, 'error', null),
                'href' => null,
            ]);

            return false;
        }

        $whatsAppMessage->wa_message_id = $response['messages'][0]['id'] ?? null;
        $whatsAppMessage = $whatsAppMessage->changeStatus(MessageStatus::SENT);
        // $whatsAppMessage->save(); //Already saved in changeStatus

        return true;
    }

    /**
     * Envía un mensaje de plantilla.
     *
     * @param  string  $templateName  Nombre de la plantilla aprobada
     * @param  string  $languageCode  Código de idioma (ej: es_MX)
     * @param  array  $components  Componentes del template conforme a la API
     * @param  ApiPhoneNumber|null  $from  Si se omite usa el default configurado
     */
    public function sendTemplateMessage(Contact $to, string $templateName, string $languageCode, array $components = [], ?ApiPhoneNumber $from = null): bool
    {
        if (! $from) {
            $class = config('whatsapp.apiphone_model');
            $from = $class::getDefault();
        }

        $message = Template::create($to, $from, $templateName, $languageCode, $components);

        return $this->send($message);
    }

    /**
     * Marca un mensaje recibido como leído (status read) en la Cloud API.
     */
    public function markAsRead(WhatsAppMessage $message, bool $typingIndicator = false): bool
    {
        $data = [
            'messaging_product' => 'whatsapp',
            'status' => 'read',
            'message_id' => $message->wa_message_id,
        ];

        if ($typingIndicator) {
            $data['typing_indicator'] = [
                'type' => 'text',
            ];
        }

        $message->status = MessageStatus::READ;
        $message->status_timestamp = now();

        $token = $message->apiPhoneNumber->businessAccount->latestAccessToken();
        if (empty($token)) {
            throw new \Exception('No access token available to mark message as read.');
        }

        self::apiPostRequest(access_token: $token, uri: $message->apiPhoneNumber->whatsapp_id.'/messages', payload: $data);

        return true;
    }

    protected static function baseUrl(): string
    {
        return config('whatsapp.base_url').'/'.config('whatsapp.graph_version').'/';
    }

    public static function apiGetRequest(string $access_token, string $uri): array
    {
        return self::apiRequest(access_token: $access_token, uri: $uri, method: 'GET');
    }

    /**
     * @param  bool  $idempotent  Pass false when repeating the request could duplicate its effect (e.g. sending a message).
     *                            It is then retried only if Meta certainly did not process it.
     */
    public static function apiPostRequest(string $access_token, string $uri, array $payload, bool $idempotent = true): array
    {
        return self::apiRequest(access_token: $access_token, uri: $uri, payload: $payload, method: 'POST', idempotent: $idempotent);
    }

    /**
     * True only for rate limiting (429) and for connections that were never established.
     * Timeouts and 5xx responses are ambiguous: Meta may have accepted the request.
     */
    protected static function wasNotProcessed(\Throwable $exception): bool
    {
        if ($exception instanceof RequestException) {
            return $exception->response->status() === 429;
        }

        $previous = $exception->getPrevious();

        return $previous instanceof ConnectException
            && in_array($previous->getHandlerContext()['errno'] ?? null, [CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT], true);
    }

    protected static function apiRequest(string $access_token, string $uri, array $payload = [], string $method = 'POST', bool $idempotent = true): array
    {
        $url = self::baseUrl().$uri;

        if (empty($access_token)) {
            throw new \Exception('WhatsApp access token is not configured.');
        }

        $retryWhen = $idempotent ? null : fn (\Throwable $exception) => self::wasNotProcessed($exception);

        $request = Http::retry(times: 3, sleepMilliseconds: 100, when: $retryWhen, throw: false)->withHeaders([
            'Authorization' => "Bearer $access_token",
            'Content-Type' => 'application/json',
        ]);

        $response = match (strtoupper($method)) {
            'POST' => $request->post($url, $payload),
            'GET' => $request->get($url),
            'DELETE' => $request->delete($url, $payload),
            'PUT' => $request->put($url, $payload),
            default => throw new \Exception('Unsupported HTTP method: '.$method),
        };

        if ($response->failed()) {
            Log::driver(config('whatsapp.log_driver', 'single'))->error('WhatsApp API request failed', [
                'request' => $payload,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            $dataBody = $response->json();
            if (is_array($dataBody)) {
                return $dataBody;
            }

            throw new \Exception('WhatsApp API request failed with status '.$response->status().' and body: '.$response->body());
        }

        $json = $response->json();
        if (! is_array($json)) {
            // Graceful fallback for faked / empty responses in tests
            $json = [];
        }

        return $json;
    }
}
