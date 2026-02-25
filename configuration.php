<?php

/** @var \Icinga\Application\Modules\Module $this */

use Icinga\Application\Config;
use Icinga\Authentication\Auth;

$this->providePermission(
    'webview/view',
    'Allow access to proxied web views'
);

// Config tab shown under Configuration > Modules > webview
$this->provideConfigTab('views', [
    'label' => 'Web Views',
    'title' => 'Add, edit or remove proxied web views',
    'url'   => 'config/index',   // relative to the module — IW2 prepends "webview/"
]);

// Resolve the current user's group memberships for menu filtering
$userGroups = [];
try {
    $auth = Auth::getInstance();
    if ($auth->isAuthenticated()) {
        $userGroups = array_map('strtolower', (array) $auth->getUser()->getGroups());
    }
} catch (\Exception $e) {
    // Not in a web context (e.g. CLI) — leave $userGroups empty
}

try {
    $config = Config::module('webview');

    if (count($config) > 0) {
        $section = $this->menuSection('Web Views', [
            'icon'     => 'globe',
            'priority' => 60,
        ]);

        foreach ($config as $name => $cfg) {
            // Group restriction: skip views the current user cannot access
            $groups = trim((string) $cfg->get('groups', ''));
            if ($groups !== '') {
                $allowed = array_filter(array_map('trim', explode(',', strtolower($groups))));
                if (!empty($allowed) && empty(array_intersect($allowed, $userGroups))) {
                    continue;
                }
            }

            $section->add($cfg->get('label', $name), [
                'url'      => 'webview/proxy/index?view=' . rawurlencode($name),
                'priority' => (int) $cfg->get('priority', 100),
            ]);
        }
    }
} catch (\Exception $e) {
    // Config may not exist on a fresh install — that is fine
}
