<?php

namespace LaravelWhatsApp\Enums;

enum MessageStatus: string
{
    case SENDING = 'sending';
    case SENT = 'sent';
    case DELIVERED = 'delivered';
    case READ = 'read';
    case FAILED = 'failed';

    /**
     * Whether a status received from Meta may replace this one.
     * Webhooks can arrive out of order, so a message never goes back to an earlier stage.
     */
    public function canBeReplacedBy(self $new): bool
    {
        return match ($this) {
            self::SENDING => true,
            self::SENT => $new !== self::SENDING,
            self::DELIVERED => in_array($new, [self::DELIVERED, self::READ], true),
            self::READ => $new === self::READ,
            self::FAILED => in_array($new, [self::FAILED, self::DELIVERED, self::READ], true),
        };
    }
}
