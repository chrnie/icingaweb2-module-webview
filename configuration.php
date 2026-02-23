<?php

/** @var \Icinga\Application\Modules\Module $this */

use Icinga\Application\Config;

$this->providePermission(
    'webview/view',
    'Allow access to proxied web views'
);

try {
    $config = Config::module('webview');

    if (count($config) > 0) {
        $section = $this->menuSection('Web Views', [
            'icon'     => 'globe',
            'priority' => 60,
        ]);

        foreach ($config as $name => $cfg) {
            $section->add($cfg->get('label', $name), [
                'url'      => 'webview/proxy/index?view=' . rawurlencode($name),
                'priority' => (int) $cfg->get('priority', 100),
            ]);
        }
    }
} catch (\Exception $e) {
    // Config may not exist on a fresh install — that is fine
}
