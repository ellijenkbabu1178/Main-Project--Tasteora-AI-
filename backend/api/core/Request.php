<?php

declare(strict_types=1);

final class RequestException extends RuntimeException
{
    public function __construct(
        string $message,
        int $statusCode = 400
    ) {
        parent::__construct(
            $message,
            $statusCode
        );
    }
}

final class Request
{
    private const MAX_BODY_SIZE = 1048576;

    private array $server;

    private array $query;

    private ?string $rawBody;

    private ?array $parsedBody = null;

    // CONSTRUCTOR

    public function __construct(
        ?array $server = null,
        ?array $query = null,
        ?string $rawBody = null
    ) {

        $this->server = $server ?? $_SERVER;

        $this->query = $query ?? $_GET;

        $this->rawBody = $rawBody;
    }

    // HTTP METHOD

    public function getMethod(): string
    {
        return strtoupper(
            $this->server['REQUEST_METHOD']
                ?? 'GET'
        );
    }

    public function isMethod(
        string $method
    ): bool {

        return $this->getMethod() ===
            strtoupper($method);
    }

    public function isGet(): bool
    {
        return $this->isMethod('GET');
    }

    public function isPost(): bool
    {
        return $this->isMethod('POST');
    }

    public function isPut(): bool
    {
        return $this->isMethod('PUT');
    }

    public function isPatch(): bool
    {
        return $this->isMethod('PATCH');
    }

    public function isDelete(): bool
    {
        return $this->isMethod('DELETE');
    }

    // REQUEST URI

    public function getUri(): string
    {
        return $this->server['REQUEST_URI']
            ?? '/';
    }

    // URL PATH

    public function getPath(): string
    {
        $uri = $this->getUri();

        if (!str_starts_with($uri, '/')) {

            throw new RequestException(
                'Invalid request URI.'
            );
        }

        $path = explode('?', $uri, 2)[0];

        if (
            preg_match('/[\x00-\x20\x7F]/', $path) ||
            str_contains($path, '\\') ||
            preg_match('/%(?![0-9a-fA-F]{2})/', $path)
        ) {

            throw new RequestException(
                'Invalid request path.'
            );
        }

        return rtrim($path, '/') ?: '/';
    }

    // REQUEST HEADERS

    public function getHeader(
        string $name,
        ?string $default = null
    ): ?string {

        $key = strtoupper(
            str_replace('-', '_', $name)
        );

        if (
            in_array(
                $key,
                ['CONTENT_TYPE', 'CONTENT_LENGTH'],
                true
            )
        ) {

            $value = $this->server[$key]
                ?? $this->server['HTTP_' . $key]
                ?? $default;

        } else {

            $value = $this->server['HTTP_' . $key]
                ?? $default;
        }

        return is_string($value)
            ? $value
            : $default;
    }

    // CONTENT TYPE

    public function getContentType(): string
    {
        $header = $this->getHeader(
            'Content-Type',
            ''
        );

        return strtolower(
            trim(
                explode(';', $header, 2)[0]
            )
        );
    }

    public function isJson(): bool
    {
        return $this->getContentType() ===
            'application/json';
    }

    // QUERY PARAMETERS

    public function getQueryParameters(): array
    {
        return $this->query;
    }

    public function getQuery(
        string $key,
        mixed $default = null
    ): mixed {

        return array_key_exists(
            $key,
            $this->query
        )
            ? $this->query[$key]
            : $default;
    }

    public function hasQuery(
        string $key
    ): bool {

        return array_key_exists(
            $key,
            $this->query
        );
    }

    // RAW REQUEST BODY

    public function getRawBody(): string
    {
        $contentLength = $this->getHeader(
            'Content-Length'
        );

        if ($contentLength !== null) {

            if (
                !preg_match(
                    '/^\d+$/D',
                    $contentLength
                )
            ) {

                throw new RequestException(
                    'Invalid Content-Length header.'
                );
            }

            if (
                (float) $contentLength >
                    self::MAX_BODY_SIZE
            ) {

                throw new RequestException(
                    'Request body is too large.',
                    413
                );
            }
        }

        if ($this->rawBody === null) {

            $body = file_get_contents(
                'php://input',
                false,
                null,
                0,
                self::MAX_BODY_SIZE + 1
            );

            if ($body === false) {

                throw new RequestException(
                    'Unable to read request body.'
                );
            }

            $this->rawBody = $body;
        }

        if (
            strlen($this->rawBody) >
                self::MAX_BODY_SIZE
        ) {

            throw new RequestException(
                'Request body is too large.',
                413
            );
        }

        return $this->rawBody;
    }

    // PARSE JSON BODY

    public function getJsonBody(): array
    {
        if ($this->parsedBody !== null) {

            return $this->parsedBody;
        }

        $rawBody = $this->getRawBody();

        if (trim($rawBody) === '') {

            $this->parsedBody = [];

            return $this->parsedBody;
        }

        if (!$this->isJson()) {

            throw new RequestException(
                'Content-Type must be application/json.',
                415
            );
        }

        try {

            $decoded = json_decode(
                $rawBody,
                false,
                64,
                JSON_THROW_ON_ERROR |
                JSON_BIGINT_AS_STRING
            );

            if (!$decoded instanceof stdClass) {

                throw new RequestException(
                    'JSON body must be an object.'
                );
            }

            $this->parsedBody = json_decode(
                $rawBody,
                true,
                64,
                JSON_THROW_ON_ERROR |
                JSON_BIGINT_AS_STRING
            );

            return $this->parsedBody;

        } catch (JsonException $e) {

            throw new RequestException(
                'Invalid JSON request body.'
            );
        }
    }

    // REQUEST BODY ALIAS

    public function getBody(): array
    {
        return $this->getJsonBody();
    }

    // RETRIEVE BODY FIELD

    public function input(
        string $key,
        mixed $default = null
    ): mixed {

        $body = $this->getBody();

        return array_key_exists($key, $body)
            ? $body[$key]
            : $default;
    }

    public function hasInput(
        string $key
    ): bool {

        return array_key_exists(
            $key,
            $this->getBody()
        );
    }

    // RETURN SELECTED FIELDS

    public function only(
        array $fields
    ): array {

        return array_intersect_key(
            $this->getBody(),
            array_flip($fields)
        );
    }

    // EXCLUDE SELECTED FIELDS

    public function except(
        array $fields
    ): array {

        return array_diff_key(
            $this->getBody(),
            array_flip($fields)
        );
    }

    // REQUIRED FIELD CHECKING

    public function requireFields(
        array $fields
    ): array {

        $body = $this->getBody();

        $errors = [];

        foreach ($fields as $field) {

            if (
                !array_key_exists($field, $body) ||
                $body[$field] === null ||
                (
                    is_string($body[$field]) &&
                    trim($body[$field]) === ''
                )
            ) {

                $errors[$field] =
                    ucfirst($field) .
                    ' is required.';
            }
        }

        return $errors;
    }

    // INTEGER VALIDATION

    public static function validateInteger(
        mixed $value,
        int $minimum = 1,
        int $maximum = 2147483647
    ): int {

        if ($minimum > $maximum) {

            throw new InvalidArgumentException(
                'Invalid integer validation range.'
            );
        }

        if (
            !is_int($value) &&
            !(
                is_string($value) &&
                preg_match(
                    '/^(?:0|-?[1-9]\d*)$/D',
                    $value
                )
            )
        ) {

            throw new RequestException(
                'Value must be an integer.',
                422
            );
        }

        $result = filter_var(
            $value,
            FILTER_VALIDATE_INT,
            [
                'options' => [
                    'min_range' => $minimum,
                    'max_range' => $maximum
                ]
            ]
        );

        if ($result === false) {

            throw new RequestException(
                "Integer must be between " .
                "$minimum and $maximum.",
                422
            );
        }

        return $result;
    }

    // INTEGER QUERY PARAMETER

    public function getQueryInteger(
        string $key,
        int $default = 1,
        int $minimum = 1,
        int $maximum = 2147483647
    ): int {

        return self::validateInteger(
            $this->getQuery($key, $default),
            $minimum,
            $maximum
        );
    }

    // BOOLEAN VALIDATION

    public static function validateBoolean(
        mixed $value
    ): bool {

        if (is_bool($value)) {

            return $value;
        }

        if (
            $value === 1 ||
            $value === '1' ||
            $value === 'true'
        ) {

            return true;
        }

        if (
            $value === 0 ||
            $value === '0' ||
            $value === 'false'
        ) {

            return false;
        }

        throw new RequestException(
            'Value must be a valid boolean.',
            422
        );
    }

    public function getQueryBoolean(
        string $key,
        bool $default = false
    ): bool {

        return self::validateBoolean(
            $this->getQuery($key, $default)
        );
    }

    // PAGINATION

    public function getPagination(): array
    {
        return [
            'page' => $this->getQueryInteger(
                'page',
                1,
                1,
                100000
            ),

            'limit' => $this->getQueryInteger(
                'limit',
                10,
                1,
                100
            )
        ];
    }

    // CLIENT IP ADDRESS

    public function getClientIp(): ?string
    {
        $ip = $this->server['REMOTE_ADDR']
            ?? null;

        if (
            !is_string($ip) ||
            filter_var(
                $ip,
                FILTER_VALIDATE_IP
            ) === false
        ) {

            return null;
        }

        return $ip;
    }

    // HTTPS DETECTION

    public function isSecure(): bool
    {
        $https = strtolower(
            (string) (
                $this->server['HTTPS'] ?? ''
            )
        );

        return $https === 'on' ||
            $https === '1';
    }

    // MAXIMUM REQUEST SIZE

    public static function getMaxBodySize(): int
    {
        return self::MAX_BODY_SIZE;
    }
}
