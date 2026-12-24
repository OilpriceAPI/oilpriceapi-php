<?php

declare(strict_types=1);

namespace OilPriceAPI;

use OilPriceAPI\Http\HttpResponse;

/**
 * Proactive billing warning parsed from OilPriceAPI response headers.
 *
 * Emitted on 2xx responses (and 402 payment_failed responses) via
 * `X-OilPriceAPI-Billing-Status` and `X-OilPriceAPI-Billing-Action` so
 * integrations can alert operators before an account loses API access.
 */
final class BillingWarning
{
    public const STATUS_HEADER = 'X-OilPriceAPI-Billing-Status';
    public const ACTION_HEADER = 'X-OilPriceAPI-Billing-Action';

    public function __construct(
        public readonly string $status,
        public readonly ?string $actionUrl,
        public readonly string $path,
        public readonly int $statusCode,
    ) {
    }

    /**
     * Extract a billing warning from an HTTP response, or null when absent.
     */
    public static function fromHttpResponse(HttpResponse $response, string $path): ?self
    {
        $status = $response->header(self::STATUS_HEADER);
        if ($status === null || trim($status) === '') {
            return null;
        }

        $action = $response->header(self::ACTION_HEADER);
        $actionUrl = ($action !== null && trim($action) !== '') ? trim($action) : null;

        return new self(
            status: trim($status),
            actionUrl: $actionUrl,
            path: $path,
            statusCode: $response->statusCode,
        );
    }

    /**
     * @return array{status: string, action_url: ?string, path: string, status_code: int}
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'action_url' => $this->actionUrl,
            'path' => $this->path,
            'status_code' => $this->statusCode,
        ];
    }
}
