<?php
// app/themes/admin/footer.php — $this is the theme object, so the include works as-is.
// Reuses the site theme's footer: renderJs(), pf-utils.js, the push-notification
// invite, cookie consent, and the conversations dock. Nothing admin-specific belongs
// here.
include __DIR__ . '/../default/footer.php';
