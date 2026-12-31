<?php declare(strict_types=1);
use Shopware\Administration\Administration;
use Symfony\UX\TwigComponent\TwigComponentBundle;

return [
    TwigComponentBundle::class => ['all' => true],
    Administration::class => ['all' => true],
];
