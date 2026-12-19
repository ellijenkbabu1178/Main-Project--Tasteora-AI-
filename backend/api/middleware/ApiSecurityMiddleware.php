<?php

declare(strict_types=1);

require_once __DIR__ .
    '/../core/ErrorHandler.php';

final class ApiSecurityMiddleware
{
    private const ALLOWED_METHODS = [
        'GET',
        'POST',
        'PUT',
        'PATCH',
        'DELETE',
        'HEAD',
        'OPTIONS'
    ];

    private const SAFE_METHODS = [
        'GET',
        'HEAD',
        'OPTIONS'
    ];

    // LOCAL DEVELOPMENT ORIGIN

    private const ALLOWED_ORIGINS = [
        'http://tasteora.local'
    ];


    // SECURITY HEADERS

    public static function getSecurityHeaders(): array
    {
        return [
            'X-Content-Type-Options' => 'nosniff',

            'X-Frame-Options' => 'DENY',

            'Referrer-Policy' => 'no-referrer',

            'Cache-Control' => 'no-store',

            'Cross-Origin-Resource-Policy' =>
                'same-origin',

            'Content-Security-Policy' =>
                "default-src 'none'; " .
                "frame-ancestors 'none'; " .
                "base-uri 'none'; " .
                "form-action 'none'",

            'Permissions-Policy' =>
                'camera=(), microphone=(), ' .
                'geolocation=()'
        ];
    }


    // APPLY SECURITY HEADERS

    public static function applyHeaders(): void
    {
        foreach (
            self::getSecurityHeaders()
            as $name => $value
        ) {

            header(
                $name . ': ' . $value,
                true
            );
        }

        header_remove('X-Powered-By');
    }


    // CHECK ALLOWED HTTP METHOD

    public static function isAllowedMethod(
        string $method
    ): bool {

        return in_array(
            strtoupper($method),
            self::ALLOWED_METHODS,
            true
        );
    }


    // CHECK SAFE HTTP METHOD

    public static function isSafeMethod(
        string $method
    ): bool {

        return in_array(
            strtoupper($method),
            self::SAFE_METHODS,
            true
        );
    }


    // CHECK ALLOWED ORIGIN

    public static function isAllowedOrigin(
        mixed $origin
    ): bool {

        return is_string($origin) &&
            in_array(
                $origin,
                self::ALLOWED_ORIGINS,
                true
            );
    }


    // EXTRACT ORIGIN FROM REFERER

    public static function extractOrigin(
        string $url
    ): ?string {

        $parts = parse_url($url);

        if (
            $parts === false ||
            !isset(
                $parts['scheme'],
                $parts['host']
            )
        ) {
            return null;
        }

        if (
            isset($parts['user']) ||
            isset($parts['pass'])
        ) {
            return null;
        }

        $scheme = strtolower(
            $parts['scheme']
        );

        if (
            !in_array(
                $scheme,
                ['http', 'https'],
                true
            )
        ) {
            return null;
        }

        $origin = $scheme . '://' .
            strtolower($parts['host']);

        if (isset($parts['port'])) {

            $port = $parts['port'];

            $isDefaultPort =
                ($scheme === 'http' && $port === 80) ||
                ($scheme === 'https' && $port === 443);

            if (!$isDefaultPort) {
                $origin .= ':' . $port;
            }
        }

        return $origin;
    }


    // VERIFY REQUEST ORIGIN

    public static function verifyOrigin(
        Request $request
    ): void {

        if (
            self::isSafeMethod(
                $request->getMethod()
            )
        ) {
            return;
        }

        $fetchSite = $request->getHeader(
            'Sec-Fetch-Site'
        );

        if ($fetchSite === 'cross-site') {

            throw new ApiException(
                'Cross-site request blocked.',
                403
            );
        }

        $origin = $request->getHeader(
            'Origin'
        );

        if ($origin !== null) {

            if (
                !self::isAllowedOrigin($origin)
            ) {

                throw new ApiException(
                    'Request origin is not allowed.',
                    403
                );
            }

            return;
        }

        $referer = $request->getHeader(
            'Referer'
        );

        if ($referer !== null) {

            $refererOrigin =
                self::extractOrigin($referer);

            if (
                !self::isAllowedOrigin(
                    $refererOrigin
                )
            ) {

                throw new ApiException(
                    'Request origin is not allowed.',
                    403
                );
            }
        }

        // Non-browser API clients may omit
        // Origin and Referer.
        // CSRF verification remains mandatory.
    }


    // BLOCK HTTP METHOD OVERRIDES

    public static function verifyMethodOverride(
        Request $request
    ): void {

        $headers = [
            'X-HTTP-Method-Override',
            'X-Method-Override',
            'X-HTTP-Method'
        ];

        foreach ($headers as $header) {

            if (
                $request->getHeader($header)
                !== null
            ) {

                throw new ApiException(
                    'HTTP method overrides are not supported.',
                    400
                );
            }
        }
    }


    // VALIDATE CONTENT TYPE

    public static function verifyContentType(
        Request $request
    ): void {

        if (
            self::isSafeMethod(
                $request->getMethod()
            )
        ) {
            return;
        }

        $body = $request->getRawBody();

        if (
            $body !== '' &&
            !$request->isJson()
        ) {

            throw new ApiException(
                'Content-Type must be application/json.',
                415
            );
        }
    }


    // EXECUTE SECURITY CHECKS

    public static function verify(
        Request $request,
        array $parameters = []
    ): void {

        if (
            !self::isAllowedMethod(
                $request->getMethod()
            )
        ) {

            Response::methodNotAllowed(
                self::ALLOWED_METHODS
            );
        }

        self::verifyMethodOverride($request);

        self::verifyOrigin($request);

        self::verifyContentType($request);
    }
}
