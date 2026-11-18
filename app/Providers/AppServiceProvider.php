<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\I18n\GrupizoTranslator;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Illuminate\Translation\Translator;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->extend('translator', static function (Translator $translator, Application $app): GrupizoTranslator {
            $custom = new GrupizoTranslator($translator->getLoader(), $translator->getLocale());
            $custom->setFallback($translator->getFallback());

            return $custom;
        });
    }

    public function boot(): void
    {
    }
}
