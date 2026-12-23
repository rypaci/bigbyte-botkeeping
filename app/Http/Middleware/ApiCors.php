<?php

namespace App\Http\Middleware;

use Closure;

class ApiCors
{
    /**
     * Add CORS headers to API responses so the Flutter web app can call the
     * Laravel API from its separate development server port.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        if (!$request->is('api/v1/*')) {
            return $next($request);
        }

        if ($request->getMethod() === 'OPTIONS') {
            $response = response('', 204);
        } else {
            $response = $next($request);
        }

        $response->headers->set('Access-Control-Allow-Origin', '*');
        $response->headers->set(
            'Access-Control-Allow-Headers',
            'Accept, Authorization, Cache-Control, Content-Type, Origin, Pragma, X-Requested-With'
        );
        $response->headers->set(
            'Access-Control-Allow-Methods',
            'GET, POST, PUT, PATCH, DELETE, OPTIONS'
        );
        $response->headers->set('Access-Control-Max-Age', '600');

        return $response;
    }
}
