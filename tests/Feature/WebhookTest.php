<?php

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use LaravelWhatsApp\Enums\MessageDirection;
use LaravelWhatsApp\Enums\MessageStatus;
use LaravelWhatsApp\Events\WhatsAppMessageReceived;
use LaravelWhatsApp\Http\Middleware\VerifyMetaSignature;
use LaravelWhatsApp\Jobs\DownloadMedia;
use LaravelWhatsApp\Models\AccessToken;
use LaravelWhatsApp\Models\ApiPhoneNumber;
use LaravelWhatsApp\Models\Contact;
use LaravelWhatsApp\Models\MediaElement;
use LaravelWhatsApp\Models\MessageTypes\Text;
use LaravelWhatsApp\Models\MetaApp;
use LaravelWhatsApp\Models\WhatsAppMessage;
use LaravelWhatsApp\Models\WhatsAppMessageError;
use LaravelWhatsApp\Services\WhatsAppService;

function getWebhookTextPayloadRaw(): string
{
    $stubPath = realpath(__DIR__.'/../../stubs/webhook_text_message.json');
    if ($stubPath === false) {
        throw new Exception('Stub file not found');
    }

    return file_get_contents($stubPath);
}

function getWebhookTextPayloadArray(): array
{
    return json_decode(getWebhookTextPayloadRaw(), true);
}

beforeEach(function () {
    $this->phoneNumber = ApiPhoneNumber::factory()->create([
        'whatsapp_id' => 'test-phone-number-id',
    ]);

    $this->metaApp = MetaApp::factory()->create([
        'name' => 'Test Meta App',
        'meta_app_id' => 'test-meta-app-id',
    ]);

    $this->token = AccessToken::factory()->create([
        'meta_app_id' => $this->metaApp->id,
    ]);

    $this->phoneNumber->businessAccount->accessTokens()->attach($this->metaApp->id);
});

it('can receive a text message via webhook', function () {
    Event::fake();
    $payload = getWebhookTextPayloadArray();
    // Disable middleware to avoid signature verification issues during testing
    $this->withoutMiddleware(VerifyMetaSignature::class);
    $response = $this->postJson('/whatsapp/webhook', $payload);
    $response->assertStatus(200);
    // Assert inbound message stored from stub payload
    $this->assertDatabaseHas('whatsapp_messages', [
        'wa_message_id' => 'wamid.HBgMNTczMDA3ODIwNzYyFQIAEhgWM0VCMDBCMDUwMEI5M0E1MjE1RDEyOAA=',
        'type' => 'text',
        'direction' => 'incoming',
    ]);
    $stored = WhatsAppMessage::where('wa_message_id', 'wamid.HBgMNTczMDA3ODIwNzYyFQIAEhgWM0VCMDBCMDUwMEI5M0E1MjE1RDEyOAA=')->first();
    expect($stored)->not->toBeNull();
    expect($stored->getContentProperty('body'))->toBe('Hola Mundo');

    // Assert BSUID stored on contact
    $this->assertDatabaseHas('whatsapp_contacts', [
        'wa_id' => '573000000001',
        'user_id' => 'CO.13491208655302741918',
    ]);

    Event::assertDispatched(WhatsAppMessageReceived::class, function ($event) use ($stored) {
        return $event->message->id === $stored->id;
    });
});

it('can receive a message from a bsuid-only contact (username feature enabled)', function () {
    Event::fake();

    $stubPath = realpath(__DIR__.'/../../stubs/webhook_bsuid_only_message.json');
    $payload = json_decode(file_get_contents($stubPath), true);

    $this->withoutMiddleware(VerifyMetaSignature::class);
    $response = $this->postJson('/whatsapp/webhook', $payload);
    $response->assertStatus(200);

    // Contact stored by user_id (BSUID), no wa_id
    $this->assertDatabaseHas('whatsapp_contacts', [
        'user_id' => 'CO.99887766554433221100',
        'username' => '@carlostrujillo',
    ]);

    $contact = Contact::where('user_id', 'CO.99887766554433221100')->first();
    expect($contact)->not->toBeNull();
    expect($contact->wa_id)->toBeNull();

    // Message stored correctly
    $this->assertDatabaseHas('whatsapp_messages', [
        'wa_message_id' => 'wamid.HBgMNTczMDA3ODIwNzYyFQIAEhgWBSUID0NLY0FAKEWAMIDBSUIDTEST==',
        'type' => 'text',
        'direction' => 'incoming',
    ]);

    Event::assertDispatched(WhatsAppMessageReceived::class);
});

class CustomContactForTest extends Contact
{
    public static $customUsed = false;

    public static function firstOrCreate(array $attributes, array $values = [])
    {
        self::$customUsed = true;

        // Call base Contact model directly to avoid recursion
        return Contact::firstOrCreate($attributes, $values);
    }
}

it('uses custom contact model if configured', function () {
    config(['whatsapp.contact_model' => CustomContactForTest::class]);

    Event::fake();
    $payload = getWebhookTextPayloadArray();
    $this->withoutMiddleware(VerifyMetaSignature::class);
    $this->postJson('/whatsapp/webhook', $payload);

    $stored = WhatsAppMessage::first();

    expect($stored)->not->toBeNull();
    expect($stored->contact)->not->toBeNull();
    expect($stored->contact)->toBeInstanceOf(CustomContactForTest::class);
});

it('can recieve a image message via webhook', function () {
    Event::fake();

    $stubPath = realpath(__DIR__.'/../../stubs/webhook_image_message.json');
    $this->assertNotFalse($stubPath, 'Stub file not found');
    $payload = json_decode(file_get_contents($stubPath), true);
    $this->assertIsArray($payload, 'Payload JSON invalid');

    // Mock HTTP calls for media info API
    Http::fake([
        'graph.facebook.com/*' => Http::response([
            'url' => 'https://example.com/media/test.jpg',
            'mime_type' => 'image/jpeg',
            'sha256' => 'fake_hash',
            'file_size' => 1024,
        ], 200),
        'example.com/*' => Http::response('fake image data', 200),
    ]);

    // Disable middleware to avoid signature verification issues during testing
    $this->withoutMiddleware(VerifyMetaSignature::class);
    $response = $this->postJson('/whatsapp/webhook', $payload);

    $response->assertStatus(200);
    $this->assertDatabaseHas('whatsapp_messages', [
        'wa_message_id' => 'wamid.HBgMNTczMDA3ODIwNzYyFQIAEhggQUNDNjFENDhENTY1QTRERjZENTNCNzhDNjdFOTEyRkYA',
        'type' => 'image',
        'direction' => 'incoming',
    ]);

    // Message content assertions
    $stored = WhatsAppMessage::where('wa_message_id', 'wamid.HBgMNTczMDA3ODIwNzYyFQIAEhggQUNDNjFENDhENTY1QTRERjZENTNCNzhDNjdFOTEyRkYA')->first();
    expect($stored)->not->toBeNull();
    expect($stored->getContentProperty('id'))->toBe('MEDIA_ID_EXAMPLE');

    // Media record assertions
    $this->assertDatabaseHas('whatsapp_media_elements', [
        'wa_media_id' => 'MEDIA_ID_EXAMPLE',
        'mime_type' => 'image/jpeg',
    ]);

    // verificar evento disparado WhatsAppMessageReceived
    Event::assertDispatched(WhatsAppMessageReceived::class, function ($event) use ($stored) {
        return $event->message->id === $stored->id &&
               $event->media !== null &&
               $event->media->wa_media_id === 'MEDIA_ID_EXAMPLE' &&
               $event->mediaDownloaded === true;
    });
});

it('notifies the app about media with an unsupported mime type instead of failing', function (string $mimeType) {
    Event::fake();
    Queue::fake();

    $payload = json_decode(file_get_contents(__DIR__.'/../../stubs/webhook_image_message.json'), true);
    data_set($payload, 'entry.0.changes.0.value.messages.0.type', 'document');
    data_set($payload, 'entry.0.changes.0.value.messages.0.document', [
        'id' => 'MEDIA_ID_EXAMPLE', 'mime_type' => $mimeType, 'sha256' => 'x', 'filename' => 'IMG_0001',
    ]);

    $this->withoutMiddleware(VerifyMetaSignature::class);
    $this->postJson('/whatsapp/webhook', $payload)->assertStatus(200);
    $this->postJson('/whatsapp/webhook', $payload)->assertStatus(200);

    $stored = WhatsAppMessage::sole();
    expect($stored->getContentProperty('mime_type'))->toBe($mimeType)
        ->and($stored->media->mime_type)->toBeNull();

    Queue::assertNotPushed(DownloadMedia::class);
    Event::assertDispatchedTimes(WhatsAppMessageReceived::class, 1);
    Event::assertDispatched(WhatsAppMessageReceived::class, fn ($event) => $event->message->is($stored)
        && $event->media->is($stored->media)
        && $event->mediaDownloaded === false);
})->with(['image/tiff', 'application/x-unknown']);

it('downloads HEIC and zip files sent by a contact', function (string $mimeType, string $extension) {
    Event::fake();
    Storage::fake(config('whatsapp.download_disk', 'local'));
    Http::fake([
        'graph.facebook.com/*' => Http::response(['url' => 'https://example.com/media/x', 'mime_type' => $mimeType]),
        'example.com/*' => Http::response('file data'),
    ]);

    $payload = json_decode(file_get_contents(__DIR__.'/../../stubs/webhook_image_message.json'), true);
    data_set($payload, 'entry.0.changes.0.value.messages.0.type', 'document');
    data_set($payload, 'entry.0.changes.0.value.messages.0.document', [
        'id' => 'MEDIA_ID_EXAMPLE', 'mime_type' => $mimeType, 'sha256' => 'x', 'filename' => 'IMG_0001',
    ]);

    $this->withoutMiddleware(VerifyMetaSignature::class);
    $this->postJson('/whatsapp/webhook', $payload)->assertStatus(200);

    $media = WhatsAppMessage::sole()->media;
    expect($media->mime_type->value)->toBe($mimeType)
        ->and($media->filename)->toEndWith($extension)
        ->and($media->downloaded_at)->not->toBeNull();
    Storage::disk(config('whatsapp.download_disk', 'local'))->assertExists($media->filename);
    Event::assertDispatched(WhatsAppMessageReceived::class, fn ($event) => $event->mediaDownloaded === true);
})->with([
    ['image/heic', '.heic'],
    ['image/heif', '.heif'],
    ['application/zip', '.zip'],
    ['application/x-zip-compressed', '.zip'],
]);

it('rejects uploading a file the Cloud API does not accept', function () {
    Http::fake();
    Storage::fake('local');
    Storage::disk('local')->put('file.zip', "PK\x05\x06".str_repeat("\0", 18));

    expect(Storage::disk('local')->mimeType('file.zip'))->toBe('application/zip')
        ->and(fn () => MediaElement::uploadFile('file.zip', 'local', 'token', '1'))
        ->toThrow(InvalidArgumentException::class, 'Mime type no soportado');
    Http::assertNothingSent();
});

it('can still download media with an unsupported mime type on demand', function () {
    Storage::fake(config('whatsapp.download_disk', 'local'));
    Http::fake([
        'graph.facebook.com/*' => Http::response(['url' => 'https://example.com/media/x', 'mime_type' => 'image/tiff']),
        'example.com/*' => Http::response('tiff data'),
    ]);

    $media = MediaElement::create([
        'api_phone_number_id' => $this->phoneNumber->id,
        'mediable_type' => 'TestModel',
        'mediable_id' => 1,
        'wa_media_id' => 'MEDIA_ID_EXAMPLE',
    ]);

    expect($media->download())->toEndWith('.bin')
        ->and($media->mime_type)->toBeNull()
        ->and($media->getBase64ContentUrl())->toBe('data:application/octet-stream;base64,'.base64_encode('tiff data'));
});

it('can mark a message as read', function () {

    $message = WhatsAppMessage::factory()->create([
        'api_phone_number_id' => $this->phoneNumber->id,
        'status' => MessageStatus::DELIVERED,
        'direction' => MessageDirection::INCOMING,
    ]);

    // Reemplazar el fake global para poder hacer aserciones detalladas
    Http::fake([
        '*' => Http::response(['messages' => [['id' => 'any-id']]], 200),
    ]);

    $service = new WhatsAppService;
    $service->markAsRead($message);

    // Estado del modelo
    expect($message->status)->toBe(MessageStatus::READ);

    $expectedUrl = config('whatsapp.base_url').'/'.config('whatsapp.graph_version').'/'.$this->phoneNumber->whatsapp_id.'/messages';

    // Asegurar que se envió exactamente una petición
    Http::assertSentCount(1);

    // Asegurar que la petición tiene lo esperado
    Http::assertSent(function (Request $request) use ($expectedUrl, $message) {
        $json = $request->data(); // body enviado como array

        return
            $request->url() === $expectedUrl &&
            $request->method() === 'POST' &&
            $request->hasHeader('Authorization') &&
            ! empty($request->header('Authorization')[0]) &&
            str_contains($request->header('Authorization')[0], $this->token->access_token) &&
            $json['messaging_product'] === 'whatsapp' &&
            $json['status'] === 'read' &&
            $json['message_id'] === $message->wa_message_id;
    });
});

class CustomApiPhoneNumberForTest extends ApiPhoneNumber
{
    public static $customUsed = false;

    public static function firstOrCreate(array $attributes, array $values = [])
    {
        self::$customUsed = true;

        // Call base ApiPhoneNumber model directly to avoid recursion
        return ApiPhoneNumber::firstOrCreate($attributes, $values);
    }
}

it('uses custom ApiPhoneNumber model if configured', function () {
    config(['whatsapp.apiphone_model' => CustomApiPhoneNumberForTest::class]);

    Event::fake();
    $payload = getWebhookTextPayloadArray();
    $this->withoutMiddleware(VerifyMetaSignature::class);
    $this->postJson('/whatsapp/webhook', $payload);

    $stored = WhatsAppMessage::first();
    expect($stored)->not->toBeNull();
    expect($stored->apiPhoneNumber)->not->toBeNull();
    expect($stored->apiPhoneNumber)->toBeInstanceOf(CustomApiPhoneNumberForTest::class);
});

it('allows request with valid signature', function () {
    $payloadArray = getWebhookTextPayloadArray();
    $rawPayload = json_encode($payloadArray);
    $appSecret = $this->metaApp->app_secret;
    $signature = hash_hmac('sha256', $rawPayload, $appSecret);
    $headers = [
        'X-Hub-Signature-256' => 'sha256='.$signature,
        'Content-Type' => 'application/json',
    ];
    // Middleware enabled by default
    $response = $this->postJson('/whatsapp/webhook', $payloadArray, $headers);
    $response->assertStatus(200); // 200 because payload is valid and signature is accepted
});

it('rejects request with missing signature', function () {
    $payloadArray = getWebhookTextPayloadArray();
    $headers = [
        'Content-Type' => 'application/json',
    ];
    // Middleware enabled by default
    $response = $this->postJson('/whatsapp/webhook', $payloadArray, $headers);
    $response->assertStatus(401);
    $response->assertSee('Missing signature');
});

it('rejects request with invalid signature', function () {
    $payloadArray = getWebhookTextPayloadArray();
    $headers = [
        'X-Hub-Signature-256' => 'sha256=invalidsignature',
        'Content-Type' => 'application/json',
    ];
    // Middleware enabled by default
    $response = $this->postJson('/whatsapp/webhook', $payloadArray, $headers);
    $response->assertStatus(401);
    $response->assertSee('Invalid signature');
});

it('logs webhook request and response for unauthorized requests', function () {
    config(['whatsapp.webhook_log.enabled' => true]);

    $payloadArray = getWebhookTextPayloadArray();

    Log::shouldReceive('driver')
        ->with(config('whatsapp.log_driver', 'single'))
        ->andReturnSelf()
        ->atLeast()
        ->once();

    Log::shouldReceive('info')
        ->once()
        ->withArgs(function ($message, $context) {
            return $message === 'Webhook request handled'
                && ($context['path'] ?? null) === '/whatsapp/webhook'
                && ($context['response_status'] ?? null) === 401
                && isset($context['request_body'])
                && array_key_exists('response_body', $context);
        });

    $response = $this->postJson('/whatsapp/webhook', $payloadArray, [
        'Content-Type' => 'application/json',
    ]);

    $response->assertStatus(401);
});

it('does not log webhook traffic when webhook log is disabled', function () {
    config(['whatsapp.webhook_log.enabled' => false]);

    $payloadArray = getWebhookTextPayloadArray();

    Log::shouldReceive('driver')->never();
    Log::shouldReceive('info')->never();

    $response = $this->postJson('/whatsapp/webhook', $payloadArray, [
        'Content-Type' => 'application/json',
    ]);

    $response->assertStatus(401);
});

it('sends outgoing message using recipient field when contact has no phone number', function () {
    $contact = Contact::factory()->bsuidOnly()->create([
        'api_phone_id' => $this->phoneNumber->id,
        'user_id' => 'CO.99887766554433221100',
    ]);

    Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.bsuid-response']]], 200)]);

    $msg = Text::make($contact, 'Hola BSUID', false, $this->phoneNumber);
    $msg->save();

    $service = new WhatsAppService;
    $result = $service->send($msg);

    expect($result)->toBeTrue();

    Http::assertSent(function (Request $request) {
        $body = $request->data();

        return ! isset($body['to'])
            && isset($body['recipient'])
            && $body['recipient'] === 'CO.99887766554433221100';
    });
});

class RaceConditionContactForTest extends Contact
{
    public static $createAttempts = 0;

    public static function create(array $attributes = [])
    {
        static::$createAttempts++;

        if (static::$createAttempts === 1) {
            Contact::create($attributes);

            throw new UniqueConstraintViolationException(
                'mysql',
                'insert into `whatsapp_contacts` ...',
                [],
                new Exception('Duplicate entry for key whatsapp_contacts_api_phone_id_wa_id_unique')
            );
        }

        return Contact::create($attributes);
    }
}

it('recovers from a unique constraint race when creating a contact via webhook', function () {
    config(['whatsapp.contact_model' => RaceConditionContactForTest::class]);

    Event::fake();
    $payload = getWebhookTextPayloadArray();
    $this->withoutMiddleware(VerifyMetaSignature::class);

    $response = $this->postJson('/whatsapp/webhook', $payload);
    $response->assertStatus(200);

    $this->assertDatabaseCount('whatsapp_contacts', 1);
    $this->assertDatabaseHas('whatsapp_contacts', [
        'wa_id' => '573000000001',
        'user_id' => 'CO.13491208655302741918',
    ]);

    $stored = WhatsAppMessage::where('wa_message_id', 'wamid.HBgMNTczMDA3ODIwNzYyFQIAEhgWM0VCMDBCMDUwMEI5M0E1MjE1RDEyOAA=')->first();
    expect($stored)->not->toBeNull();
    expect($stored->contact)->not->toBeNull();
});

it('can recieve errors via webhook', function () {
    $this->withoutMiddleware(VerifyMetaSignature::class);
    $stubPath = realpath(__DIR__.'/../../stubs/webhook_failed_to_be_delivered.json');
    $this->assertNotFalse($stubPath, 'Stub file not found');
    $payload = json_decode(file_get_contents($stubPath), true);
    $this->assertIsArray($payload, 'Payload JSON invalid');

    $message = WhatsAppMessage::factory()->create([
        'wa_message_id' => 'wamid.fiailed_to_be_delivered',
        'status' => MessageStatus::SENT,
    ]);

    $response = $this->post('/whatsapp/webhook', $payload);
    $response->assertStatus(200);

    $message->refresh();

    $error = WhatsAppMessageError::first();
    expect($error)->not()->toBeNull();

    expect($message->status)->toBe(MessageStatus::FAILED);
    expect($message->errors->first())->toBeInstanceOf(WhatsAppMessageError::class);
    expect($message->errors->first()->code)->toBe('131049');
    expect($error->Message)->not()->toBeNull();
    expect($error->Message)->toBeInstanceOf(WhatsAppMessage::class);
});
