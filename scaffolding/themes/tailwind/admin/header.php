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
?>
<header class="admin-header sticky top-0 z-30 bg-base-100 border-b border-base-300">
    <div class="navbar gap-2 px-4 min-h-16">
        <label for="admin-nav" class="btn btn-ghost btn-square btn-sm lg:hidden" aria-label="<?php echo $_e($_lang->_('Menu')); ?>">&#9776;</label>

        <?php if (\Pramnos\Search\Registry::loadDefinitions()): ?>
        <div class="flex-1 max-w-md">
            <?php echo (new \Pramnos\Html\SearchBox())->render(); ?>
        </div>
        <?php endif; ?>

        <div class="ms-auto flex items-center gap-1">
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
                <ul tabindex="0" class="dropdown-content menu bg-base-100 rounded-box z-40 w-56 p-2 shadow-lg border border-base-300 mt-2">
                    <?php foreach ($_userItems as $_item): ?>
                    <li><a href="<?php echo $_e($_item->url); ?>"><?php echo $_e($_item->label); ?></a></li>
                    <?php endforeach; ?>
                    <li>
                        <div class="px-2 pt-1 text-xs opacity-60"><?php echo $_e($_lang->_('Appearance')); ?></div>
                        <div class="flex gap-1 px-2 pb-1" role="group" aria-label="<?php echo $_e($_lang->_('Appearance')); ?>">
                            <button type="button" class="btn btn-xs btn-ghost flex-1" data-pf-theme="light"><?php echo $_e($_lang->_('Light')); ?></button>
                            <button type="button" class="btn btn-xs btn-ghost flex-1" data-pf-theme="dark"><?php echo $_e($_lang->_('Dark')); ?></button>
                            <button type="button" class="btn btn-xs btn-ghost flex-1" data-pf-theme="system"><?php echo $_e($_lang->_('System')); ?></button>
                        </div>
                    </li>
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
})();
</script>
