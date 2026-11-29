<?php

namespace App\Domain\Lms\Connectors\Support;

use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * A platform call that failed or a platform that is not configured for its driver. The
 * message names the driver and the step and carries the platform's own error text (never
 * the credentials), so the sync log says what to fix.
 */
class LmsConnectorException extends RuntimeException
{
    public static function configuration(string $driver, string $message): self
    {
        return new self("[{$driver}] {$message}");
    }

    public static function request(string $driver, string $step, Response $response, ?string $detail = null): self
    {
        $detail ??= self::detail($response);

        return new self("[{$driver}] {$step} failed: HTTP {$response->status()}".($detail === '' ? '' : " {$detail}"));
    }

    public static function platform(string $driver, string $step, string $detail): self
    {
        return new self("[{$driver}] {$step} failed: {$detail}");
    }

    private static function detail(Response $response): string
    {
        $json = $response->json();

        if (is_array($json)) {
            foreach (['message', 'detail', 'error_description', 'developer_message', 'error', 'Message'] as $key) {
                if (isset($json[$key]) && is_scalar($json[$key])) {
                    return mb_substr((string) $json[$key], 0, 300);
                }
            }
        }

        return mb_substr(trim(strip_tags($response->body())), 0, 300);
    }
}
