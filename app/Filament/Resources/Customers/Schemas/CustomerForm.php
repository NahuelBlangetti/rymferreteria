<?php

namespace App\Filament\Resources\Customers\Schemas;

use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class CustomerForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Cliente')->columns(2)->schema([
                TextInput::make('name')->label('Nombre')->required()->maxLength(255)->columnSpanFull(),
                TextInput::make('phone')->label('Teléfono')->tel()->required()->maxLength(255),
                TextInput::make('email')->label('Email')->email()->maxLength(255),
                Textarea::make('notes')->label('Notas')->rows(3)->columnSpanFull(),
            ]),
        ]);
    }
}
