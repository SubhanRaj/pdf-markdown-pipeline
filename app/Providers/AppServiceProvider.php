<?php

namespace App\Providers;

use App\Models\ActivityLog;
use App\Models\Department;
use App\Models\Division;
use App\Models\Folder;
use App\Models\RuleSet;
use App\Models\Section;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        // Establish the app-wide strong password policy so Password::default()
        // used in Fortify actions inherits the same rules as our Form Requests.
        Password::defaults(
            fn () => Password::min(8)->mixedCase()->numbers()->symbols()
        );

        $this->configureRateLimiters();
        $this->configureRouteBindings();
        $this->configureActivityLogging();
        $this->configureSlowQueryLogging();
    }

    /**
     * Native replacement for Pulse's SlowQueries recorder (removed 2026-07-26 — Pulse's
     * Livewire dependency kept breaking; this one native hook plus a log-grep on the health
     * dashboard covers the one card from it that was actually worth keeping). Fires once per
     * request/job whose *total* query time crosses the threshold, logging a warning the
     * Pipeline Health dashboard counts up over the last hour.
     */
    private function configureSlowQueryLogging(): void
    {
        DB::whenQueryingForLongerThan(500, function (Connection $connection, $event) {
            Log::warning('SLOW_QUERY total query time exceeded 500ms', [
                'connection' => $connection->getName(),
            ]);
        });
    }

    private function configureActivityLogging(): void
    {
        Event::listen(Login::class, function (Login $event) {
            ActivityLog::record('auth.login', request(), [
                'guard' => $event->guard,
            ]);
        });

        // Fired inside Auth::logout() after the guard has already cleared the authenticated
        // user, so auth()->id() would be null by now — $event->user carries the actor instead.
        // Also why LogMutation can't catch this itself: its post-response auth()->check() is
        // always false for the logout route by the time it runs.
        Event::listen(Logout::class, function (Logout $event) {
            if ($event->user) {
                ActivityLog::record('auth.logout', request(), [], $event->user->id);
            }
        });

        // Fired from ForgotPasswordController@reset, submitted by a user who isn't authenticated
        // yet — same reason LogMutation can't catch this one either.
        Event::listen(PasswordReset::class, function (PasswordReset $event) {
            ActivityLog::record('auth.password-reset', request(), [], $event->user->id);
        });
    }

    private function configureRouteBindings(): void
    {
        // Resolves {department} scoped by the {level} URL alias so that slugs
        // shared across levels (e.g. "excise" at dept + secretariat) always
        // resolve to the correct record.
        // Resolves {rule_set} scoped to the current {department} so slugs are unique per dept.
        // Resolves {division} scoped to the current {section} so slugs are unique per section.
        Route::bind('rule_set', function (string $slug) {
            $dept = request()->route('department');
            return RuleSet::where('slug', $slug)
                ->where('department_id', $dept->id)
                ->firstOrFail();
        });

        // Explicit binding so {section} is always resolved before {division} below.
        Route::bind('section', function (string $slug) {
            $dept = request()->route('department');
            $query = Section::where('slug', $slug);
            if ($dept instanceof Department) {
                $query->where('department_id', $dept->id);
            }
            return $query->firstOrFail();
        });

        Route::bind('division', function (string $slug) {
            $section = request()->route('section');
            if (! $section instanceof Section) {
                abort(404);
            }
            return Division::where('slug', $slug)
                ->where('section_id', $section->id)
                ->firstOrFail();
        });

        // Resolves {folder} scoped to the current {section}, and additionally to
        // {division} when present in the route (division-folder vs section-folder).
        // Declared after 'division' so the division model is already resolved.
        Route::bind('folder', function (string $slug) {
            $section = request()->route('section');
            if (! $section instanceof Section) {
                abort(404);
            }

            $division = request()->route('division');
            $query    = Folder::where('slug', $slug)->where('section_id', $section->id);

            if ($division instanceof Division) {
                $query->where('division_id', $division->id);
            } else {
                $query->whereNull('division_id');
            }

            return $query->firstOrFail();
        });

        Route::bind('department', function (string $slug) {
            $alias = request()->route('level');
            // Explicit match — unknown aliases abort 404 rather than silently
            // falling through to department_level, which could mask routing bugs.
            $level = match($alias) {
                'dept'  => 'department_level',
                'sectt' => 'secretariat_level',
                default => abort(404),
            };

            return Department::where('slug', $slug)
                ->where('level', $level)
                ->firstOrFail();
        });
    }

    private function configureRateLimiters(): void
    {
        // ── Login brute-force protection ──────────────────────────────────────
        // Keyed by email+IP (targeted) AND IP alone (broad), whichever hits first.
        RateLimiter::for('login', function (Request $request) {
            return [
                Limit::perMinute(5)->by(mb_strtolower(trim(is_string($e = $request->input('email')) ? $e : '')) . '|' . $request->ip()),
                Limit::perMinute(10)->by($request->ip()),
            ];
        });

        // ── Two-factor brute-force protection ─────────────────────────────────
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)
                ->by($request->session()->get('login.id') . '|' . $request->ip());
        });

        // ── Password reset request/submit — same dual-key shape as 'login', so an attacker
        // can't hammer either the "send link" endpoint (email enumeration / mail-bomb) or the
        // "submit new password" endpoint (token guessing) past a handful of tries per minute.
        RateLimiter::for('password-reset', function (Request $request) {
            return [
                Limit::perMinute(5)->by(mb_strtolower(trim(is_string($e = $request->input('email')) ? $e : '')) . '|' . $request->ip()),
                Limit::perMinute(10)->by($request->ip()),
            ];
        });

        // ── General authenticated mutations ───────────────────────────────────
        // 60 state-changing requests per minute per user (sanity cap).
        RateLimiter::for('mutations', function (Request $request) {
            return Limit::perMinute(60)
                ->by($request->user()?->id ?: $request->ip());
        });

        // ── Read-only / status-polling GETs ─────────────────────────────────────
        // Pipeline monitor and its convert-status polling hit one row every 5s per
        // in-flight document — a page with a dozen conversions running can exceed the
        // 60/min mutation cap on its own, for a single viewer, before anyone mutates
        // anything. Separate, generous cap so viewers watching a bulk run (or a busy
        // department during rollout) don't get 429'd, and so heavy polling can't starve
        // the mutation limiter for everyone else either.
        RateLimiter::for('reads', function (Request $request) {
            return Limit::perMinute(600)
                ->by($request->user()?->id ?: $request->ip());
        });

        // ── File uploads ──────────────────────────────────────────────────────
        // 40/min per user (raised from 20/min, M97, 2026-08-31 — a real 45-file folder
        // upload cleared the old 20/min cap within its first minute since the modals fire
        // one request per file with no pacing of their own; see resilient-upload.js, which
        // now also paces client-side requests to stay under whatever this is set to).
        // Caps worst-case disk throughput to 40 × 50 MB = 2 GB/min.
        // Once initial legacy-document loading is complete and uploads are 1–2 files at a
        // time, tighten back down via this single constant.
        RateLimiter::for('uploads', function (Request $request) {
            return Limit::perMinute(40)
                ->by($request->user()?->id ?: $request->ip());
        });
    }
}
