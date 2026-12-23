<?php

declare(strict_types=1);

define('PLUGIN_SLATELEMETRY_VERSION', '0.2.0');

function plugin_init_slatelemetry(): void
{
    Plugin::registerClass(
        \GlpiPlugin\Slatelemetry\TicketTab::class,
        [
            'addtabon' => Ticket::class,
        ]
    );
}

function plugin_version_slatelemetry(): array
{
    return [
        'name'         => 'SLA Telemetry',
        'version'      => PLUGIN_SLATELEMETRY_VERSION,
        'author'       => 'Pedro Silva',
        'license'      => 'GPLv3+',
        'homepage'     => '',
        'requirements' => [
            'glpi' => [
                'min' => '11.0.0',
                'max' => '11.99.99',
            ],
            'php' => [
                'min' => '8.2.0',
            ],
        ],
    ];
}

function plugin_slatelemetry_check_prerequisites(): bool
{
    return true;
}

function plugin_slatelemetry_check_config(bool $verbose = false): bool
{
    return true;
}
