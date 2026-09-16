<?php

use App\Support\DatabaseFailure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Every API failure leaves as JSON with a `message` the SPA can show, so a dead
        // ERP or an unexpected bug never reaches the browser as an HTML error page that
        // response.json() would choke on.
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            // Let Laravel keep rendering the ones it already models properly:
            // 401/403/404/419/422 all carry meaning the frontend acts on.
            if ($e instanceof HttpExceptionInterface) {
                return null;
            }

            if ($e instanceof QueryException || DatabaseFailure::isConnectionFailure($e)) {
                $unreachable = DatabaseFailure::isConnectionFailure($e);

                report($e);

                return response()->json([
                    'message' => $unreachable
                        ? 'The reporting database is unavailable right now. Please retry shortly.'
                        : 'The report could not be built. Please contact your administrator.',
                    'error' => $unreachable ? 'database_unavailable' : 'query_failed',
                ], $unreachable ? 503 : 500);
            }

            return null;
        });
    })->create();
