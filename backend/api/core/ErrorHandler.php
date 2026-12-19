<?php

declare(strict_types=1);

require_once __DIR__ . '/Response.php';
require_once __DIR__ . '/Request.php';

// CUSTOM API EXCEPTION

final class ApiException extends RuntimeException
{
    private ?array $errors;

    public function __construct(
        string $message,
        int $statusCode = 400,
        ?array $errors = null
    ) {
        if ($statusCode < 400 || $statusCode > 599) {
            throw new InvalidArgumentException(
                'Invalid API error status code.'
            );
        }

        parent::__construct($message, $statusCode);

        $this->errors = $errors;
    }

    public function getErrors(): ?array
    {
        return $this->errors;
    }
}

// CENTRAL ERROR HANDLER

final class ErrorHandler
{
    private static bool $registered = false;

    private const STATUS_MESSAGES = [
        400 => 'Bad request.',
        401 => 'Authentication required.',
        403 => 'Access denied.',
        404 => 'Resource not found.',
        405 => 'HTTP method not allowed.',
        409 => 'Resource conflict.',
        413 => 'Request payload is too large.',
        415 => 'Unsupported media type.',
        422 => 'Validation failed.',
        429 => 'Too many requests.',
        500 => 'An internal server error occurred.',
        503 => 'Service temporarily unavailable.'
    ];

    // REGISTER GLOBAL ERROR HANDLERS

    public static function register(): void
    {
        if (self::$registered) {
            return;
        }

        error_reporting(E_ALL);

        ini_set('display_errors', '0');
        ini_set('display_startup_errors', '0');
        ini_set('log_errors', '1');

        set_exception_handler(
            [self::class, 'handleException']
        );

        set_error_handler(
            [self::class, 'handlePhpError']
        );

        register_shutdown_function(
            [self::class, 'handleShutdown']
        );

        self::$registered = true;
    }

    // GET DEFAULT STATUS MESSAGE

    public static function getStatusMessage(
        int $statusCode
    ): string {
        return self::STATUS_MESSAGES[$statusCode]
            ?? 'An unexpected error occurred.';
    }

    // CLASSIFY EXCEPTION

    public static function classify(
        Throwable $exception
    ): array {
        $status = 500;
        $message = self::getStatusMessage(500);
        $errors = null;
        $shouldLog = true;

        // EXPLICIT API EXCEPTIONS

        if ($exception instanceof ApiException) {

            $status = $exception->getCode();

            if ($status < 500) {
                $message = $exception->getMessage();
                $errors = $exception->getErrors();
                $shouldLog = false;
            } else {
                $message = self::getStatusMessage(
                    $status
                );
            }

        // REQUEST EXCEPTIONS

        } elseif ($exception instanceof RequestException) {

            $code = $exception->getCode();

            if (
                in_array(
                    $code,
                    [400, 413, 415, 422],
                    true
                )
            ) {
                $status = $code;
                $message = $exception->getMessage();
                $shouldLog = false;
            }

        // AUTHENTICATION EXCEPTIONS

        } elseif (
            $exception instanceof AuthenticationException
        ) {
            $status = 401;
            $message = self::getStatusMessage(401);
            $shouldLog = false;

        // AUTHORIZATION EXCEPTIONS

        } elseif (
            $exception instanceof AuthorizationException
        ) {
            $status = 403;
            $message = self::getStatusMessage(403);
            $shouldLog = false;

        // DATABASE EXCEPTIONS

        } elseif ($exception instanceof PDOException) {

            $driverCode = (int) (
                $exception->errorInfo[1] ?? 0
            );

            if ($driverCode === 1062) {

                $status = 409;
                $message = 'A matching record already exists.';
                $shouldLog = false;

            } elseif (
                in_array(
                    $driverCode,
                    [1451, 1452],
                    true
                )
            ) {

                $status = 409;
                $message = 'The operation conflicts with related records.';
                $shouldLog = false;

            } elseif ($driverCode === 3819) {

                $status = 422;
                $message = 'The supplied data violates a validation rule.';
                $shouldLog = false;

            } elseif (
                in_array(
                    $driverCode,
                    [1040, 2002, 2003, 2006, 2013],
                    true
                )
            ) {

                $status = 503;
                $message = self::getStatusMessage(503);
            }

        // VALIDATION EXCEPTIONS

        } elseif (
            $exception instanceof InvalidArgumentException
        ) {

            $status = 422;

            $message = self::getStatusMessage(422);

            $shouldLog = true;
        }

        return [
            'status' => $status,
            'message' => $message,
            'errors' => $errors,
            'should_log' => $shouldLog
        ];
    }

    // BUILD SAFE LOG MESSAGE

    public static function buildLogMessage(
        Throwable $exception,
        int $statusCode
    ): string {

        $record = [
            'application' => 'Tasteora AI',
            'component' => 'REST API',
            'timestamp' => date(DATE_ATOM),
            'status' => $statusCode,
            'exception' => get_class($exception),
            'file' => basename(
                $exception->getFile()
            ),
            'line' => $exception->getLine()
        ];

        $encoded = json_encode(
            $record,
            JSON_UNESCAPED_SLASHES |
            JSON_INVALID_UTF8_SUBSTITUTE
        );

        return '[Tasteora API] ' .
            ($encoded ?: 'Error logging failed.');
    }

    // WRITE ERROR TO SERVER LOG

    private static function logException(
        Throwable $exception,
        int $statusCode
    ): void {

        error_log(
            self::buildLogMessage(
                $exception,
                $statusCode
            )
        );
    }

    // HANDLE EXCEPTION

    public static function handleException(
        Throwable $exception
    ): never {

        $result = self::classify($exception);

        if ($result['should_log']) {

            self::logException(
                $exception,
                $result['status']
            );
        }

        if (headers_sent()) {
            exit(1);
        }

        Response::error(
            $result['message'],
            $result['status'],
            $result['errors']
        );
    }

    // CONVERT PHP ERRORS INTO EXCEPTIONS

    public static function handlePhpError(
        int $severity,
        string $message,
        string $file,
        int $line
    ): bool {

        if (!(error_reporting() & $severity)) {
            return false;
        }

        if (
            in_array(
                $severity,
                [
                    E_DEPRECATED,
                    E_USER_DEPRECATED
                ],
                true
            )
        ) {

            error_log(
                '[Tasteora API] PHP deprecation in ' .
                basename($file) .
                ':' . $line
            );

            return true;
        }

        throw new ErrorException(
            $message,
            0,
            $severity,
            $file,
            $line
        );
    }

    // HANDLE FATAL SHUTDOWN ERRORS

    public static function handleShutdown(): void
    {
        $error = error_get_last();

        if ($error === null) {
            return;
        }

        $fatalTypes = [
            E_ERROR,
            E_PARSE,
            E_CORE_ERROR,
            E_COMPILE_ERROR,
            E_USER_ERROR
        ];

        if (
            !in_array(
                $error['type'],
                $fatalTypes,
                true
            )
        ) {
            return;
        }

        error_log(
            '[Tasteora API] Fatal error in ' .
            basename($error['file']) .
            ':' . $error['line']
        );

        if (headers_sent()) {
            return;
        }

        Response::serverError();
    }

    // EXECUTE API OPERATION SAFELY

    public static function run(
        callable $operation
    ): mixed {

        try {

            return $operation();

        } catch (Throwable $exception) {

            self::handleException(
                $exception
            );
        }
    }
}