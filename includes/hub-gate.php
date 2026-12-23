<?php
/**
 * 7th Trade Hub shutdown gate. Loaded at the end of includes/functions.php so every
 * page and API endpoint checks the subscription before doing any work.
 */

require_once __DIR__ . '/seventh-tradehub.php';

seventhTradeHubMaybeEnforceShutdown();
