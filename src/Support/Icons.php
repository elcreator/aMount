<?php

namespace Elcreator\aMount\Support;

/**
 * The page's icons, drawn from the Tabler SVGs the core ships (blade-tabler-icons).
 *
 * The page is its own document in the manager frame and inherits no manager CSS. It used to
 * link the manager's Font Awesome stylesheet, which Evolution 3.6 no longer has. Each icon is
 * now a CSS mask over `currentColor` with the SVG inlined as a data URI, the way the 3.6
 * manager's own manager-icons.css works. A name whose SVG the installed set lacks keeps its
 * Font Awesome class, for a 3.5 manager that still serves that font.
 */
final class Icons
{
    /** Font Awesome names the page asks for => the Tabler icon drawn for them. */
    public const MAP = [
        'arrow-left' => 'arrow-left',
        'check' => 'check',
        'check-circle' => 'circle-check',
        'chevron-left' => 'chevron-left',
        'chevron-right' => 'chevron-right',
        'cloud' => 'cloud',
        'cog' => 'settings',
        'cloud-download' => 'cloud-download',
        'cloud-upload' => 'cloud-upload',
        'download' => 'download',
        'exchange' => 'arrows-exchange',
        'files-o' => 'files',
        'folder' => 'folder',
        'folder-open' => 'folder-open',
        'home' => 'home',
        'list' => 'list',
        'magic' => 'wand',
        'pencil' => 'pencil',
        'play' => 'player-play',
        'plug' => 'plug',
        'plus' => 'plus',
        'refresh' => 'refresh',
        'save' => 'device-floppy',
        'search' => 'search',
        'server' => 'server',
        'stethoscope' => 'stethoscope',
        'stop' => 'player-stop',
        'times' => 'x',
        'times-circle' => 'circle-x',
        'trash' => 'trash',
    ];

    /** @var array<string, string>|null name => data URI, for the names whose SVG exists */
    private ?array $uris = null;

    public function __construct(private ?string $svgDir = null)
    {
        $this->svgDir ??= self::tablerSvgDir();
    }

    /** @return string[] the names drawn from Tabler; the rest stay Font Awesome */
    public function names(): array
    {
        return array_keys($this->uris());
    }

    /** One rule per available icon; rawurlencode() leaves no quote or `<` to break out of the style. */
    public function css(): string
    {
        $css = '';
        foreach ($this->uris() as $name => $uri) {
            $css .= '.am-i-' . $name . '{--am-i:url("' . $uri . '")}' . "\n";
        }

        return $css;
    }

    /** The markup of one static icon in the template. */
    public function tag(string $name): string
    {
        $class = isset($this->uris()[$name]) ? 'am-i am-i-' . $name : 'fa fa-' . $name;

        return '<i class="' . htmlspecialchars($class, ENT_QUOTES) . '" aria-hidden="true"></i>';
    }

    public static function tablerSvgDir(): ?string
    {
        $package = 'secondnetwork/blade-tabler-icons';
        if (!class_exists(\Composer\InstalledVersions::class) || !\Composer\InstalledVersions::isInstalled($package)) {
            return null;
        }
        $path = \Composer\InstalledVersions::getInstallPath($package);

        return $path === null ? null : $path . '/resources/svg';
    }

    /** @return array<string, string> */
    private function uris(): array
    {
        if ($this->uris !== null) {
            return $this->uris;
        }

        $this->uris = [];
        foreach (self::MAP as $name => $tabler) {
            $file = $this->svgDir === null ? '' : $this->svgDir . '/' . $tabler . '.svg';
            $svg = $file !== '' && is_file($file) ? (string) file_get_contents($file) : '';
            if (str_contains($svg, '<svg')) {
                $this->uris[$name] = 'data:image/svg+xml,' . rawurlencode((string) preg_replace('/\s+/', ' ', trim($svg)));
            }
        }

        return $this->uris;
    }
}
