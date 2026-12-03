<?php

declare(strict_types=1);

namespace XpayZ;

/**
 * An error answer from the XpayZ API, or a network failure (code "network_error", status 0).
 */
class ApiError extends \RuntimeException
{
    /** @var string XpayZ's error code, for example "below_minimum". */
    public $errorCode;
    /** @var int HTTP status, 0 for network trouble. */
    public $status;
    /** @var string|null Plain-language detail, when XpayZ gives one. */
    public $detail;
    /** @var string|null Quote this to XpayZ support. */
    public $requestId;

    public function __construct(string $errorCode, int $status, ?string $detail = null, ?string $requestId = null)
    {
        parent::__construct($detail !== null ? $errorCode . ': ' . $detail : $errorCode, $status);
        $this->errorCode = $errorCode;
        $this->status = $status;
        $this->detail = $detail;
        $this->requestId = $requestId;
    }

    /** True when the same request may succeed later (network trouble, rate limit, XpayZ busy). */
    public function isTransient(): bool
    {
        return $this->status === 0 || $this->status === 408 || $this->status === 429 || $this->status >= 500;
    }
}
