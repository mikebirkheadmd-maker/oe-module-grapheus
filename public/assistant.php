<?php

/**
 * Grapheus Assistant: set up OpenEMR, "show me how", and daily tasks, by chat.
 *
 * @package   Grapheus
 * @copyright Copyright (c) 2026 Exetazo Health
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once dirname(__FILE__, 5) . "/globals.php";
require_once dirname(__DIR__) . '/src/Compat.php';
(new \OpenEMR\Core\ModulesClassLoader(\Exetazo\Grapheus\Compat::fileroot()))->registerNamespaceIfNotExists('Exetazo\\Grapheus\\', dirname(__DIR__) . '/src');

use OpenEMR\Core\Header;

$base = \Exetazo\Grapheus\Compat::moduleUrl();
?>
<!doctype html>
<html>
<head>
    <title><?php echo xlt('Grapheus Assistant'); ?></title>
    <?php Header::setupHeader(['dompurify']); ?>
    <link rel="icon" type="image/png" sizes="32x32" href="<?php echo attr($base); ?>/assets/img/grapheus-icon-32.png">
    <link rel="stylesheet" href="<?php echo attr($base); ?>/assets/grapheus.css?v=4">
</head>
<body class="body_top">
<div id="grapheus" class="container py-3" data-api="<?php echo attr($base . '/api.php'); ?>" data-csrf="<?php echo attr(\Exetazo\Grapheus\Compat::csrfToken()); ?>">
    <div class="d-flex align-items-center mb-2">
        <img class="g-brand-icon mr-2" src="<?php echo attr($base); ?>/assets/img/grapheus-icon-32.png" srcset="<?php echo attr($base); ?>/assets/img/grapheus-icon-180.png 2x" width="22" height="22" alt=""><h4 class="mb-0 mr-2">Grapheus Assistant</h4><small class="text-muted"><?php echo xlt('by Exetazo'); ?></small>
        <div class="ml-auto g-menu">
            <button type="button" class="btn btn-sm btn-link g-menu-btn" id="a-menu-btn" aria-haspopup="true" aria-expanded="false" title="<?php echo xla('More'); ?>">&#8943;</button>
            <div class="g-menu-list d-none" id="a-menu" role="menu">
                <button type="button" role="menuitem" class="g-menu-item d-none" id="a-menu-doc"><?php echo xlt('Add a document to this chart'); ?></button>
                <a role="menuitem" class="g-menu-item d-none" id="a-menu-account" target="_blank" rel="noopener"><?php echo xlt('Your Grapheus account'); ?> &#8599;</a>
                <div class="g-menu-note" id="a-role"></div>
            </div>
        </div>
    </div>
    <div id="g-msg" class="alert d-none" role="status"></div>
    <div id="a-connect" class="card mb-3 d-none"><div class="card-body">
        <p class="mb-2" id="a-connect-text"></p>
        <button class="btn btn-primary d-none" id="a-connect-btn"><?php echo xlt('Connect the practice Grapheus account'); ?></button>
    </div></div>
    <div id="a-chat" class="d-none">
        <div id="a-thread" class="g-thread mb-2"></div>
        <form id="a-form" class="d-flex align-items-stretch">
            <button type="button" class="btn btn-light g-clip d-none mr-1" id="a-clip" title="<?php echo xla('Add a document to the chart that is open'); ?>" aria-label="<?php echo xla('Add a document to the chart that is open'); ?>">
                <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="M21 11.5l-8.6 8.6a5.5 5.5 0 0 1-7.8-7.8l8.6-8.6a3.7 3.7 0 0 1 5.2 5.2l-8.6 8.6a1.8 1.8 0 0 1-2.6-2.6l7.9-7.9"/></svg>
            </button>
            <input type="file" id="a-file" class="d-none" accept=".pdf,.png,.jpg,.jpeg,.gif,.tif,.tiff,.webp,.heic,.txt,.rtf,.doc,.docx">
            <textarea id="a-input" class="form-control mr-2" rows="2" placeholder="<?php echo xla('What would you like?'); ?>"></textarea>
            <button class="btn btn-primary" id="a-send"><?php echo xlt('Send'); ?></button>
        </form>
        <p class="small text-muted mt-1"><?php echo xlt('Nothing changes until you approve it. Each request is billed to the practice\'s Grapheus account.'); ?></p>
    </div>
</div>
<script src="<?php echo attr($base); ?>/assets/grapheus-assistant.js?v=3"></script>
</body>
</html>
