<?php

namespace Elcreator\aMount\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * The module page.
 *
 * Rendered inside the manager's main frame, so it owns its whole document. It
 * is handed only what cannot be derived in the browser: the route prefix (a
 * hash of the module name, so not guessable), the Font Awesome stylesheet where
 * the manager still has one, and the CSRF token. Everything else is fetched from
 * `/bootstrap`.
 */
class PageController extends Controller
{
    public const FONT_AWESOME = 'style/common/font-awesome/css/font-awesome.min.css';

    public function index(Request $request): View
    {
        if (!$this->actor()->mayUse()) {
            return view('aMount::denied');
        }

        return view('aMount::page', [
            // Every fetch the page makes is relative to this; no script spells out a module path.
            'baseUrl' => rtrim($request->getBaseUrl() . $request->getPathInfo(), '/'),
            // Icons are Tabler masks (Support\Icons); Font Awesome only backs a name without an
            // SVG, and only where the manager still ships it (3.5; 3.6 dropped it).
            'iconsUrl' => $this->managerFileExists(self::FONT_AWESOME) ? $this->managerAsset(self::FONT_AWESOME) : null,
            'csrfToken' => $this->csrfToken(),
        ]);
    }

    private function managerFileExists(string $path): bool
    {
        $manager = defined('EVO_MANAGER_PATH')
            ? (string) EVO_MANAGER_PATH
            : (defined('EVO_BASE_PATH') ? rtrim((string) EVO_BASE_PATH, '/\\') . '/' . (defined('MGR_DIR') ? trim((string) MGR_DIR, '/') : 'manager') . '/' : '');

        return $manager !== '' && is_file(rtrim($manager, '/\\') . '/media/' . ltrim($path, '/'));
    }

    /**
     * A URL for a file under `manager/media/`.
     *
     * `EVO_MANAGER_URL` is right under a request but derived from the working
     * directory when nothing serves, so a value that does not look like a URL is
     * rebuilt from `MGR_DIR`.
     */
    private function managerAsset(string $path): string
    {
        $base = defined('EVO_MANAGER_URL') ? (string) EVO_MANAGER_URL : '';

        if ($base === '' || !preg_match('#^(?:https?:)?//|^/#', $base)) {
            $base = '/' . (defined('MGR_DIR') ? trim((string) MGR_DIR, '/') : 'manager') . '/';
        }

        return rtrim($base, '/') . '/media/' . ltrim($path, '/');
    }
}
