<?php

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Modules\Core\Http\Middleware\SetLocale;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->api(prepend: [
            HandleCors::class,
            SetLocale::class,
        ]);

        $middleware->throttleApi();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );

        // The framework words these two itself, in English only; say them in the language of the request.
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            return $request->is('api/*') ? response()->json(['message' => __($e->getMessage())], 401) : null;
        });
        $exceptions->render(function (AccessDeniedHttpException $e, Request $request) {
            return $request->is('api/*') ? response()->json(['message' => __($e->getMessage())], 403) : null;
        });

        // A record or route that is not there is told as just that: the framework's own wording names the model class
        // ("No query results for model [Modules\CRM\Models\Customer] ...") or the route, which is not for users.
        // A 404 a controller raised with a message of its own ("This order has no invoice file.") keeps it.
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            $frameworkWording = $e->getPrevious() instanceof ModelNotFoundException || str_starts_with($e->getMessage(), 'The route ');

            return $request->is('api/*') && $frameworkWording ? response()->json(['message' => __('The requested record was not found.')], 404) : null;
        });

        // A database error carries the host, the database name and the SQL. Show that only to a developer
        // on this machine; everyone else gets a short message and a reference to find it in the log.
        $exceptions->render(function (QueryException $e, Request $request) {
            if (! $request->is('api/*') || (config('app.debug') && in_array($request->ip(), ['127.0.0.1', '::1'], true))) {
                return null;
            }

            $reference = (string) Str::ulid();
            Context::add('error_reference', $reference);

            return response()->json([
                'message' => __('Something went wrong. Please try again, and give this reference to support if it keeps happening.'),
                'reference' => $reference,
            ], 500);
        });
    })->create();
