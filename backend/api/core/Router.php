<?php

declare(strict_types=1);

require_once __DIR__ . '/Request.php';
require_once __DIR__ . '/Response.php';

final class Router
{
    private array $routes = [];

    private string $prefix;

    private const ALLOWED_METHODS = [
        'GET',
        'POST',
        'PUT',
        'PATCH',
        'DELETE',
        'HEAD',
        'OPTIONS'
    ];

    // CONSTRUCTOR

    public function __construct(
        string $prefix = '/api/v1'
    ) {

        $this->prefix = rtrim($prefix, '/');
    }

    // REGISTER ROUTE

    public function add(
        string $method,
        string $path,
        callable $handler,
        array $middleware = []
    ): self {

        $method = strtoupper($method);

        if (
            !in_array(
                $method,
                self::ALLOWED_METHODS,
                true
            )
        ) {

            throw new InvalidArgumentException(
                'Unsupported HTTP method.'
            );
        }

        foreach ($middleware as $callback) {

            if (!is_callable($callback)) {

                throw new InvalidArgumentException(
                    'Invalid route middleware.'
                );
            }
        }

        $path = $this->normalisePath($path);

        $pattern = $this->compilePattern($path);

        foreach ($this->routes as $route) {

            if (
                $route['method'] === $method &&
                $route['path'] === $path
            ) {

                throw new InvalidArgumentException(
                    'Route already registered.'
                );
            }
        }

        $this->routes[] = [
            'method' => $method,
            'path' => $path,
            'pattern' => $pattern,
            'handler' => $handler,
            'middleware' => $middleware,
            'dynamic' => str_contains($path, '{')
        ];

        return $this;
    }

    // GET ROUTE

    public function get(
        string $path,
        callable $handler,
        array $middleware = []
    ): self {

        return $this->add(
            'GET',
            $path,
            $handler,
            $middleware
        );
    }

    // POST ROUTE

    public function post(
        string $path,
        callable $handler,
        array $middleware = []
    ): self {

        return $this->add(
            'POST',
            $path,
            $handler,
            $middleware
        );
    }

    // PUT ROUTE

    public function put(
        string $path,
        callable $handler,
        array $middleware = []
    ): self {

        return $this->add(
            'PUT',
            $path,
            $handler,
            $middleware
        );
    }

    // PATCH ROUTE

    public function patch(
        string $path,
        callable $handler,
        array $middleware = []
    ): self {

        return $this->add(
            'PATCH',
            $path,
            $handler,
            $middleware
        );
    }

    // DELETE ROUTE

    public function delete(
        string $path,
        callable $handler,
        array $middleware = []
    ): self {

        return $this->add(
            'DELETE',
            $path,
            $handler,
            $middleware
        );
    }

    // NORMALISE PATH

    private function normalisePath(
        string $path
    ): string {

        if (!str_starts_with($path, '/')) {

            throw new InvalidArgumentException(
                'Route path must begin with /.'
            );
        }

        if (
            str_contains($path, '?') ||
            str_contains($path, '#') ||
            str_contains($path, '\\') ||
            str_contains($path, '//') ||
            preg_match('/[\x00-\x20\x7F]/', $path)
        ) {

            throw new InvalidArgumentException(
                'Invalid route path.'
            );
        }

        return rtrim($path, '/') ?: '/';
    }

    // COMPILE ROUTE PATTERN

    private function compilePattern(
        string $path
    ): string {

        if ($path === '/') {

            return '~^/$~D';
        }

        $segments = explode(
            '/',
            trim($path, '/')
        );

        $patterns = [];

        $parameters = [];

        foreach ($segments as $segment) {

            if (
                preg_match(
                    '/^\{([a-zA-Z][a-zA-Z0-9_]*)\}$/D',
                    $segment,
                    $matches
                )
            ) {

                $name = $matches[1];

                if (
                    in_array(
                        $name,
                        $parameters,
                        true
                    )
                ) {

                    throw new InvalidArgumentException(
                        'Duplicate route parameter.'
                    );
                }

                $parameters[] = $name;

                $patterns[] =
                    '(?P<' . $name . '>[^/]+)';

            } else {

                if (
                    str_contains($segment, '{') ||
                    str_contains($segment, '}')
                ) {

                    throw new InvalidArgumentException(
                        'Invalid route parameter.'
                    );
                }

                $patterns[] = preg_quote(
                    $segment,
                    '~'
                );
            }
        }

        return '~^/' .
            implode('/', $patterns) .
            '$~D';
    }

    // REMOVE API PREFIX

    private function getRelativePath(
        string $path
    ): ?string {

        if ($this->prefix === '') {

            return $path;
        }

        if ($path === $this->prefix) {

            return '/';
        }

        if (
            !str_starts_with(
                $path,
                $this->prefix . '/'
            )
        ) {

            return null;
        }

        return substr(
            $path,
            strlen($this->prefix)
        ) ?: '/';
    }

    // EXTRACT ROUTE PARAMETERS

    private function extractParameters(
        array $matches
    ): array {

        $parameters = [];

        foreach ($matches as $key => $value) {

            if (!is_string($key)) {

                continue;
            }

            $decoded = rawurldecode($value);

            if (
                str_contains($decoded, '/') ||
                str_contains($decoded, '\\') ||
                str_contains($decoded, '%') ||
                preg_match(
                    '/[\x00-\x1F\x7F]/',
                    $decoded
                ) ||
                !mb_check_encoding(
                    $decoded,
                    'UTF-8'
                ) ||
                $decoded === '.' ||
                $decoded === '..'
            ) {

                throw new RequestException(
                    'Invalid route parameter.',
                    400
                );
            }

            $parameters[$key] = $decoded;
        }

        return $parameters;
    }

    // FIND MATCHING ROUTE

    public function match(
        Request $request
    ): array {

        $method = $request->getMethod();

        $path = $this->getRelativePath(
            $request->getPath()
        );

        if ($path === null) {

            return [
                'status' => 404,
                'route' => null,
                'parameters' => [],
                'allowed_methods' => []
            ];
        }

        $matchesFound = [];

        foreach ($this->routes as $route) {

            if (
                preg_match(
                    $route['pattern'],
                    $path,
                    $matches
                ) !== 1
            ) {

                continue;
            }

            $matchesFound[] = [
                'route' => $route,
                'matches' => $matches
            ];
        }

        // Static routes have priority.

        $staticMatches = array_values(
            array_filter(
                $matchesFound,
                fn(array $item): bool =>
                    !$item['route']['dynamic']
            )
        );

        if ($staticMatches !== []) {

            $matchesFound = $staticMatches;
        }

        $allowedMethods = [];

        foreach ($matchesFound as $item) {

            $route = $item['route'];

            $allowedMethods[] =
                $route['method'];

            if ($route['method'] !== $method) {

                continue;
            }

            return [
                'status' => 200,

                'route' => $route,

                'parameters' =>
                    $this->extractParameters(
                        $item['matches']
                    ),

                'allowed_methods' => []
            ];
        }

        $allowedMethods = array_values(
            array_unique($allowedMethods)
        );

        return [
            'status' =>
                $allowedMethods !== []
                    ? 405
                    : 404,

            'route' => null,

            'parameters' => [],

            'allowed_methods' =>
                $allowedMethods
        ];
    }

    // EXECUTE MATCHING ROUTE

    public function dispatch(
        Request $request
    ): mixed {

        $result = $this->match($request);

        if ($result['status'] === 404) {

            Response::notFound(
                'API endpoint not found.'
            );
        }

        if ($result['status'] === 405) {

            Response::methodNotAllowed(
                $result['allowed_methods']
            );
        }

        $route = $result['route'];

        $parameters = $result['parameters'];

        foreach ($route['middleware'] as $middleware) {

            $middleware(
                $request,
                $parameters
            );
        }

        return ($route['handler'])(
            $request,
            $parameters
        );
    }

    // GET REGISTERED ROUTES

    public function getRoutes(): array
    {
        return array_map(
            fn(array $route): array => [
                'method' => $route['method'],
                'path' => $route['path'],
                'middleware_count' =>
                    count($route['middleware'])
            ],
            $this->routes
        );
    }

    // COUNT REGISTERED ROUTES

    public function countRoutes(): int
    {
        return count($this->routes);
    }
}
