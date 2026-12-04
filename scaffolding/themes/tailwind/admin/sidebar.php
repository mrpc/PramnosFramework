<?php
/**
 * The navigation rail: the `NavSection::Admin` items from `NavRegistry`, nested one
 * level deep and grouped under `NavItem::$group` headings. A child whose parent this
 * user may not see is promoted to the top level rather than dropped, same as the site
 * theme's "Admin" dropdown did before this file replaced it.
 *
 * A section's children show only while that section (or one of its children) is where
 * the visitor is — not always expanded. `<details open>` was this file's first shape
 * and it was wrong twice: a `<summary>` cannot be a link, so the parent's own screen
 * needed a row of its own, which rendered its label twice, one under the other, and
 * highlighted both while the section was open.
 *
 * `NavItem::$icon` is a name, not markup — mapped below to a small built-in set of
 * stroked 24×24 paths so a name with no entry renders no icon rather than a broken one.
 * An application with its own icon set overrides this file after `pramnos init` and
 * swaps the map; nothing else here depends on which icons it draws.
 */
$_e           = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$_navUser     = \Pramnos\User\User::getCurrentUser() ?: null;
$_navFeatures = \Pramnos\Application\Application::currentInstance()?->applicationInfo['features'] ?? [];
$_nav         = \Pramnos\Application\NavRegistry::getForUser($_navUser, $_navFeatures);
$_adminAll    = $_nav[\Pramnos\Application\NavSection::Admin->value] ?? [];
$_userItems   = $_nav[\Pramnos\Application\NavSection::User->value] ?? [];
$_adminIds    = array_map(static fn ($i) => $i->id, $_adminAll);
$_top         = [];
$_sub         = [];
foreach ($_adminAll as $_item) {
    if ($_item->parent === null || !in_array($_item->parent, $_adminIds, true)) {
        $_top[] = $_item;
    } else {
        $_sub[$_item->parent][] = $_item;
    }
}
$_blocks = [];
foreach ($_top as $_item) {
    $_blocks[$_item->group ?? ''][] = $_item;
}
$_uid = (int) ($_navUser->userid ?? 0);

/** Which top-level item is the page being rendered — compared on the controller, not a hardcoded map. */
$_current  = strtolower((string) \Pramnos\Http\Request::getInstance()->getController());
$_isActive = static function (string $url) use ($_current): bool {
    $path    = strtolower(trim((string) parse_url($url, PHP_URL_PATH), '/'));
    $last    = strrpos($path, '/');
    $segment = $last === false ? $path : substr($path, $last + 1);

    return $segment !== '' && $segment === $_current;
};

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
<aside class="bg-base-200 min-h-full w-64 flex flex-col" aria-label="Administration">
    <div class="h-16 flex items-center px-4 border-b border-base-300 font-bold text-lg truncate">
        <a href="<?php echo $_e(adminUrl()); ?>"><?php echo $_e((string) (\Pramnos\Application\Application::currentInstance()?->applicationInfo['name'] ?? '')); ?></a>
    </div>
    <ul class="menu w-full flex-1 overflow-y-auto flex-nowrap">
        <?php if ($_top === []): ?>
        <li class="menu-title">No administration entries</li>
        <?php endif; ?>
        <?php foreach ($_blocks as $_groupName => $_items): ?>
            <?php if ($_groupName !== ''): ?>
        <li class="menu-title text-xs uppercase tracking-wider"><?php echo $_e((string) $_groupName); ?></li>
            <?php endif; ?>
            <?php foreach ($_items as $_item): ?>
            <?php
            $_children    = $_sub[$_item->id] ?? [];
            $_badge       = $_item->badgeCount($_uid);
            $_selfActive  = $_isActive($_item->url);
            $_childActive = false;
            foreach ($_children as $_child) {
                if ($_isActive($_child->url)) {
                    $_childActive = true;
                    break;
                }
            }
            ?>
        <li>
            <a href="<?php echo $_e($_item->url); ?>"<?php echo $_selfActive ? ' class="menu-active"' : ($_badge > 0 ? ' class="justify-between"' : ''); ?>>
                <?php echo $_icon($_item->icon); ?><?php echo $_e($_item->label); ?>
                <?php if ($_badge > 0): ?><span class="badge badge-sm" aria-label="<?php echo $_badge; ?> unread"><?php echo $_e($_item->badgeLabel($_uid)); ?></span><?php endif; ?>
            </a>
            <?php if ($_children && ($_selfActive || $_childActive)): ?>
            <ul>
                <?php foreach ($_children as $_child): ?>
                <li><a href="<?php echo $_e($_child->url); ?>"<?php echo $_isActive($_child->url) ? ' class="menu-active"' : ''; ?>><?php echo $_icon($_child->icon); ?><?php echo $_e($_child->label); ?></a></li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </li>
            <?php endforeach; ?>
        <?php endforeach; ?>
    </ul>
    <?php // Below the fold on purpose: the way out does not need scrolling back up to find. ?>
    <ul class="menu w-full border-t border-base-300 shrink-0">
        <li><a href="<?php echo $_e(sURL); ?>">&larr; Back to the site</a></li>
        <?php foreach ($_userItems as $_item): ?>
        <li><a href="<?php echo $_e($_item->url); ?>"><?php echo $_e($_item->label); ?></a></li>
        <?php endforeach; ?>
    </ul>
</aside>
