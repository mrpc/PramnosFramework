<?php
/**
 * The admin toolbar: the drawer's menu button (phones), cross-entity search when the
 * application registered one, the side panel (Ask/Help), the notification bell, and the
 * signed-in user's own menu.
 *
 * The user menu is drawn from `NavSection::User` — the same registry entries
 * (Account, Logout, …) the site theme's header already reads — so nothing about a
 * particular application is hardcoded here.
 */
$_e           = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$_lang        = \Pramnos\Translator\Language::getInstance();
$_navUser     = \Pramnos\User\User::getCurrentUser() ?: null;
$_navFeatures = \Pramnos\Application\Application::currentInstance()?->applicationInfo['features'] ?? [];
$_nav         = \Pramnos\Application\NavRegistry::getForUser($_navUser, $_navFeatures);
$_userItems   = $_nav[\Pramnos\Application\NavSection::User->value] ?? [];
$_initials    = $_navUser !== null
    ? mb_strtoupper(mb_substr((string) ($_navUser->username ?? ''), 0, 2))
    : '';
$_title       = (string) (\Pramnos\Framework\Factory::getDocument()->title ?? '');
$_role        = \Pramnos\User\Roles::label($_navUser);
$_email       = (string) ($_navUser->email ?? '');
$_currentLang = (string) $_lang->currentlang();
try {
    $_languages = (array) $_lang::getLanguages();
} catch (\Throwable) {
    $_languages = [];
}

/** Stroked 24×24 paths, so one class controls size and `currentColor` carries the theme. */
$_icons = [
    'gauge'    => 'M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z',
    'users'    => 'M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z',
    'settings' => 'M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z',
    'mail'     => 'M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z',
    'bell'     => 'M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9',
    'document' => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z',
    'shield'   => 'M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-.34-.014-.677-.041-1.011z',
    'key'      => 'M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z',
    'server'   => 'M5 12h14M5 12a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v4a2 2 0 01-2 2M5 12a2 2 0 00-2 2v4a2 2 0 002 2h14a2 2 0 002-2v-4a2 2 0 00-2-2m-2-4h.01M17 16h.01',
    'history'  => 'M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z',
    'puzzle'   => 'M11 4a2 2 0 114 0v1a1 1 0 001 1h3a1 1 0 011 1v3a1 1 0 01-1 1h-1a2 2 0 100 4h1a1 1 0 011 1v3a1 1 0 01-1 1h-3a1 1 0 01-1-1v-1a2 2 0 10-4 0v1a1 1 0 01-1 1H7a1 1 0 01-1-1v-3a1 1 0 00-1-1H4a2 2 0 110-4h1a1 1 0 001-1V7a1 1 0 011-1h3a1 1 0 001-1V4z',
    'building' => 'M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4',
];

/** One icon, or nothing when the name is unknown or unset. */
$_icon = static function (?string $name) use ($_icons, $_e): string {
    if ($name === null || !isset($_icons[$name])) {
        return '';
    }

    return '<svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 shrink-0 opacity-70"'
        . ' fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">'
        . '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="'
        . $_e($_icons[$name]) . '"/></svg>';
};
?>
<header class="admin-header sticky top-0 z-30 bg-base-100 border-b border-base-300">
    <div class="navbar gap-2 px-4 min-h-16">
        <label for="admin-nav" class="btn btn-ghost btn-square btn-sm lg:hidden" aria-label="<?php echo $_e($_lang->_('Menu')); ?>">&#9776;</label>

        <div class="ms-auto flex items-center gap-1">
            <?php if (\Pramnos\Search\Registry::loadDefinitions()): ?>
            <div class="w-48 md:w-56">
                <?php echo (new \Pramnos\Html\SearchBox())->render(); ?>
            </div>
            <?php endif; ?>
            <?php echo \Pramnos\Llm\Analyst\Analyst::headerButton(); ?>
            <?php echo \Pramnos\Html\NotificationBell::headerButton('', '', ['url' => adminUrl('Notifications')]); ?>

            <?php if ($_navUser !== null): ?>
            <div class="dropdown dropdown-end">
                <div tabindex="0" role="button" class="btn btn-ghost btn-circle" title="<?php echo $_e($_lang->_('My Account')); ?>">
                    <div class="avatar avatar-placeholder">
                        <div class="bg-neutral text-neutral-content w-8 rounded-full">
                            <span class="text-xs"><?php echo $_e($_initials); ?></span>
                        </div>
                    </div>
                </div>
                <ul tabindex="0" class="dropdown-content menu bg-base-100 rounded-box z-40 w-64 p-2 shadow-lg border border-base-300 mt-2">
                    <li class="pf-account-menu-header flex-row items-center gap-3 px-2 py-2 mb-1 border-b border-base-300">
                        <div class="avatar avatar-placeholder">
                            <div class="bg-neutral text-neutral-content w-9 rounded-full">
                                <span class="text-sm"><?php echo $_e($_initials); ?></span>
                            </div>
                        </div>
                        <div class="flex flex-col min-w-0">
                            <span class="font-semibold truncate">
                                <?php echo $_e((string) ($_navUser->username ?? '')); ?>
                                <?php if ($_role !== null): ?><span class="badge badge-ghost badge-xs uppercase align-middle"><?php echo $_e($_role); ?></span><?php endif; ?>
                            </span>
                            <?php if ($_email !== ''): ?><span class="text-xs opacity-60 truncate"><?php echo $_e($_email); ?></span><?php endif; ?>
                        </div>
                    </li>
                    <?php foreach ($_userItems as $_item): ?>
                    <li><a href="<?php echo $_e($_item->url); ?>"><?php echo $_icon($_item->icon); ?><?php echo $_e($_item->label); ?></a></li>
                    <?php endforeach; ?>
                    <li>
                        <div class="px-2 pt-1 text-xs opacity-60"><?php echo $_e($_lang->_('Appearance')); ?></div>
                        <div class="flex gap-1 px-2 pb-1" role="group" aria-label="<?php echo $_e($_lang->_('Appearance')); ?>">
                            <button type="button" class="btn btn-xs btn-ghost flex-1" data-pf-theme="light"><?php echo $_e($_lang->_('Light')); ?></button>
                            <button type="button" class="btn btn-xs btn-ghost flex-1" data-pf-theme="dark"><?php echo $_e($_lang->_('Dark')); ?></button>
                            <button type="button" class="btn btn-xs btn-ghost flex-1" data-pf-theme="system"><?php echo $_e($_lang->_('System')); ?></button>
                        </div>
                    </li>
                    <li>
                        <div class="px-2 pt-1 text-xs opacity-60"><?php echo $_e($_lang->_('Font size')); ?></div>
                        <div class="flex gap-1 px-2 pb-1" role="group" aria-label="<?php echo $_e($_lang->_('Font size')); ?>">
                            <button type="button" class="btn btn-xs btn-ghost flex-1 text-xs" data-pf-fontsize="sm">A</button>
                            <button type="button" class="btn btn-xs btn-ghost flex-1 text-sm" data-pf-fontsize="md">A</button>
                            <button type="button" class="btn btn-xs btn-ghost flex-1 text-base" data-pf-fontsize="lg">A</button>
                            <button type="button" class="btn btn-xs btn-ghost flex-1 text-lg" data-pf-fontsize="xl">A</button>
                        </div>
                    </li>
                    <?php if (count($_languages) > 1): ?>
                    <li>
                        <div class="px-2 pt-1 text-xs opacity-60"><?php echo $_e($_lang->_('Language')); ?></div>
                        <div class="flex flex-wrap gap-1 px-2 pb-1" role="group" aria-label="<?php echo $_e($_lang->_('Language')); ?>">
                            <?php foreach ($_languages as $_oneLang): ?>
                            <button type="button" class="btn btn-xs btn-ghost flex-1<?php echo $_oneLang === $_currentLang ? ' btn-active' : ''; ?>" data-pf-lang="<?php echo $_e((string) $_oneLang); ?>"><?php echo $_e(ucfirst((string) $_oneLang)); ?></button>
                            <?php endforeach; ?>
                        </div>
                    </li>
                    <?php endif; ?>
                </ul>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <?php if ($_title !== ''): ?>
    <div class="px-4 pb-3 -mt-1">
        <h1 class="text-base font-semibold truncate"><?php echo $_e($_title); ?></h1>
    </div>
    <?php endif; ?>
</header>
<script>
(function () {
    var buttons = document.querySelectorAll('[data-pf-theme]');
    function markActive(choice) {
        buttons.forEach(function (btn) {
            // daisyUI's own "pressed" look, so a ghost button needs nothing else to read as selected.
            btn.classList.toggle('btn-active', btn.getAttribute('data-pf-theme') === choice);
        });
    }
    var stored = null;
    try { stored = localStorage.getItem('pf-theme'); } catch (e) {}
    markActive(stored || 'system');
    buttons.forEach(function (btn) {
        btn.addEventListener('click', function () {
            var choice = btn.getAttribute('data-pf-theme');
            try {
                if (choice === 'system') {
                    localStorage.removeItem('pf-theme');
                    document.documentElement.removeAttribute('data-theme');
                } else {
                    localStorage.setItem('pf-theme', choice);
                    document.documentElement.setAttribute('data-theme', choice);
                }
            } catch (e) { /* private mode: nothing persists across reloads */ }
            markActive(choice);
        });
    });

    /* Same pattern, a second independent group: a page-wide type scale, not the palette. */
    var sizeButtons = document.querySelectorAll('[data-pf-fontsize]');
    function markSizeActive(choice) {
        sizeButtons.forEach(function (btn) {
            btn.classList.toggle('btn-active', btn.getAttribute('data-pf-fontsize') === choice);
        });
    }
    var storedSize = null;
    try { storedSize = localStorage.getItem('pf-fontsize'); } catch (e) {}
    markSizeActive(storedSize || 'md');
    sizeButtons.forEach(function (btn) {
        btn.addEventListener('click', function () {
            var choice = btn.getAttribute('data-pf-fontsize');
            try { localStorage.setItem('pf-fontsize', choice); } catch (e) {}
            document.documentElement.setAttribute('data-fontsize', choice);
            markSizeActive(choice);
        });
    });
    if (storedSize && storedSize !== 'md') {
        document.documentElement.setAttribute('data-fontsize', storedSize);
    }

    /* The language switcher needs no state of its own: the server already rendered which
     * button is current, from the request that got us here — a click just asks for the
     * other one, the same `?lang=` `Application::resolveLanguage()` already reads. */
    document.querySelectorAll('[data-pf-lang]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var url = new URL(window.location.href);
            url.searchParams.set('lang', btn.getAttribute('data-pf-lang'));
            window.location.href = url.toString();
        });
    });
})();
</script>
