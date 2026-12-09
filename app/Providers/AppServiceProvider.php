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
     * Logs slow queries with their literals redacted and never their bound values, which may hold
     * personal data. A logging failure must not turn a query that already ran into an error, so it
     * is ignored here on purpose.
     */
    private function logSlowQueries(): void
    {
        DB::listen(function (QueryExecuted $query): void {
            if ($query->time < self::SLOW_QUERY_MS) {
                return;
            }

            rescue(function () use ($query): void {
                $sql = self::redactSql($query->sql);

                Log::warning('Slow query', [
                    'ms' => $query->time,
                    'sql' => $sql,
                    'fingerprint' => hash('sha256', $sql),
                    'connection' => $query->connectionName,
                ]);
            }, report: false);
        });
    }

    /**
     * Replaces string literals (single-quoted, E'' and dollar-quoted) and numbers in SQL with
     * placeholders.
     */
    public static function redactSql(string $sql): string
    {
        $sql = (string) preg_replace('/\$(\w*)\$.*?\$\1\$/s', "'?'", $sql);
        $sql = (string) preg_replace("/(?<![\\w])[eE]?'(?:[^'\\\\]|\\\\.|'')*'/", "'?'", $sql);

        return (string) preg_replace('/(?<![\w"])\d+(?:\.\d+)?\b/', '?', $sql);
    }
}
