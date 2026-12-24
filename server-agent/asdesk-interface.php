<?php

namespace Aurora\Modules\AsdeskInterface;

class Module extends \Aurora\System\Module\AbstractModule
{
    public function init(): void
    {
        $this->subscribeEvent('System::RunEntry::after', [$this, 'decorateEntry']);
        $this->denyMethodsCallByWebApi(['decorateEntry']);
    }

    public function decorateEntry(array &$arguments, mixed &$result): void
    {
        if (! in_array($arguments['EntryName'] ?? '', ['', 'default', 'error'], true)
            || ! is_string($result)
            || stripos($result, '<html') === false
            || stripos($result, '</head>') === false
            || str_contains($result, 'id="asdig-webmail-ui"')) {
            return;
        }

        $stylesheet = __DIR__.'/asdig-interface.css';
        if (! is_file($stylesheet)) {
            return;
        }

        $revision = substr(hash_file('sha256', $stylesheet), 0, 12);
        $link = '<link id="asdig-webmail-ui" rel="stylesheet" href="./modules/AsdeskInterface/asdig-interface.css?v='.$revision.'">';
        $result = preg_replace('~</head>~i', $link."\n</head>", $result, 1);
    }
}
