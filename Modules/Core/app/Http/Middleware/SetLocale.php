<?php

namespace Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers in the language the client asks for in `Accept-Language`.
 *
 * Only the human-readable strings change (messages, validation errors, labels); user-entered data and
 * machine values are never translated. A client that sends no header, or only languages the API does not
 * speak, gets the application's default locale. Regional tags (`ar-EG`) resolve to their language (`ar`).
 */
class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $default = app()->getLocale();
        $locale = $this->preferredLocale($request, $default);

        app()->setLocale($locale);

        try {
            $response = $next($request);
        } finally {
            // setLocale() also overwrites `app.locale`, which is the default the next request is measured against.
            app()->setLocale($default);
        }

        $response->headers->set('Content-Language', $locale);
        $response->headers->set('Vary', 'Accept-Language', replace: false);

        return $response;
    }

    private function preferredLocale(Request $request, string $default): string
    {
        $supported = array_values(array_unique([$default, ...config('app.supported_locales', [])]));

        return strtolower((string) $request->getPreferredLanguage($supported));
    }
}
