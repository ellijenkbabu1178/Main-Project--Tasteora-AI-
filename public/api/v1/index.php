<?php

declare(strict_types=1);

require_once __DIR__ .
    '/../../../backend/api/core/ErrorHandler.php';

ErrorHandler::register();

require_once __DIR__ .
    '/../../../backend/api/core/Router.php';

require_once __DIR__ .
    '/../../../backend/api/middleware/CsrfMiddleware.php';

require_once __DIR__ .
    '/../../../backend/api/middleware/ApiSecurityMiddleware.php';

require_once __DIR__ .
    '/../../../backend/api/routes/api.php';


ErrorHandler::run(function (): void {

    // APPLY SECURITY HEADERS

    ApiSecurityMiddleware::applyHeaders();


    // CREATE REQUEST

    $request = new Request();


    // VERIFY REQUEST SECURITY

    ApiSecurityMiddleware::verify($request);


    // CREATE ROUTER

    $router = new Router('/api/v1');


    // REGISTER ALL API ROUTES

    registerApiRoutes($router);


    // VERIFY CSRF FOR MATCHED ROUTES

    $match = $router->match($request);

    if ($match['status'] === 200) {

        CsrfMiddleware::verify($request);
    }


    // EXECUTE REQUEST

    $router->dispatch($request);


    // FALLBACK RESPONSE

    Response::serverError();
});
