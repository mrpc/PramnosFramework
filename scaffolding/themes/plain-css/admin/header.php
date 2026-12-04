<?php
/**
 * The admin header and, under it, the nav: the `NavSection::Admin` items from
 * `NavRegistry`, nested one level deep (a child whose parent this user may not see is
 * promoted to the top level rather than dropped).
 */
$_e     = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$_user  = \Pramnos\User\User::getCurrentUser() ?: null;
$_app   = \Pramnos\Application\Application::currentInstance();
$_nav   = \Pramnos\Application\NavRegistry::getForUser($_user, $_app?->applicationInfo['features'] ?? []);
$_admin = $_nav[\Pramnos\Application\NavSection::Admin->value] ?? [];
$_uid   = (int) ($_user->userid ?? 0);

$_top = [];
$_sub = [];
foreach ($_admin as $_item) {
    if ($_item->parent === null) {
        $_top[] = $_item;
    } else {
        $_sub[$_item->parent][] = $_item;
    }
}
?>
<header class="admin-header">
    <a href="<?php echo $_e(adminUrl()); ?>" class="admin-header-brand"><?php echo $_e((string) ($_app?->applicationInfo['name'] ?? '')); ?></a>

    <?php if ($_admin !== [] && \Pramnos\Search\Registry::loadDefinitions()): ?>
        <div class="pf-omnibox-item"><?php echo (new \Pramnos\Html\SearchBox())->render(); ?></div>
    <?php endif; ?>

    <div class="admin-header-tools">
        <?php echo \Pramnos\Llm\Analyst\Analyst::headerButton(); ?>
        <?php echo \Pramnos\Html\NotificationBell::render(); ?>
        <a href="<?php echo $_e(sURL); ?>" class="admin-header-back">&larr; Site</a>
    </div>
</header>

<nav class="admin-nav" aria-label="Administration">
    <ul>
        <?php foreach ($_top as $_item): ?>
        <li>
            <a href="<?php echo $_e($_item->url); ?>"><?php echo $_e($_item->label); ?><?php echo $_item->badgeHtml($_uid); ?></a>
            <?php if (!empty($_sub[$_item->id])): ?>
            <ul>
                <?php foreach ($_sub[$_item->id] as $_child): ?>
                <li><a href="<?php echo $_e($_child->url); ?>"><?php echo $_e($_child->label); ?><?php echo $_child->badgeHtml($_uid); ?></a></li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </li>
        <?php endforeach; ?>
    </ul>
</nav>
