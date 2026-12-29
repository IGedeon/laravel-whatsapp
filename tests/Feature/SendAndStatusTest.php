<?php

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use LaravelWhatsApp\Enums\MessageDirection;
use LaravelWhatsApp\Enums\MessageStatus;
use LaravelWhatsApp\Enums\MessageType;
use LaravelWhatsApp\Events\WhatsAppMessageStatusChange;
use LaravelWhatsApp\Http\Middleware\VerifyMetaSignature;
use LaravelWhatsApp\Models\AccessToken;
use LaravelWhatsApp\Models\ApiPhoneNumber;
use LaravelWhatsApp\Models\MetaApp;
use LaravelWhatsApp\Models\WhatsAppMessage;

beforeEach(function () {
    $this->phoneNumber = ApiPhoneNumber::factory()->create(['whatsapp_id' => 'test-phone-number-id']);
    $token = AccessToken::factory()->create(['meta_app_id' => MetaApp::factory()->create()->id]);
    $this->phoneNumber->businessAccount->accessTokens()->attach($token->id);

    $this->createMessage = fn (array $attributes = []) => WhatsAppMessage::factory()->create(array_merge([
        'api_phone_number_id' => $this->phoneNumber->id,
        'direction' => MessageDirection::OUTGOING,
        'type' => MessageType::TEXT,
        'status' => null,
        'wa_message_id' => null,
    ], $attributes));

    $this->receiveStatus = function (string $status, array $extra = []) {
        $this->withoutMiddleware(VerifyMetaSignature::class);

        return $this->postJson('/whatsapp/webhook', [
            'object' => 'whatsapp_business_account',
            'entry' => [['changes' => [[
                'field' => 'messages',
                'value' => [
                    'metadata' => ['phone_number_id' => 'test-phone-number-id', 'display_phone_number' => '15550783881'],
                    'statuses' => [array_merge(['id' => 'wamid.1', 'status' => $status], $extra)],
                ],
            ]]]],
        ])->assertOk();
    };

    $this->failConnectionWith = function (int $errno) {
        $this->attempts = 0;
        Http::fake(function () use ($errno) {
            $this->attempts++;

            throw new ConnectException('cURL error '.$errno, new PsrRequest('POST', 'https://graph.facebook.com'), null, ['errno' => $errno]);
        });
    };
});

it('does not retry a message after a timeout', function () {
    ($this->failConnectionWith)(CURLE_OPERATION_TIMEDOUT);
    $message = ($this->createMessage)();

    expect(fn () => $message->send())->toThrow(ConnectionException::class)
        ->and($this->attempts)->toBe(1)
        ->and($message->fresh()->status)->toBe(MessageStatus::SENDING);
});

it('retries a message when the connection was never established', function () {
    ($this->failConnectionWith)(CURLE_COULDNT_CONNECT);

    expect(fn () => ($this->createMessage)()->send())->toThrow(ConnectionException::class)
        ->and($this->attempts)->toBe(3);
});

it('does not retry a message after a rejection or a server error', function (int $status) {
    Http::fake(['*' => Http::response(['error' => ['message' => 'Failed', 'code' => 1]], $status)]);
    $message = ($this->createMessage)()->send();

    expect($message->status)->toBe(MessageStatus::FAILED);
    Http::assertSentCount(1);
})->with([400, 500]);

it('retries a message after rate limiting', function () {
    Http::fake(['*' => Http::sequence()
        ->push(['error' => ['message' => 'Rate limit']], 429)
        ->push(['messages' => [['id' => 'wamid.1']]]),
    ]);
    $message = ($this->createMessage)()->send();

    expect($message->status)->toBe(MessageStatus::SENT)
        ->and($message->wa_message_id)->toBe('wamid.1');
    Http::assertSentCount(2);
});

it('ignores a status that arrives late', function (MessageStatus $current, string $late) {
    $message = ($this->createMessage)(['wa_message_id' => 'wamid.1', 'status' => $current]);
    Event::fake([WhatsAppMessageStatusChange::class]);

    ($this->receiveStatus)($late, ['pricing' => ['billable' => true, 'category' => 'marketing']]);

    expect($message->fresh()->status)->toBe($current)
        ->and($message->fresh()->pricing_category)->toBe('marketing');
    Event::assertNotDispatched(WhatsAppMessageStatusChange::class);
})->with([
    [MessageStatus::READ, 'delivered'],
    [MessageStatus::READ, 'sent'],
    [MessageStatus::DELIVERED, 'sent'],
    [MessageStatus::DELIVERED, 'failed'],
]);

it('applies a status that moves the message forward', function (MessageStatus $current, string $new) {
    $message = ($this->createMessage)(['wa_message_id' => 'wamid.1', 'status' => $current]);
    $events = [];
    Event::listen(WhatsAppMessageStatusChange::class, function ($event) use (&$events) {
        $events[] = $event->newStatus->value;
    });

    ($this->receiveStatus)($new);

    expect($message->fresh()->status->value)->toBe($new)
        ->and($events)->toBe([$new]);
})->with([
    [MessageStatus::SENT, 'delivered'],
    [MessageStatus::SENT, 'failed'],
    [MessageStatus::DELIVERED, 'read'],
]);
