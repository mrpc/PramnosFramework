<?php
/**
 * The navigation rail: the `NavSection::Admin` items from `NavRegistry`, nested one
 * level deep. A child whose parent this user may not see is promoted to the top level
 * rather than dropped, same as the site theme's "Admin" dropdown did before this file
 * replaced it.
 *
 * Plain text links — no icon font ships with a scaffolded project by default. Add one
 * (e.g. `bootstrap-icons`, already in the asset catalog) and an `<i>` per item yourself
 * if the application wants icons; `NavItem::$icon` already carries a name for it.
 */
$_e           = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$_navUser     = \Pramnos\User\User::getCurrentUser() ?: null;
$_navFeatures = \Pramnos\Application\Application::currentInstance()?->applicationInfo['features'] ?? [];
$_nav         = \Pramnos\Application\NavRegistry::getForUser($_navUser, $_navFeatures);
$_adminAll    = $_nav[\Pramnos\Application\NavSection::Admin->value] ?? [];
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
$_uid = (int) ($_navUser->userid ?? 0);
?>
<aside class="bg-base-200 min-h-full w-64 flex flex-col" aria-label="Administration">
    <div class="h-16 flex items-center px-4 border-b border-base-300 font-bold text-lg truncate">
        <a href="<?php echo $_e(adminUrl()); ?>"><?php echo $_e((string) (\Pramnos\Application\Application::currentInstance()?->applicationInfo['name'] ?? '')); ?></a>
    </div>
    <ul class="menu w-full flex-1 overflow-y-auto flex-nowrap">
        <?php foreach ($_top as $_item): ?>
        <?php $_children = $_sub[$_item->id] ?? []; ?>
        <?php $_badge = $_item->badgeCount($_uid); ?>
        <?php if ($_children): ?>
        <li>
            <details open>
                <summary><?php echo $_e($_item->label); ?></summary>
                <ul>
                    <?php if ($_item->url !== ''): ?>
                    <li><a href="<?php echo $_e($_item->url); ?>"><?php echo $_e($_item->label); ?></a></li>
                    <?php endif; ?>
                    <?php foreach ($_children as $_child): ?>
                    <li><a href="<?php echo $_e($_child->url); ?>"><?php echo $_e($_child->label); ?></a></li>
                    <?php endforeach; ?>
                </ul>
            </details>
        </li>
        <?php else: ?>
        <li>
            <a href="<?php echo $_e($_item->url); ?>"<?php echo $_badge > 0 ? ' class="justify-between"' : ''; ?>>
                <?php echo $_e($_item->label); ?>
                <?php if ($_badge > 0): ?><span class="badge badge-sm" aria-label="<?php echo $_badge; ?> unread"><?php echo $_e($_item->badgeLabel($_uid)); ?></span><?php endif; ?>
            </a>
        </li>
        <?php endif; ?>
        <?php endforeach; ?>
    </ul>
</aside>
