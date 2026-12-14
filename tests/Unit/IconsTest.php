<?php

use Elcreator\aMount\Support\Icons;

/** @return string[] every icon name the templates and the page script ask for */
function amountIconNamesInViews(): array
{
    $names = [];
    foreach (glob(dirname(__DIR__, 2) . '/views/{,partials/}*.blade.php', GLOB_BRACE) ?: [] as $file) {
        $source = (string) file_get_contents($file);
        foreach ([
            "/\\bicon\\(\\s*'([a-z0-9-]+)'/",
            "/\\bicon:\\s*'([a-z0-9-]+)'/",
            "/\\bemptyState\\(\\s*'([a-z0-9-]+)'/",
            "/->tag\\('([a-z0-9-]+)'\\)/",
            "/\\bicon\\([^)]*\\?\\s*'([a-z0-9-]+)'\\s*:\\s*'([a-z0-9-]+)'/",
        ] as $pattern) {
            preg_match_all($pattern, $source, $m);
            array_push($names, ...$m[1], ...($m[2] ?? []));
        }
    }

    return array_values(array_unique($names));
}

function amountIconDir(array $svgs): string
{
    $dir = sys_get_temp_dir() . '/amount-icons-' . bin2hex(random_bytes(4));
    mkdir($dir);
    foreach ($svgs as $name => $svg) {
        file_put_contents($dir . '/' . $name . '.svg', $svg);
    }

    return $dir;
}

function amountIconDirRemove(string $dir): void
{
    array_map('unlink', glob($dir . '/*.svg') ?: []);
    rmdir($dir);
}

it('maps every icon the page uses to a Tabler icon', function () {
    $used = amountIconNamesInViews();

    expect($used)->toContain('cloud', 'check-circle', 'times-circle', 'trash')
        ->and(array_diff($used, array_keys(Icons::MAP)))->toBe([]);
});

it('maps only to Tabler icons the installed set has', function () {
    $dir = Icons::tablerSvgDir();
    if ($dir === null) {
        $this->markTestSkipped('blade-tabler-icons is not installed.');
    }

    $missing = array_filter(Icons::MAP, static fn (string $tabler) => !is_file($dir . '/' . $tabler . '.svg'));

    expect($missing)->toBe([]);
});

it('inlines each available SVG as a mask and leaves the rest to Font Awesome', function () {
    $dir = amountIconDir(['cloud' => "<svg xmlns=\"http://www.w3.org/2000/svg\">\n  <path d=\"M1 1\" />\n</svg>\n"]);

    try {
        $icons = new Icons($dir);
        $css = $icons->css();

        expect($icons->names())->toBe(['cloud'])
            ->and($css)->toStartWith('.am-i-cloud{--am-i:url("data:image/svg+xml,%3Csvg%20xmlns%3D%22')
            // Nothing in the data can close the url("...") or the <style> it sits in.
            ->and(substr_count($css, '"'))->toBe(2)
            ->and($css)->not->toContain('<')
            ->and($icons->tag('cloud'))->toBe('<i class="am-i am-i-cloud" aria-hidden="true"></i>')
            ->and($icons->tag('server'))->toBe('<i class="fa fa-server" aria-hidden="true"></i>');
    } finally {
        amountIconDirRemove($dir);
    }
});

it('falls back to Font Awesome everywhere without a Tabler set', function () {
    $icons = new Icons(sys_get_temp_dir() . '/amount-no-icons-' . bin2hex(random_bytes(4)));

    expect($icons->names())->toBe([])
        ->and($icons->css())->toBe('')
        ->and($icons->tag('cloud'))->toBe('<i class="fa fa-cloud" aria-hidden="true"></i>');
});
