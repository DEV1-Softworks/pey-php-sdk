<?php

declare(strict_types=1);

namespace Dev1\Pey\Exception;

/**
 * The HTTP exchange with Pey failed before a complete response was received:
 * DNS, connection, TLS, timeout or a broken response stream.
 *
 * The underlying client exception is not chained as `previous` on purpose:
 * PSR-18 exceptions keep the request, and the request carries the
 * Authorization header. Its class and a sanitized message are kept instead.
 */
final class NetworkException extends PeyException
{
    private function __construct(
        string $message,
        private readonly string $method,
        private readonly string $pathTemplate,
        private readonly bool $requestMayHaveBeenProcessed,
        private readonly string $causeClass,
        private readonly bool $transient,
    ) {
        parent::__construct($message);
    }

    /**
     * @param string $causeMessage already sanitized: no secrets, no line breaks
     * @param bool   $transient    false only for a failure that trying again cannot fix. The SDK's transport
     *                             always passes true: an HTTP client's exception type does not reliably tell
     *                             such a failure from a timeout
     */
    public static function create(
        string $method,
        string $pathTemplate,
        bool $requestMayHaveBeenProcessed,
        string $causeClass,
        string $causeMessage,
        bool $transient = true,
    ): self {
        $message = \sprintf('Network error during %s %s: %s', $method, $pathTemplate, $causeMessage !== '' ? $causeMessage : $causeClass);

        if ($requestMayHaveBeenProcessed) {
            $message .= ' Pey may have processed this request. Check the resource\'s state before trying again; never resend it blindly.';
        }

        return new self($message, $method, $pathTemplate, $requestMayHaveBeenProcessed, $causeClass, $transient);
    }

    public function method(): string
    {
        return $this->method;
    }

    public function pathTemplate(): string
    {
        return $this->pathTemplate;
    }

    /**
     * True when the request may have reached Pey, so its effect (a charge, a
     * payment link, a bank account) is unknown. Always true for a POST: an
     * HTTP client cannot prove that a failed request was never sent, whatever
     * exception it throws.
     */
    public function requestMayHaveBeenProcessed(): bool
    {
        return $this->requestMayHaveBeenProcessed;
    }

    /**
     * Whether trying again may succeed. Every failure the SDK's transport
     * reports is transient, whatever exception the HTTP client threw: Guzzle,
     * for example, reports some timeouts and broken connections as request
     * errors. Only GET requests are retried automatically. For a POST, check
     * requestMayHaveBeenProcessed() and never resend it blindly.
     */
    public function isTransient(): bool
    {
        return $this->transient;
    }

    /**
     * The class of the underlying PSR-18 or stream exception.
     */
    public function causeClass(): string
    {
        return $this->causeClass;
    }
}
