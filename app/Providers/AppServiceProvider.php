<?php

namespace App\Providers;

use App\Http\Middleware\EnsureAddonEnabled;
use App\Http\Middleware\EnsureModuleAllowed;
use App\Http\Middleware\LogSensitiveAccess;
use App\Http\Middleware\RequireVault;
use App\Models\Household;
use App\Models\User;
use App\Support\AppSettings;
use App\Support\Editing\OverwriteGuard;
use App\Support\Editing\WatchesForms;
use App\Support\Life\MapHttp;
use App\Support\OwnedFiles;
use App\Support\PrefixAwareSignedUploadUrl;
use App\Support\RecordHistory;
use App\Support\RequestMemo;
use App\Support\ResponseCompression;
use App\Support\Security\EncryptedFilesystemAdapter;
use App\Support\Security\LoginLock;
use App\Support\Security\SecurityLog;
use App\Support\Symbols;
use App\Support\Trash;
use Facades\Livewire\Features\SupportFileUploads\GenerateSignedUploadUrl;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Livewire\ComponentHookRegistry;
use Livewire\Livewire;
use Psr\Http\Message\RequestInterface;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Before Livewire starts: it takes no further hooks afterwards.
        ComponentHookRegistry::register(WatchesForms::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Livewire refuses uploads above 12 MB before the form's own rule is even asked: allow what the
        // web server accepts (upload_max_filesize=50M in deploy.yml).
        config(['livewire.temporary_file_upload.rules' => ['required', 'file', 'max:51200']]);

        // Keys and mail settings entered on the admin page override .env.
        AppSettings::apply();

        // Before any model is used: the trash has to see a deletion first.
        Trash::watch();
        RecordHistory::watch();

        // Two people changing the same record must not overwrite each other.
        Event::listen('eloquent.updating: *', fn (string $event, array $data) => OverwriteGuard::updating($data[0]));
        Event::listen('eloquent.updated: *', fn (string $event, array $data) => OverwriteGuard::updated($data[0]));
        array_map(OwnedFiles::watch(...), [User::class, Household::class]);

        // Answers kept for a request (RequestMemo) are dropped as soon as their tables change.
        DB::listen(RequestMemo::watch(...));

        // Last of all listeners, see the class.
        $this->app->booted(fn () => Event::listen(RequestHandled::class, ResponseCompression::class));

        // Emojis in the templates appear as one-colour line icons.
        Blade::prepareStringsForCompilationUsing(Symbols::compile(...));

        // Every outgoing request uses the remembered address of its host (slow DNS on the server);
        // requests through the VPN proxy resolve their names in the private network instead.
        Http::globalMiddleware(fn (callable $handler) => function (RequestInterface $request, array $options) use ($handler) {
            $uri = $request->getUri();

            if (empty($options['proxy']) && $uri->getHost() !== '' && ($ip = MapHttp::address($uri->getHost()))) {
                $port = $uri->getPort() ?? ($uri->getScheme() === 'http' ? 80 : 443);
                $options['curl'][CURLOPT_RESOLVE] = [...($options['curl'][CURLOPT_RESOLVE] ?? []), "{$uri->getHost()}:{$port}:{$ip}"];
            }

            return $handler($request, $options);
        });

        // Per-route limits of the mobile API. A plain "throttle:N,M" counts every throttled route of a
        // member in one shared bucket, so busy screens used up the limit of the scan routes.
        foreach ([20, 30, 60, 240] as $perMinute) {
            RateLimiter::for('api-'.$perMinute, fn (Request $request) => Limit::perMinute($perMinute)->by(($request->user()?->getAuthIdentifier() ?? $request->ip()).'|'.($request->route()?->getName() ?? $request->path())));
        }

        // App sign-in: 10 tries per minute for one account (brute force) and a generous limit per address. A
        // plain per-address limit blocked every phone behind a shared address (mobile network, proxy).
        RateLimiter::for('api-login', fn (Request $request) => [
            Limit::perMinute(10)->by('login|'.mb_strtolower((string) $request->input('email', $request->input('username', '')))),
            Limit::perMinute(120)->by('login-ip|'.$request->ip()),
        ]);

        // Coming back with "stay signed in" is a sign-in as well.
        Event::listen(function (Login $event): void {
            if ($event->user instanceof User && $event->guard === 'web' && Auth::guard('web')->viaRemember()) {
                SecurityLog::record($event->user, 'login_remembered');
            }
        });
        // Whoever could read the mail and set a new password may use it at once.
        Event::listen(function (PasswordReset $event): void {
            if ($event->user instanceof User) {
                LoginLock::lift($event->user);
            }
        });

        // Laravel builds this link from the bare path and would add the path of APP_URL twice.
        ResetPassword::createUrlUsing(fn (User $user, string $token): string => route('password.reset', ['token' => $token, 'email' => $user->getEmailForPasswordReset()]));

        Gate::define('admin', fn (User $user) => $user->isAdmin());

        // Documents, ID scans and receipts are stored encrypted (disk "secure").
        Storage::extend('encrypted', function (Application $app, array $config) {
            $adapter = new EncryptedFilesystemAdapter(new LocalFilesystemAdapter($config['root']), $app['encrypter']);

            return new FilesystemAdapter(new Filesystem($adapter, $config), $adapter, $config);
        });

        // Long passwords; in production also checked against known data leaks (haveibeenpwned, k-anonymity).
        Password::defaults(fn () => $this->app->isProduction()
            ? Password::min(12)->letters()->numbers()->uncompromised()
            : Password::min(12)->letters()->numbers());

        // Addon, module and sensitive-area checks also apply to the Livewire requests of pages
        // behind "addon:…", "module" and "sensitive.log:…" – not just their initial page load.
        Livewire::addPersistentMiddleware([EnsureAddonEnabled::class, EnsureModuleAllowed::class, RequireVault::class, LogSensitiveAccess::class]);

        // In production this app is reached through a reverse proxy that maps a
        // URL path (e.g. https://zimmimail.de/E11LifeOS) onto an unprefixed
        // internal PHP process. Laravel otherwise builds route()/url()/asset()
        // links from the incoming (unprefixed) request, which would silently
        // drop the path prefix. Forcing the root URL from APP_URL fixes that.
        if ($this->app->environment(['production', 'staging'])) {
            URL::forceRootUrl(config('app.url'));
            URL::forceScheme('https');

            // Livewire's own <script> tag for livewire.min.js is NOT built via the
            // url()/route() helpers above — it hardcodes a root-relative path
            // ("/livewire/livewire.min.js"), which 404s once the app lives under a
            // URL path prefix. livewire.asset_url expects the FULL file path (not
            // just a base to prefix), see FrontendAssets::js().
            $filename = config('app.debug') ? '/livewire/livewire.js' : '/livewire/livewire.min.js';
            config(['livewire.asset_url' => rtrim(config('app.url'), '/').$filename]);

            // File uploads: sign the upload URL without the path prefix (see the class).
            GenerateSignedUploadUrl::swap(new PrefixAwareSignedUploadUrl);
        }
    }
}
