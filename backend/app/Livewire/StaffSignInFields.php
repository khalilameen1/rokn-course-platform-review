<?php

declare(strict_types=1);

namespace App\Livewire;

use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Livewire\Attributes\Locked;
use Livewire\Component;

final class StaffSignInFields extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    #[Locked]
    public bool $challenge = false;

    public array $data = [];

    public function mount(bool $challenge = false): void
    {
        $this->challenge = $challenge;
        $this->fields->fill($challenge ? [] : ['email' => old('email'), 'remember' => (bool) old('remember')]);
    }

    public function fields(Schema $schema): Schema
    {
        $input = function (string $name, string $label): TextInput {
            $invalid = session('errors')?->has($name);

            return TextInput::make($name)->id($name)->label($label)->required()
                ->extraInputAttributes([
                    'name' => $name,
                    'aria-invalid' => $invalid ? 'true' : null,
                    'aria-describedby' => $invalid ? $name.'-error' : null,
                ]);
        };

        return $schema->statePath('data')->components($this->challenge ? [
            $input('code', 'رمز التحقق')->maxLength(32)->autocomplete('one-time-code')
                ->autofocus()->extraInputAttributes(['dir' => 'ltr'], merge: true),
        ] : [
            $input('email', 'البريد الإلكتروني')->email()->autocomplete('email')->autofocus()
                ->extraInputAttributes(['value' => old('email')], merge: true),
            $input('password', 'كلمة المرور')->password()->autocomplete('current-password')
                ->suffix(view('auth.password-visibility')),
            Checkbox::make('remember')->id('remember')->label('تذكرني')
                ->extraInputAttributes(['name' => 'remember', 'checked' => (bool) old('remember')]),
        ]);
    }

    public function render(): string
    {
        return '<div>{{ $this->fields }}</div>';
    }
}
