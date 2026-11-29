<?php

namespace Opotopo\SellerApi\WooCommerce\Http;

use OpotopoSellerApiVendor\Psr\Http\Client\ClientInterface;
use OpotopoSellerApiVendor\Psr\Http\Message\RequestInterface;
use OpotopoSellerApiVendor\Psr\Http\Message\ResponseFactoryInterface;
use OpotopoSellerApiVendor\Psr\Http\Message\ResponseInterface;
use OpotopoSellerApiVendor\Psr\Http\Message\StreamFactoryInterface;

final class WordPressClient implements ClientInterface
{
    public function __construct(
        private readonly ResponseFactoryInterface $responses,
        private readonly StreamFactoryInterface $streams,
        private readonly int $timeout,
    ) {}

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $headers = [];
        foreach ($request->getHeaders() as $name => $values) {
            $headers[$name] = implode(', ', $values);
        }
        $result = wp_remote_request((string) $request->getUri(), [
            'method' => $request->getMethod(),
            'headers' => $headers,
            'body' => (string) $request->getBody(),
            'timeout' => $this->timeout,
            'httpversion' => $request->getProtocolVersion(),
        ]);
        if (is_wp_error($result)) {
            throw new NetworkFailure($request, $result->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }
        $response = $this->responses->createResponse(
            (int) wp_remote_retrieve_response_code($result),
            wp_remote_retrieve_response_message($result),
        );
        $received = wp_remote_retrieve_headers($result);
        foreach (is_array($received) ? $received : $received->getAll() as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        return $response->withBody($this->streams->createStream(wp_remote_retrieve_body($result)));
    }
}
