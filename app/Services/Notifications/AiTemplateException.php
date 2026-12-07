<?php

namespace App\Services\Notifications;

use RuntimeException;

/**
 * AI template generation failed; the message is safe to show to the user.
 */
class AiTemplateException extends RuntimeException {}
