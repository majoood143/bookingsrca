<?php

namespace App\Filament\Pages\Auth;

use App\Models\BookingSetting;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Schemas\Schema;
use MarcoGermani87\FilamentCaptcha\Forms\Components\CaptchaField;

class Login extends BaseLogin
{
    // Filament's login calls rateLimit(5); the admin can change the per-minute limit in General Settings.
    protected function rateLimit($maxAttempts, $decaySeconds = 60, $method = null, $component = null)
    {
        $maxAttempts = max(1, (int) BookingSetting::get('admin_login_max_attempts', $maxAttempts));

        return parent::rateLimit($maxAttempts, $decaySeconds, $method, $component);
    }

    public function form(Schema $schema): Schema
    {
        return parent::form($schema)->components(array_filter([
            $this->getEmailFormComponent(),
            $this->getPasswordFormComponent(),
            $this->getRememberFormComponent(),
            // Toggled in General Settings > Modules; on by default.
            filter_var(BookingSetting::get('admin_login_captcha_enabled', true), FILTER_VALIDATE_BOOL)
                ? CaptchaField::make('captcha')
                : null,
        ]));
    }
}
