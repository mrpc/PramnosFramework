    <footer class="bg-gray-800 text-gray-300 py-8 mt-auto">
        <div class="container mx-auto px-4 max-w-5xl text-center">
            <p class="mb-0">&copy; <?php echo date('Y'); ?> <?php echo \Pramnos\Application\Application::getInstance()->applicationInfo['name']; ?>. All rights reserved.<?php if (\Pramnos\Security\CookieConsent::enabled()): ?> · <a href="#" class="underline hover:text-white" data-consent-open><?php echo htmlspecialchars(\Pramnos\Framework\Factory::getLanguage()->_('Cookie settings')); ?></a><?php endif; ?></p>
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
            <p class="mb-0 text-xs opacity-60">Pramnos Framework<?php echo $_pfVersion !== null ? ' v' . htmlspecialchars($_pfVersion, ENT_QUOTES, 'UTF-8') : ''; ?></p>
            <?php endif; ?>
        </div>
    </footer>
    <?php
    /*
     * The soft prompt for browser notifications, on every signed-in page.
     *
     * The settings screen reaches only the people who go looking — and the people who would
     * most want to know their account was signed in from a new device are not the people
     * browsing their privacy preferences.
     *
     * It is **not** the browser's permission dialogue: that is opened by the button inside it,
     * from a click. A real prompt on page load is denied by most people, and Chrome suppresses
     * it outright for visitors who habitually deny one — so the single chance a site gets is
     * spent before anybody has decided anything.
     *
     * `push.js` decides whether to show it at all: supported browser, permission never asked
     * for, this browser not already subscribed, and no "not now" in the last thirty days.
     */
    $_pushUser = \Pramnos\User\User::getCurrentUser();

    if ($_pushUser && (int) ($_pushUser->userid ?? 0) > 1):
    ?>
    <div class="toast toast-end z-50" data-push-invite hidden>
        <div class="alert alert-info shadow-lg max-w-sm">
            <div>
                <p class="font-semibold">Notifications on this device</p>
                <p class="text-sm opacity-90">
                    Hear about your account straight away — even when this site is closed.
                </p>
                <div class="mt-2 flex gap-2">
                    <button type="button" class="btn btn-sm btn-primary" data-push-subscribe>Turn on</button>
                    <button type="button" class="btn btn-sm btn-ghost" data-push-later>Not now</button>
                </div>
                <span class="text-xs opacity-70" data-push-state></span>
            </div>
        </div>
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
