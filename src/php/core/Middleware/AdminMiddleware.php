<?php
/**
 * TPT Government Platform - Admin Authorisation Middleware
 *
 * Requires an authenticated session whose user holds the "admin" role.
 * Runs after AuthMiddleware in route definitions, so unauthenticated users are
 * already redirected before this check.
 */

namespace Core\Middleware;

use Core\Request;
use Core\Response;
use Core\Session;

class AdminMiddleware implements MiddlewareInterface
{
    /**
     * @param Request $request Request object
     * @param Response $response Response object
     * @param callable $next Next middleware in chain
     * @return mixed
     */
    public function handle($request, $response, callable $next)
    {
        // Defence in depth: never allow a non-authenticated user through
        if (!Session::isAuthenticated()) {
            $response->redirect('/login', 302);
        }

        $roles = (Session::getUserData()['roles'] ?? []);
        if (!is_array($roles) || !in_array('admin', $roles, true)) {
            if ($request->isApiRequest()) {
                $response->json(['error' => 'Forbidden', 'message' => 'Administrator role required'], 403);
            }

            $response->html('<h1>403 Forbidden</h1><p>Administrator access is required.</p>', 403);
        }

        return $next($request, $response);
    }
}
