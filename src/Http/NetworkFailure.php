<?php

namespace Opotopo\SellerApi\WooCommerce\Http;

use OpotopoSellerApiVendor\Psr\Http\Client\NetworkExceptionInterface;
use OpotopoSellerApiVendor\Psr\Http\Message\RequestInterface;
use RuntimeException;

final class NetworkFailure extends RuntimeException implements NetworkExceptionInterface
{
    public function __construct(private readonly RequestInterface $request, string $message)
    {
        parent::__construct($message);
    }

    public function getRequest(): RequestInterface
    {
        return $this->request;
    }
}
