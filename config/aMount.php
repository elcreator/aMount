<?php

/**
 * aMount configuration, merged under `cms.settings.aMount`.
 *
 * Override any key from `core/custom/config/cms/settings/aMount.php`. Secrets
 * belong in the environment (or in `mounts` below), never in a database dump
 * you hand to someone.
 */
return [
    'enable' => (bool) env('AMOUNT_ENABLE', true),

    /*
     * Which queue carries the uploads.
     *   auto    sTask when it is installed, otherwise the CMS's own system
     *           task queue
     *   system  always the CMS's system task queue (system:task-worker)
     *   stask   always sTask (stask:worker)
     */
    'queue' => [
        'driver' => env('AMOUNT_QUEUE', 'auto'),
    ],

    'limits' => [
        // Wall-clock budget of one slice on the system queue. A slice never
        // abandons a file mid-upload: it stops between files and queues its
        // successor. On sTask less, when its `execution_timeout` asks for it.
        'slice_seconds' => 240,
        'parallelism' => 2,
        // A run whose heartbeat is older than this is considered abandoned
        // (killed worker, rebooted host) and is queued again by `amount:tick`.
        'stale_after' => 900,
        'max_attempts' => 5,
        // How many times one file from or to a computer is tried in all when the line keeps
        // breaking, even if every try brings it a little further.
        'computer_attempts' => 500,
        'history_days' => 60,
    ],

    'serve' => [
        // Answer requests for offloaded public files that no longer exist on
        // disk (OnPageNotFound). Needs the web server to hand missing files to
        // the CMS: see the Server tab, or `php artisan amount:server`.
        'enabled' => true,
        // auto: redirect when the mount has a public base URL, otherwise proxy.
        'mode' => 'auto',
        'cache_seconds' => 3600,
        // Lifetime of a signed link to a private file.
        'temporary_url_ttl' => 600,
    ],

    /*
     * "My computer" (the ai-computer driver: folders shared from the person's own computers
     * through LendSpare, lendspare.com).
     *   public_url  this site's address for a computer to connect to (so the bytes skip the
     *               relay); the CLI worker cannot see it otherwise. A string, or with
     *               sMultisite a map of site key => URL. Null: worked out (sMultisite, the
     *               address the aMount page was opened at, a pinned EVO_SITE_URL).
     *   api_key     the LendSpare key used when a mount has none.
     *   url         LendSpare's API address; null = https://lendspare.com/api/v1.
     */
    'computers' => [
        'public_url' => env('AMOUNT_PUBLIC_URL'),
        'api_key' => env('AMOUNT_GATEWAY_KEY'),
        'url' => env('AMOUNT_LENDSPARE_URL'),
    ],

    /*
     * What lets managers connect a drive without keys or tokens. Normally an administrator enters it on
     * the page (Mounts -> Set up drives); what is given here wins. The address to register at Google,
     * Microsoft and Dropbox is shown there too: https://<site>/amount/connect-return.
     *   redirect_uri     only when the site is reached at another address than visitors use
     *   gdrive|onedrive|dropbox   the OAuth app behind the "Connect" button
     *   google_accounts  service accounts people share a Drive folder with: `json` is the key or the
     *                    path to its file, `access` is admins (default), user (with `user_id`) or all.
     *                    With `all` a manager who knows the link of a colleague's folder can mount it.
     */
    'apps' => [
        'redirect_uri' => env('AMOUNT_OAUTH_REDIRECT_URI'),
        'gdrive' => ['client_id' => env('AMOUNT_GOOGLE_CLIENT_ID'), 'client_secret' => env('AMOUNT_GOOGLE_CLIENT_SECRET')],
        'onedrive' => ['client_id' => env('AMOUNT_MICROSOFT_CLIENT_ID'), 'client_secret' => env('AMOUNT_MICROSOFT_CLIENT_SECRET'),
            'tenant' => env('AMOUNT_MICROSOFT_TENANT', 'common')],
        'dropbox' => ['client_id' => env('AMOUNT_DROPBOX_APP_KEY'), 'client_secret' => env('AMOUNT_DROPBOX_APP_SECRET')],
        'google_accounts' => [
            // ['json' => env('AMOUNT_GOOGLE_SERVICE_ACCOUNT'), 'access' => 'admins'],
        ],
    ],

    'server' => [
        // Where `amount:server --write` puts generated include files. Inside
        // core/, so it is never web-accessible. Null = core/custom/amount.
        'include_dir' => null,
    ],

    /*
     * Mounts defined in code or environment. Read-only in the manager, usable
     * by everyone holding `amount` (or only by the listed user groups), and
     * the place for credentials that must not live in the database. Example:
     *
     * 'mounts' => [
     *     'offsite' => [
     *         'name'    => 'Off-site backups',
     *         'driver'  => 's3',
     *         'config'  => ['bucket' => env('S3_BUCKET'), 'region' => 'eu-central-1',
     *                       'key' => env('S3_KEY'), 'secret' => env('S3_SECRET')],
     *         'options' => ['public_url' => null],
     *         'groups'  => [],   // user group ids; empty = everyone with `amount`
     *     ],
     * ],
     */
    'mounts' => [],
];
