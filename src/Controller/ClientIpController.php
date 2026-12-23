<?php

declare(strict_types=1);

namespace SmolCms\Controller;

use SmolCms\Data\Constant\HttpContentType;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\EmptyRequest;
use SmolCms\Data\Response\Response;

/**
 * Public endpoint that echoes the resolved client address as plain text.
 *
 * The request's client address already applies the TRUSTED_PROXIES boundary:
 * REMOTE_ADDR is authoritative unless that peer is trusted, in which case the
 * right-most X-Forwarded-For entry is used.
 */
readonly class ClientIpController
{
    public function getAction(EmptyRequest $request): Response
    {
        $clientAddress = $request->rawRequest->clientAddress;
        if ($clientAddress === null || filter_var($clientAddress, FILTER_VALIDATE_IP) === false) {
            return new Response(HttpStatus::INTERNAL_SERVER_ERROR);
        }

        return new Response(
            content: $clientAddress,
            headers: [
                HttpHeader::CONTENT_TYPE->value => HttpContentType::TEXT_PLAIN_UTF_8->value,
            ],
        );
    }
}
