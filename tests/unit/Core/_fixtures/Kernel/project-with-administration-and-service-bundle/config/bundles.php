<?php declare(strict_types=1);
use Shopware\Administration\Administration;
use Shopware\Core\Service\Service;
use Symfony\UX\TwigComponent\TwigComponentBundle;

return [
    TwigComponentBundle::class => ['all' => true],
    Administration::class => ['all' => true],
    Service::class => ['all' => true],
];
