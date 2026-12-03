<?php

use App\Http\Middleware\AdminAuthMiddleware;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\VerifyApiToken;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        // Versioned from the first release: an installed app cannot be made to
        // update, so a breaking change ships as /api/v2 beside this one.
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            Route::middleware('web')->group(base_path('routes/admin.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Appended, not prepended: the locale is read from the session, so it
        // has to run after the session is started.
        $middleware->web(append: [SetLocale::class]);

        // The app's secret is checked before anything else an API request can
        // trigger. SetLocale is appended, so it runs after `auth:sanctum` (the
        // framework sorts authentication ahead of the group) and can read the
        // language off the learner's account.
        $middleware->api(prepend: [VerifyApiToken::class], append: [SetLocale::class]);
        $middleware->throttleApi();

        // ...and before route-model binding, on both stacks. A record that does
        // not exist and one that is not yours must answer the same 404 — in the
        // same language too, or the language would tell them apart.
        $middleware->prependToPriorityList(SubstituteBindings::class, SetLocale::class);

        $middleware->alias([
            'admin.auth' => AdminAuthMiddleware::class,
        ]);

        // Which subject view the rail is showing is set by the browser and read
        // by a view composer. It holds no secret, and encrypting it would mean
        // the JS that writes it could never produce a value PHP can read.
        $middleware->encryptCookies(except: ['dth_subject_view']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );

        // A missing record would otherwise answer with Laravel's own message,
        // which names the model class and the id that was asked for.
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*') && $e->getPrevious() instanceof ModelNotFoundException) {
                return response()->json(['message' => __('frontend.general.not-found')], 404);
            }
        });

        // The API never shows its internals, whatever APP_DEBUG says: a body
        // with a trace is Laravel's debug rendering, and it becomes the body
        // production sends. The failure itself is still reported to the log.
        $exceptions->respond(function (Response $response, Throwable $e, Request $request): Response {
            if ($request->is('api/*')
                && $response instanceof JsonResponse
                && array_key_exists('trace', (array) $response->getData(true))) {
                $response->setData(['message' => $e instanceof HttpExceptionInterface ? $e->getMessage() : 'Server Error']);
            }

            return $response;
        });
    })->create();
