<?php

declare(strict_types=1);

namespace Core45\P24\Filament;

use Filament\Contracts\Plugin;
use Filament\Panel;

/**
 * Registers this package with a Filament panel.
 *
 * There is no P24-specific admin resource yet — the plugin exists so the
 * package follows the same self-registration shape as every other gateway
 * package, ready to grow a resource without a host edit.
 */
final class P24Plugin implements Plugin
{
    public static function make(): self
    {
        return new self;
    }

    public function getId(): string
    {
        return 'coreshop-p24';
    }

    public function register(Panel $panel): void
    {
        //
    }

    public function boot(Panel $panel): void
    {
        //
    }
}
