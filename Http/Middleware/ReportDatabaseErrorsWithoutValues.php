<?php

namespace Modules\MetaWhatsApp\Http\Middleware;

use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Modules\MetaWhatsApp\Support\DatabaseErrors;

/**
 * The routes' door of DatabaseErrors (3.8.0, spec section 7).
 *
 * A middleware cannot catch what the controller throws: Laravel 5.5's
 * routing pipeline (Illuminate\Routing\Pipeline) catches it in the slice
 * that ran the controller, hands it to the exception handler to report and
 * render, and passes the response up. So for the length of the request this
 * puts a handler in front of the core's that swaps a database error for
 * DatabaseErrors::withoutValues() before the core's handler reports or
 * renders it, and puts the core's back after. Anything else reaches the
 * core's handler untouched, and so does any exception raised after this
 * middleware has returned.
 *
 * On both groups in routes.php, the webhook's included, and first in each,
 * so it also covers the middleware after it. It also keeps frame arguments
 * out of every exception created during the request (see
 * DatabaseErrors::hideFrameArguments()).
 */
class ReportDatabaseErrorsWithoutValues
{
    public function handle($request, Closure $next)
    {
        $app     = app();
        $handler = $app->make(ExceptionHandler::class);
        $route   = $request->route();
        $where   = 'route ' . (($route && $route->getName()) ? $route->getName() : $request->path());

        $app->instance(ExceptionHandler::class, new class($handler, $where) implements ExceptionHandler {
            private $handler;
            private $where;

            public function __construct(ExceptionHandler $handler, string $where)
            {
                $this->handler = $handler;
                $this->where   = $where;
            }

            public function report(\Exception $e)
            {
                return $this->handler->report(DatabaseErrors::withoutValues($e, $this->where));
            }

            public function render($request, \Exception $e)
            {
                return $this->handler->render($request, DatabaseErrors::withoutValues($e, $this->where));
            }

            public function renderForConsole($output, \Exception $e)
            {
                return $this->handler->renderForConsole($output, DatabaseErrors::withoutValues($e, $this->where));
            }

            /** Anything else the core's handler offers (shouldReport() and the like). */
            public function __call($method, $arguments)
            {
                return $this->handler->{$method}(...$arguments);
            }
        });

        $arguments = DatabaseErrors::hideFrameArguments();

        try {
            $response = $next($request);

            // The routing pipeline also attaches the exception it rendered to
            // the response (Pipeline::handleException() calls withException()),
            // where a debugging tool would read it: the replacement there too.
            if (is_object($response) && property_exists($response, 'exception') && $response->exception instanceof \Throwable) {
                $response->exception = DatabaseErrors::withoutValues($response->exception, $where);
            }

            return $response;
        } finally {
            $app->instance(ExceptionHandler::class, $handler);
            DatabaseErrors::restoreFrameArguments($arguments);
        }
    }
}
