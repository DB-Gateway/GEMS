<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\ViewErrorBag;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$app['url']->forceRootUrl('http://127.0.0.1:8004');
$account = [
    'name' => 'Preview User',
    'initials' => 'PU',
    'source' => 'getms',
    'source_name' => 'Gateway Property',
    'user_type' => 'ADMIN',
];
$modules = config('portal.cards');
foreach ($modules as $slug => &$module) {
    $module['url'] = route('modules.'.$slug);
}
unset($module);
$html = view('welcome', [
    'account' => $account,
    'modules' => $modules,
    'errors' => new ViewErrorBag,
])->render();
$diagnostics = <<<'HTML'
<script>
window.addEventListener('load', () => {
    const cards = [...document.querySelectorAll('.module-card')];
    const links = cards.map(card => {
        const icon = card.querySelector('.module-card__icon');
        const label = card.querySelector('h2');
        let clicks = 0;
        card.addEventListener('click', event => { event.preventDefault(); clicks++; });
        icon.click();
        label.click();
        const style = getComputedStyle(card);
        return {
            module: card.dataset.module,
            href: card.getAttribute('href'),
            clicks,
            background: style.backgroundColor,
            border: style.borderWidth,
            shadow: style.boxShadow,
            icon: getComputedStyle(icon).backgroundColor,
            width: Math.round(card.getBoundingClientRect().width),
        };
    });
    const metrics = {
        viewport: innerWidth,
        pageWidth: document.documentElement.scrollWidth,
        hasAction: Boolean(document.querySelector('.module-card__action, .module-card__arrow')),
        uniqueColors: new Set(links.map(link => link.icon)).size,
        links,
    };
    document.body.dataset.qa = JSON.stringify(metrics);
});
</script>
HTML;
file_put_contents(__DIR__.'/preview.html', str_replace('</body>', $diagnostics.'</body>', $html));
echo "Rendered actual welcome view with eight fixture modules.\n";
