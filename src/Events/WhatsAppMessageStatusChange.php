<?php

namespace LaravelWhatsApp\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use LaravelWhatsApp\Enums\MessageStatus;
use LaravelWhatsApp\Models\WhatsAppMessage;

class WhatsAppMessageStatusChange implements ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public WhatsAppMessage $message,
        public ?MessageStatus $newStatus,
        public ?MessageStatus $oldStatus,
    ) {}
}
