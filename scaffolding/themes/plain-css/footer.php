    <footer class="main-footer">
        <div class="container">
            <div class="footer-content">
                <p>&copy; <?php echo date('Y'); ?> <?php echo \Pramnos\Application\Application::getInstance()->applicationInfo['name']; ?>. All rights reserved.<?php if (\Pramnos\Security\CookieConsent::enabled()): ?> · <a href="#" data-consent-open><?php echo htmlspecialchars(\Pramnos\Framework\Factory::getLanguage()->_('Cookie settings')); ?></a><?php endif; ?></p>
                <?php
                /*
                 * The administration area's own line: the framework version, when Composer can
                 * answer it — nothing on a dev checkout with no `vendor/composer/installed.php`,
                 * rather than a guess. Nowhere else on the site needs to know this.
                 */
                if (\Pramnos\Http\AdminArea::isActive()):
                    $_pfVersion = null;
                    if (class_exists(\Composer\InstalledVersions::class) && \Composer\InstalledVersions::isInstalled('mrpc/pramnosframework')) {
                        $_pfVersion = \Composer\InstalledVersions::getPrettyVersion('mrpc/pramnosframework');
                    }
                ?>
                <p class="admin-footer-meta">Pramnos Framework<?php echo $_pfVersion !== null ? ' v' . htmlspecialchars($_pfVersion, ENT_QUOTES, 'UTF-8') : ''; ?></p>
                <?php endif; ?>
            </div>
        </div>
    </footer>
    <?php
    /*
     * The soft prompt for browser notifications, on every signed-in page. See the tailwind
     * theme's footer for why it is an invitation rather than the permission dialogue itself.
     */
    $_pushUser = \Pramnos\User\User::getCurrentUser();

    if ($_pushUser && (int) ($_pushUser->userid ?? 0) > 1):
    ?>
    <div style="position:fixed;right:16px;bottom:16px;max-width:360px;background:#fff;border:1px solid #ddd;border-radius:6px;padding:14px;box-shadow:0 2px 10px rgba(0,0,0,.15);z-index:50"
         data-push-invite hidden>
        <strong>Notifications on this device</strong>
        <p style="color:#666;font-size:0.85em;margin:4px 0 10px">
            Hear about your account straight away — even when this site is closed.
        </p>
        <button type="button" class="btn btn-primary" data-push-subscribe>Turn on</button>
        <button type="button" class="btn btn-outline" data-push-later>Not now</button>
        <span style="display:block;color:#666;font-size:0.8em;margin-top:6px" data-push-state></span>
    </div>
    <script src="<?php echo assetUrl('assets/js/push.js'); ?>"<?php echo \Pramnos\Push\BrowserScript::attributes(); ?> defer></script>
    <?php endif; ?>
    <?php echo \Pramnos\Security\CookieConsent::tag(sURL); ?>
    <?php echo \Pramnos\Logs\ClientVitals::tag(); /* nothing until 'vitals' => ['sample' => …] */ ?>
    <?php echo \Pramnos\Visits\Visits::tag(); /* nothing until 'visits' => ['sites' => …] */ ?>
    <script src="<?php echo assetUrl('assets/js/pf-utils.js'); ?>"></script>
    <?php // The team's conversations over the administration's pages, for whoever may use them. ?>
    <?php echo \Pramnos\Conversations\Dock::render(); ?>
    <?php $this->document->renderJs(); ?>
