<?php

namespace App\Providers;

use App\Support\ContractContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\LazyLoadingViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Queries slower than this are logged, so slow pages are found before users notice.
     */
    public const SLOW_QUERY_MS = 300;

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(ContractContext::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->preventLazyLoading();
        $this->logSlowQueries();
    }

    /**
     * Outside production, loading a relation inside a loop (an N+1 query) fails loudly for our own
     * models, so it is caught in tests. Vendor models only log, because we cannot fix their code.
     */
    private function preventLazyLoading(): void
    {
        Model::preventLazyLoading(! $this->app->isProduction());

        Model::handleLazyLoadingViolationUsing(function (Model $model, string $relation): void {
            if (str_starts_with($model::class, 'App\\')) {
                throw new LazyLoadingViolationException($model, $relation);
            }

            Log::warning('Lazy loading in vendor model', ['model' => $model::class, 'relation' => $relation]);
        });
    }

    /**
     * Logs slow queries by where they ran in our code, never their SQL or values, which may hold
     * personal data. A logging failure must not turn a query that already ran into an error, so it
     * is ignored here on purpose.
     */
    private function logSlowQueries(): void
    {
        DB::listen(function (QueryExecuted $query): void {
            if ($query->time < self::SLOW_QUERY_MS) {
                return;
            }

            rescue(fn () => Log::warning('Slow query', [
                'ms' => $query->time,
                'source' => self::querySource(),
                'connection' => $query->connectionName,
            ]), report: false);
        });
    }

    /**
     * The first file and line in our own code (not vendor, not this logger) on the call stack.
     */
    public static function querySource(): string
    {
        $root = base_path().DIRECTORY_SEPARATOR;

        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $file = $frame['file'] ?? '';

            if ($file !== __FILE__ && str_starts_with($file, $root) && ! str_starts_with($file, $root.'vendor'.DIRECTORY_SEPARATOR)) {
                return substr($file, strlen($root)).':'.($frame['line'] ?? 0);
            }
        }

        return 'unknown';
    }
}
