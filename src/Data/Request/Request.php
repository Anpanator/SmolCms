<?php

declare(strict_types=1);

namespace SmolCms\Data\Request;


use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpContentType;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;

readonly class Request
{

    public function __construct(
        public Url        $url,
        public HttpMethod $method,
        public array      $headers = [],
        public ?array     $postParams = null,
        public ?array     $getParams = null,
        public ?array $files = null,
        public ?string $contentType = null,
        public bool $bodyPresent = false,
        public ?string $clientAddress = null,
    )
    {
    }

    /**
     * Returns the request's media type, preferring the value recorded by
     * RequestFactory and falling back to the raw header for synthesized requests.
     */
    public function getContentType(): ?string
    {
        if ($this->contentType !== null && trim($this->contentType) !== '') {
            return $this->contentType;
        }

        foreach ($this->headers as $name => $value) {
            if (is_string($name)
                && strcasecmp($name, HttpHeader::CONTENT_TYPE->value) === 0
                && is_string($value)
            ) {
                return $value;
            }
        }

        return null;
    }

    public function isJsonContentType(): bool
    {
        $contentType = $this->getContentType();
        if ($contentType === null) {
            return false;
        }

        $mediaType = strtolower(trim(explode(';', $contentType, 2)[0]));
        return $mediaType === HttpContentType::JSON->value || str_ends_with($mediaType, '+json');
    }
}
