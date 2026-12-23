<?php

use App\Http\Middleware\SecurityHeaders;
use App\Support\ApiErrors;
use App\Support\DomainError;
use App\Support\Ops\ErrorReporter;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        apiPrefix: 'api/v1',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);
        // Batas umum per akun (atau IP) untuk semua rute API.
        $middleware->api(append: ['throttle:api']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        $exceptions->dontReport(DomainError::class);
        $exceptions->report(function (Throwable $e) {
            ErrorReporter::send($e);
        });
        // Penolakan akses dicatat: siapa dan rute mana, tanpa isi permintaan.
        $exceptions->render(function (Throwable $e, Request $request) {
            if (($e instanceof HttpExceptionInterface && $e->getStatusCode() === 403) || ($e instanceof DomainError && $e->status === 403)
                || $e instanceof AccessDeniedHttpException) {
                Log::info('akses ditolak', ['user_id' => $request->user()?->id, 'route' => $request->route()?->uri()]);
            }

            return null;
        });
        $exceptions->render(
            fn (Throwable $e, Request $request) => $request->is('api/*') ? ApiErrors::render($e) : null,
        );
    })->create();
