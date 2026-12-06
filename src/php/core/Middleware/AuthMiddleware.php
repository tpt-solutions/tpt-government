<?php
/**
 * TPT Government Platform - Authentication Middleware
 *
 * Requires an authenticated session. API requests receive 401 JSON; page
 * requests are redirected to the login page.
 */

namespace Core\Middleware;

use Core\Request;
use Core\Response;
use Core\Session;

class AuthMiddleware implements MiddlewareInterface
{
    /**
     * @param Request $request Request object
     * @param Response $response Response object
     * @param callable $next Next middleware in chain
     * @return mixed
     */
    public function handle($request, $response, callable $next)
    {
        if (!Session::isAuthenticated()) {
            if ($request->isApiRequest()) {
                $response->json(['error' => 'Unauthorized', 'message' => 'Authentication required'], 401);
            }

            $response->redirect('/login', 302);
        }

        return $next($request, $response);
    }
}
