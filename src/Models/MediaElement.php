<?php

namespace LaravelWhatsApp\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use LaravelWhatsApp\Enums\MimeType;

class MediaElement extends Model
{
    protected $table = 'whatsapp_media_elements';

    protected $fillable = [
        'api_phone_number_id',
        'mediable_type',
        'mediable_id',
        'wa_media_id',
        'url',
        'mime_type',
        'sha256',
        'file_size',
        'filename',
        'downloaded_at',
        'uploaded_at',
        'expired_at',
    ];

    protected $casts = [
        'mime_type' => MimeType::class,
        'downloaded_at' => 'datetime',
        'uploaded_at' => 'datetime',
        'expired_at' => 'datetime',
    ];

    public function apiPhoneNumber()
    {
        return $this->belongsTo(ApiPhoneNumber::class, 'api_phone_number_id');
    }

    public function mediable()
    {
        return $this->morphTo('mediable');
    }

    public function getToken()
    {
        $token = $this->apiPhoneNumber->businessAccount->latestAccessToken();

        if (empty($token)) {
            throw new \Exception('No access token available to mark message as read.');
        }

        return $token;
    }

    public function getInfo()
    {
        $url = config('whatsapp.base_url').'/'.config('whatsapp.graph_version').'/'.$this->wa_media_id.'?phone_number_id='.$this->apiPhoneNumber->whatsapp_id;
        $token = $this->getToken();

        $response = Http::retry(times: 3, sleepMilliseconds: 100, when: null, throw: false)->withHeaders([
            'Authorization' => "Bearer $token",
            'Content-Type' => 'application/json',
        ])->get($url);

        $response = Http::withToken($token)->get($url);

        if ($response->failed()) {
            throw new \Exception('WhatsApp Media Info API request failed with status '.$response->status());
        }

        $responseBody = $response->json();

        $mimeType = MimeType::tryFrom($responseBody['mime_type'] ?? MimeType::IMAGE_JPEG->value); // fallback to jpeg for tests

        $this->update([
            'url' => $responseBody['url'] ?? null,
            'mime_type' => $mimeType,
            'sha256' => $responseBody['sha256'] ?? null,
            'file_size' => $responseBody['file_size'] ?? null,
            'filename' => $this->filename ?? (uniqid().'.'.($mimeType?->fileExtension() ?? 'bin')),
        ]);

        $this->fresh();

        return $this;
    }

    public function download()
    {
        if (empty($this->url)) {
            $this->getInfo();
        }

        if ($this->updated_at > Carbon::now()->subMinutes(4)) {
            // Las urls expiran rápido, necesitamos obtener una nueva url
            $this->getInfo();
        }

        if ($this->url) {
            $downloadResponse = Http::withToken($this->getToken())
                ->get($this->url);

            if (! $downloadResponse->ok()) {
                Log::driver(config('whatsapp.log_driver', 'single'))->warning('WhatsApp Media Download failed', [
                    'status' => $downloadResponse->status(),
                    'media_id' => $this->wa_media_id,
                ]);

                return null;
            }

            $diskName = config('whatsapp.download_disk', 'local');

            $upload = Storage::disk($diskName)->put($this->filename, $downloadResponse->body());

            if (! $upload) {
                return null;
            }

            $this->update([
                'downloaded_at' => now(),
            ]);

            return $this->filename;
        }

        return null;
    }

    public function isExpired(): bool
    {
        if (! $this->expired_at) {
            return false;
        }

        return Carbon::now()->greaterThan($this->expired_at);
    }

    public static function uploadFile(string $filePath, string $diskName, string $whatsappToken, string $apiPhoneNumberId)
    {
        // Verificar que el archivo existe
        if (! Storage::disk($diskName)->exists($filePath)) {
            throw new \InvalidArgumentException("El archivo no existe: $filePath");
        }

        $mimeType = MimeType::tryFrom(Storage::disk($diskName)->mimeType($filePath));

        if (! $mimeType?->canBeSent()) {
            throw new \InvalidArgumentException("Mime type no soportado: $filePath");
        }

        $fileContent = Storage::disk($diskName)->get($filePath);

        $tempPath = sys_get_temp_dir().'/'.uniqid().'.'.$mimeType->fileExtension();

        file_put_contents($tempPath, $fileContent);

        $url = config('whatsapp.base_url').'/'.config('whatsapp.graph_version').'/'.$apiPhoneNumberId.'/media';

        $response = Http::withToken($whatsappToken)->asMultipart()->post($url, [
            [
                'name' => 'messaging_product',
                'contents' => 'whatsapp',
            ],
            [
                'name' => 'file',
                'contents' => fopen($tempPath, 'r'),
                'headers' => [
                    'Content-Type' => $mimeType->value,
                ],
            ],
        ]);

        if (file_exists($tempPath)) {
            unlink($tempPath);
        }

        $responseBody = $response->json();

        if ($response->failed()) {
            Log::driver(config('whatsapp.log_driver', 'single'))->warning('WhatsApp Media Upload API failed', [
                'api_phone_number_id' => $apiPhoneNumberId,
                'token' => $whatsappToken,
                'status' => $response->status(),
                'body' => $responseBody,
            ]);

            return $responseBody;
        }

        // Actualizar el modelo con la información del media subido
        if (! isset($responseBody['id'])) {
            Log::driver(config('whatsapp.log_driver', 'single'))->warning('WhatsApp Media Upload API response missing media ID', [
                'api_phone_number_id' => $apiPhoneNumberId,
                'token' => $whatsappToken,
                'status' => $response->status(),
                'body' => $responseBody,
            ]);

            return [
                'success' => false,
                'error' => 'No se recibió un ID de media en la respuesta',
            ];
        }

        return [
            'success' => true,
            'id' => $responseBody['id'],
            'uploaded_at' => now(),
            'expired_at' => now()->addDays(config('whatsapp.expire_media_days', 15))->startOfDay(),
            'response' => $responseBody,
        ];
    }

    public function upload(string $filePath)
    {
        if ($this->wa_media_id && ! $this->isExpired()) {
            return ['id' => $this->wa_media_id];
        }

        $diskName = config('whatsapp.download_disk', 'local');

        $uploadResult = self::uploadFile($filePath, $diskName, $this->getToken(), $this->apiPhoneNumber->whatsapp_id);

        if (! $uploadResult['success']) {
            throw new \Exception('Error uploading media: '.$uploadResult['error']);
        }

        $this->update([
            'wa_media_id' => $uploadResult['id'],
            'uploaded_at' => $uploadResult['uploaded_at'],
            'expired_at' => $uploadResult['expired_at'],
        ]);

        return $uploadResult['response'];
    }

    public function getTemporaryUrl(int $expiredMinutes = 60): ?string
    {
        if (! $this->filename) {
            throw new \Exception('No filename available for media element ID '.$this->id);
        }

        if (! $this->downloaded_at) {
            return null;
        }

        $diskName = config('whatsapp.download_disk', 'local');

        return Storage::disk($diskName)->temporaryUrl(
            $this->filename,
            now()->addMinutes($expiredMinutes)
        );
    }

    public function getUrl(int $expiredMinutes = 60): string
    {
        $diskName = config('whatsapp.download_disk', 'local');

        if (! Storage::disk($diskName)->exists($this->filename)) {
            $this->download();
        }

        return $this->getTemporaryUrl($expiredMinutes);
    }

    public function getBase64ContentUrl()
    {
        $diskName = config('whatsapp.download_disk', 'local');

        $downloadDisk = Storage::disk($diskName);

        if (! $downloadDisk->exists($this->filename)) {
            $this->download();
        }

        return 'data:'.($this->mime_type->value ?? 'application/octet-stream').';base64,'.base64_encode($downloadDisk->get($this->filename));
    }
}
