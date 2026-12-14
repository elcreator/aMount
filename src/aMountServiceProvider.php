<?php

namespace Elcreator\aMount;

use Elcreator\aMount\Console\DemoCommand;
use Elcreator\aMount\Console\DriverInstallHandler;
use Elcreator\aMount\Console\DriversCommand;
use Elcreator\aMount\Console\ServerCommand;
use Elcreator\aMount\Console\SyncHandler;
use Elcreator\aMount\Console\TickCommand;
use Elcreator\aMount\Listeners\Cleanup;
use Elcreator\aMount\Listeners\ConnectReturn;
use Elcreator\aMount\Listeners\NotFound;
use Elcreator\aMount\Queue\STaskQueue;
use Elcreator\aMount\Services\DriverInstaller;
use Elcreator\aMount\Services\Mounts;
use Elcreator\aMount\Support\Config;
use EvolutionCMS\ServiceProvider;
use EvolutionCMS\Services\SystemTasks\ConsoleInstallFlowService;
use EvolutionCMS\Services\SystemTasks\SystemTaskRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Schema;

class aMountServiceProvider extends ServiceProvider
{
    /** The manager menu entry, and the name the route prefix is derived from. */
    public const MODULE_NAME = 'aMount';

    /**
     * Menu icons, best first: Tabler names need their SVG in the installed blade-tabler-icons, the
     * last one is Font Awesome 5 for a manager without them (3.6 no longer loads Font Awesome).
     */
    public const MODULE_ICONS = ['tabler-cloud-network', 'tabler-cloud', 'fa fa-cloud-upload-alt'];

    public function register(): void
    {
        // Merged in `register()` rather than `boot()`: the task registration
        // below reads it, and a worker resolves handlers before any boot
        // method of ours has run.
        $this->mergeConfigFrom(dirname(__DIR__) . '/config/aMount.php', 'cms.settings.aMount');

        $this->registerTaskType();
        $this->registerInstallTaskType();
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(dirname(__DIR__) . '/database/migrations');
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', 'aMount');
        $this->loadViewsFrom(dirname(__DIR__) . '/views', 'aMount');

        $this->ensureTranslationFallback();

        if (!Config::isEnabled()) {
            return;
        }

        // Before any plugin sees the request: an SEO canonicaliser answers a mailbox GET with a
        // 301 to a trailing slash, and the computer follows no redirect.
        if (!$this->app->runningInConsole()) {
            NotFound::answerMailbox();
        }

        $this->commands([
            TickCommand::class,
            ServerCommand::class,
            DriversCommand::class,
            DemoCommand::class,
        ]);

        $this->scheduleTick();
        $this->registerEvents();

        if ($this->inBackend()) {
            $this->syncConfigMounts();
            STaskQueue::ensureRegistered();
        }

        $this->registerMcpTools();
        $this->registerManagerModule();
    }

    /**
     * Declare `amount.sync` to the CMS task queue.
     *
     * Registered unconditionally, and in `register()`, because the consumer is
     * `system:task-worker` - a CLI process with no manager session, no module
     * menu and no routes. Gated on being in the backend, queued transfers would
     * be picked up and failed with TASK_TYPE_NOT_ALLOWED.
     *
     * `concurrent`: a transfer does not rewrite the installation, so it must
     * not block site updates the way the exclusive core task types do.
     */
    protected function registerTaskType(): void
    {
        if (!class_exists(SystemTaskRegistry::class)) {
            // An older core without the task registry: the page says so
            // instead of queueing work nothing would run.
            return;
        }

        if (SystemTaskRegistry::has(SyncHandler::TYPE)) {
            return;
        }

        SystemTaskRegistry::register(SyncHandler::TYPE, SyncHandler::class, [
            'mode' => SystemTaskRegistry::MODE_CONCURRENT,
            'parallelism' => max(1, (int) Config::limit('parallelism', 2)),
            'permissions' => ['amount'],
            'label' => 'aMount transfer',
        ]);
    }

    /**
     * Declare `amount.driver_install`: a missing driver's packages, installed by
     * the CMS's console install flow from the manager (see {@see DriverInstaller}).
     *
     * `exclusive` like the core's own installs, so Composer never runs beside a
     * site update or another install; the core's package permission and its
     * super-administrator gate apply to whoever queues it.
     */
    protected function registerInstallTaskType(): void
    {
        if (!class_exists(SystemTaskRegistry::class) || !class_exists(ConsoleInstallFlowService::class)
            || SystemTaskRegistry::has(DriverInstaller::TYPE)) {
            return;
        }

        SystemTaskRegistry::register(DriverInstaller::TYPE, DriverInstallHandler::class, [
            'mode' => SystemTaskRegistry::MODE_EXCLUSIVE,
            'permissions' => [DriverInstaller::PERMISSION],
            'super_admin' => true,
            'creator' => [DriverInstaller::class, 'queue'],
            'label' => 'aMount driver install',
        ]);
    }

    /** `amount:tick` every minute, through the Laravel scheduler the CMS cron line drives. */
    protected function scheduleTick(): void
    {
        $this->app->afterResolving(Schedule::class, static function (Schedule $schedule) {
            foreach ($schedule->events() as $event) {
                if ((string) ($event->description ?? '') === 'amount:tick') {
                    return;
                }
            }

            $schedule->command('amount:tick')->everyMinute()->withoutOverlapping()->name('amount:tick');
        });
    }

    protected function registerEvents(): void
    {
        $events = $this->app['events'];

        if (Config::serveEnabled()) {
            $events->listen('evolution.OnPageNotFound', [NotFound::class, 'handle']);
        }

        // The way back from LendSpare's consent page ("Connect LendSpare"), whatever serving is set to.
        $events->listen('evolution.OnPageNotFound', [ConnectReturn::class, 'handle']);

        $events->listen('evolution.OnManagerDeleteUser', [Cleanup::class, 'user']);
    }

    /** Mirror configuration-defined mounts into rows; only where the tables exist. */
    protected function syncConfigMounts(): void
    {
        try {
            if (Schema::hasTable('amount_mounts') && Schema::hasTable('amount_rules')) {
                Mounts::syncConfigMounts();
            }
        } catch (\Throwable) {
            // Migrations not run yet: nothing to mirror.
        }
    }

    /** Console and manager requests only: never a cost on the front end. */
    protected function inBackend(): bool
    {
        return $this->app->runningInConsole() || (defined('IN_MANAGER_MODE') && IN_MANAGER_MODE === true);
    }

    /**
     * Offer mounts to AI agents when eMCP (evolution-cms/emcp) is installed.
     * A soft dependency: the tool classes extend Laravel MCP's Tool, which
     * only exists alongside eMCP.
     */
    protected function registerMcpTools(): void
    {
        if (!(bool) Config::get('mcp.enabled', true)) {
            return;
        }

        $registry = 'EvolutionCMS\eMCP\Services\ToolRegistry';

        if (!interface_exists('EvolutionCMS\eMCP\Contracts\ToolProvider') || !class_exists($registry)) {
            return;
        }

        $this->app->make($registry)->register(new Mcp\ToolProvider());
    }

    /**
     * The manager menu entry and the routes behind it. `registerRoutingModule()`
     * refuses outside the backend, so the routes exist only where a manager
     * session can reach them.
     */
    protected function registerManagerModule(): void
    {
        $this->app->registerRoutingModule(self::MODULE_NAME, __DIR__ . '/Http/routes.php', $this->moduleIcon());
    }

    /** The first of MODULE_ICONS the manager can draw: `svg()` throws on a Tabler name the installed set lacks. */
    protected function moduleIcon(): string
    {
        $dir = function_exists('svg') ? $this->tablerSvgDir() : null;
        foreach (self::MODULE_ICONS as $icon) {
            if (!str_starts_with($icon, 'tabler-')) {
                return $icon;
            }
            if ($dir !== null && is_file($dir . '/' . substr($icon, 7) . '.svg')) {
                return $icon;
            }
        }

        return 'fa fa-cube';
    }

    protected function tablerSvgDir(): ?string
    {
        $package = 'secondnetwork/blade-tabler-icons';
        if (!class_exists(\Composer\InstalledVersions::class) || !\Composer\InstalledVersions::isInstalled($package)) {
            return null;
        }
        $path = \Composer\InstalledVersions::getInstallPath($package);

        return $path === null ? null : $path . '/resources/svg';
    }

    /**
     * Give the translator a fallback when the CMS has not set one, so a
     * manager language this package ships no file for renders English instead
     * of raw keys.
     */
    protected function ensureTranslationFallback(): void
    {
        try {
            $translator = $this->app['translator'];
        } catch (\Throwable) {
            return;
        }

        if (!method_exists($translator, 'getFallback') || !method_exists($translator, 'setFallback')) {
            return;
        }

        if ((string) $translator->getFallback() !== '') {
            return;
        }

        $fallback = trim((string) config('app.fallback_locale', 'en'));

        $translator->setFallback($fallback !== '' ? $fallback : 'en');
    }
}
