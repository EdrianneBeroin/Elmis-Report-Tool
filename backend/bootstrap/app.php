<?php

use App\Http\Middleware\EnsureErpAccountActive;
use App\Http\Middleware\EnsureReportAccess;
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
        $middleware->alias([
            'erp.active' => EnsureErpAccountActive::class,
            'report.access' => EnsureReportAccess::class,
        ]);

        // Behind the Google Cloud load balancer on elmis.doh.gov.ph: TLS ends at the load balancer, which
        // forwards to IIS over HTTP with X-Forwarded-For/-Proto. Trust those headers only from Google's
        // load-balancer proxy ranges (set TRUSTED_PROXIES), never from everyone, so a client that reaches
        // IIS directly cannot fake its IP or scheme. Empty = trust no proxy (local development).
        $proxies = array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', ''))));
        if ($proxies !== []) {
            $middleware->trustProxies(at: $proxies);
        }
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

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
