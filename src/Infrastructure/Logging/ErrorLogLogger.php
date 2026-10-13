<?php

declare(strict_types=1);

namespace App\Infrastructure\Logging;

use Psr\Log\AbstractLogger;
use Stringable;
use Throwable;

final class ErrorLogLogger extends AbstractLogger
{
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $exception = $context['exception'] ?? null;
        unset($context['exception']);

        if ($exception instanceof Throwable) {
            $context['exception_class'] = $exception::class;
            $context['exception_message'] = $exception->getMessage();
            $context['stack_trace'] = $exception->getTraceAsString();
        }

        error_log(json_encode([
            'level' => $level,
            'message' => (string) $message,
            'context' => $context,
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
