<?php

use Illuminate\Support\Facades\Http;
use LaravelWhatsApp\Models\AccessToken;
use LaravelWhatsApp\Models\BusinessAccount;
use LaravelWhatsApp\Models\MetaApp;
use LaravelWhatsApp\Models\Template;
use LaravelWhatsApp\Services\WhatsAppConfigureService;

class CustomTemplate extends Template {}

function templateData(string $id, array $overrides = []): array
{
    return array_merge([
        'id' => $id,
        'name' => 'template_'.$id,
        'parameter_format' => 'NAMED',
        'components' => [['type' => 'BODY', 'text' => 'Hola {{nombre}}']],
        'language' => 'es_CO',
        'status' => 'APPROVED',
        'category' => 'MARKETING',
    ], $overrides);
}

function accountWithToken(): BusinessAccount
{
    $account = BusinessAccount::factory()->create(['whatsapp_id' => 'waba-1']);
    $token = AccessToken::factory()->create(['meta_app_id' => MetaApp::factory()->create()->id]);
    $account->accessTokens()->attach($token->id);

    return $account;
}

function configureWithTemplatePages(array $nextPages): array
{
    $sequence = Http::sequence();
    foreach ($nextPages as $page) {
        $sequence->push(...$page);
    }

    Http::fake([
        '*/message_templates?*' => $sequence,
        '*/me' => Http::response(['id' => 'token-1', 'name' => 'Token']),
        '*debug_token*' => Http::response(['data' => [
            'expires_at' => 0,
            'scopes' => ['business_management', 'whatsapp_business_management', 'whatsapp_business_messaging', 'whatsapp_business_manage_events'],
        ]]),
        '*waba-1?fields=*' => Http::response([
            'id' => 'waba-1',
            'name' => 'WABA',
            'message_templates' => [
                'data' => [templateData('1')],
                'paging' => ['cursors' => ['after' => 'cursor-1'], 'next' => 'https://graph.facebook.com/next'],
            ],
        ]),
        '*/subscriptions' => Http::response(['success' => true]),
        '*/subscribed_apps' => Http::response(['success' => true]),
        '*' => Http::response(['name' => 'App']),
    ]);

    return (new WhatsAppConfigureService('token', 'waba-1', 'app-1', 'secret', 'verify'))->configure();
}

it('uses the configured template model', function () {
    config(['whatsapp.template_model' => CustomTemplate::class]);

    $account = BusinessAccount::factory()->create();
    $account->fillFromMeta(['message_templates' => ['data' => [templateData('1')]]]);

    expect($account->templates()->sole())->toBeInstanceOf(CustomTemplate::class);
});

it('refreshes a template from Meta', function () {
    $template = Template::factory()->create(['business_account_id' => accountWithToken()->id, 'whatsapp_id' => '1', 'status' => 'APPROVED']);
    Http::fake(['*' => Http::response(templateData('1', ['status' => 'PAUSED']))]);

    $template->refreshFromMeta();

    expect($template->fresh()->status)->toBe('PAUSED')
        ->and($template->fresh()->name)->toBe('template_1');
    Http::assertSent(fn ($request) => str_contains($request->url(), '/1?fields='));
});

it('keeps the stored template when Meta returns an error', function () {
    $template = Template::factory()->create(['business_account_id' => accountWithToken()->id, 'whatsapp_id' => '1', 'status' => 'APPROVED']);
    Http::fake(['*' => Http::response(['error' => ['message' => 'Object does not exist', 'code' => 100]], 400)]);

    expect(fn () => $template->refreshFromMeta())->toThrow(Exception::class, 'Object does not exist')
        ->and($template->fresh()->status)->toBe('APPROVED');
});

it('synchronizes every page of templates', function () {
    $result = configureWithTemplatePages([
        [['data' => [templateData('2')], 'paging' => ['cursors' => ['after' => 'cursor-2'], 'next' => 'https://graph.facebook.com/next']]],
        [['data' => [templateData('3')], 'paging' => ['cursors' => ['after' => 'cursor-3']]]],
    ]);

    expect($result['success'])->toBeTrue()
        ->and($result['templates_complete'])->toBeTrue()
        ->and(Template::pluck('whatsapp_id')->all())->toBe(['1', '2', '3']);
    Http::assertSent(fn ($request) => str_contains($request->url(), 'after=cursor-2'));
});

it('reports when a page of templates cannot be read', function () {
    $error = [['error' => ['message' => 'Unknown error']], 500];
    $result = configureWithTemplatePages([$error, $error, $error]);

    expect($result['success'])->toBeTrue()
        ->and($result['templates_complete'])->toBeFalse()
        ->and(Template::pluck('whatsapp_id')->all())->toBe(['1']);
});
