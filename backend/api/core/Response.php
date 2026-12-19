<?php

declare(strict_types=1);

final class Response
{
    // HTTP STATUS CODES

    public const OK = 200;
    public const CREATED = 201;
    public const NO_CONTENT = 204;

    public const BAD_REQUEST = 400;
    public const UNAUTHORIZED = 401;
    public const FORBIDDEN = 403;
    public const NOT_FOUND = 404;
    public const METHOD_NOT_ALLOWED = 405;
    public const CONFLICT = 409;
    public const UNSUPPORTED_MEDIA_TYPE = 415;
    public const VALIDATION_ERROR = 422;
    public const TOO_MANY_REQUESTS = 429;

    public const INTERNAL_SERVER_ERROR = 500;
    public const SERVICE_UNAVAILABLE = 503;

    // BUILD SUCCESS RESPONSE

    public static function buildSuccess(
        mixed $data = null,
        string $message = 'Request successful.',
        ?array $meta = null
    ): array {

        $response = [
            'success' => true,
            'message' => $message,
            'data' => $data
        ];

        if ($meta !== null) {
            $response['meta'] = $meta;
        }

        return $response;
    }

    // BUILD ERROR RESPONSE

    public static function buildError(
        string $message,
        ?array $errors = null
    ): array {

        return [
            'success' => false,
            'message' => $message,
            'errors' => $errors
        ];
    }

    // ENCODE JSON

    public static function encode(
        array $response
    ): string {

        return json_encode(
            $response,
            JSON_UNESCAPED_UNICODE |
            JSON_UNESCAPED_SLASHES |
            JSON_THROW_ON_ERROR
        );
    }

    // SEND RESPONSE HEADERS

    private static function sendHeaders(
        int $statusCode
    ): void {

        http_response_code($statusCode);

        header(
            'Content-Type: application/json; charset=utf-8'
        );

        header(
            'X-Content-Type-Options: nosniff'
        );

        header(
            'Cache-Control: no-store'
        );
    }

    // SEND JSON RESPONSE

    public static function json(
        array $response,
        int $statusCode = self::OK
    ): never {

        if (
            $statusCode < 200 ||
            $statusCode > 599 ||
            $statusCode === 204 ||
            $statusCode === 205 ||
            $statusCode === 304
        ) {

            throw new InvalidArgumentException(
                'Invalid status code for JSON response.'
            );
        }

        try {

            $json = self::encode($response);

        } catch (JsonException $e) {

            error_log(
                'API JSON encoding failed: ' .
                $e->getMessage()
            );

            $statusCode =
                self::INTERNAL_SERVER_ERROR;

            $json = '{"success":false,' .
                '"message":"Internal server error.",' .
                '"errors":null}';
        }

        self::sendHeaders($statusCode);

        echo $json;

        exit;
    }

    // SUCCESS RESPONSE

    public static function success(
        mixed $data = null,
        string $message = 'Request successful.',
        int $statusCode = self::OK,
        ?array $meta = null
    ): never {

        self::json(
            self::buildSuccess(
                $data,
                $message,
                $meta
            ),
            $statusCode
        );
    }

    // RESOURCE CREATED

    public static function created(
        mixed $data = null,
        string $message = 'Resource created successfully.'
    ): never {

        self::success(
            $data,
            $message,
            self::CREATED
        );
    }

    // EMPTY RESPONSE

    public static function noContent(): never
    {
        http_response_code(self::NO_CONTENT);

        header('Cache-Control: no-store');

        header('X-Content-Type-Options: nosniff');

        header_remove('Content-Type');

        exit;
    }

    // GENERAL ERROR RESPONSE

    public static function error(
        string $message,
        int $statusCode = self::BAD_REQUEST,
        ?array $errors = null
    ): never {

        self::json(
            self::buildError(
                $message,
                $errors
            ),
            $statusCode
        );
    }

    // BAD REQUEST

    public static function badRequest(
        string $message = 'Invalid request.'
    ): never {

        self::error(
            $message,
            self::BAD_REQUEST
        );
    }

    // AUTHENTICATION REQUIRED

    public static function unauthorized(
        string $message = 'Authentication required.'
    ): never {

        self::error(
            $message,
            self::UNAUTHORIZED
        );
    }

    // ACCESS DENIED

    public static function forbidden(
        string $message = 'Access denied.'
    ): never {

        self::error(
            $message,
            self::FORBIDDEN
        );
    }

    // RESOURCE NOT FOUND

    public static function notFound(
        string $message = 'Resource not found.'
    ): never {

        self::error(
            $message,
            self::NOT_FOUND
        );
    }

    // METHOD NOT ALLOWED

    public static function methodNotAllowed(
        array $allowedMethods
    ): never {

        $validMethods = [
            'GET',
            'POST',
            'PUT',
            'PATCH',
            'DELETE',
            'HEAD',
            'OPTIONS'
        ];

        $methods = [];

        foreach ($allowedMethods as $method) {

            if (
                !is_string($method) ||
                !in_array(
                    $method,
                    $validMethods,
                    true
                )
            ) {

                throw new InvalidArgumentException(
                    'Invalid HTTP method.'
                );
            }

            $methods[] = $method;
        }

        $methods = array_values(
            array_unique($methods)
        );

        header(
            'Allow: ' . implode(', ', $methods)
        );

        self::error(
            'HTTP method not allowed.',
            self::METHOD_NOT_ALLOWED
        );
    }

    // RESOURCE CONFLICT

    public static function conflict(
        string $message = 'Resource conflict.'
    ): never {

        self::error(
            $message,
            self::CONFLICT
        );
    }

    // UNSUPPORTED CONTENT TYPE

    public static function unsupportedMediaType(
        string $message = 'Unsupported content type.'
    ): never {

        self::error(
            $message,
            self::UNSUPPORTED_MEDIA_TYPE
        );
    }

    // VALIDATION ERROR

    public static function validationError(
        array $errors,
        string $message = 'Validation failed.'
    ): never {

        self::error(
            $message,
            self::VALIDATION_ERROR,
            $errors
        );
    }

    // RATE LIMIT ERROR

    public static function tooManyRequests(
        int $retryAfter = 60
    ): never {

        if ($retryAfter < 1) {

            throw new InvalidArgumentException(
                'Retry duration must be positive.'
            );
        }

        header(
            'Retry-After: ' . $retryAfter
        );

        self::error(
            'Too many requests. Please try again later.',
            self::TOO_MANY_REQUESTS
        );
    }

    // INTERNAL SERVER ERROR

    public static function serverError(): never
    {
        self::error(
            'An unexpected server error occurred.',
            self::INTERNAL_SERVER_ERROR
        );
    }

    // SERVICE UNAVAILABLE

    public static function serviceUnavailable(): never
    {
        self::error(
            'Service temporarily unavailable.',
            self::SERVICE_UNAVAILABLE
        );
    }

    // PAGINATED RESPONSE

    public static function paginated(
        array $records,
        array $pagination,
        string $message = 'Records retrieved successfully.'
    ): never {

        self::success(
            $records,
            $message,
            self::OK,
            [
                'pagination' => $pagination
            ]
        );
    }
}
