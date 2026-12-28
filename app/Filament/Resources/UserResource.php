<?php

namespace App\Filament\Resources;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\UserResource\Pages;
use App\Models\User;
use App\Rules\BangladeshPhoneRule;
use App\Rules\StrongPasswordRule;
use App\Services\ActivityLogger;
use App\Services\SessionRevocationService;
use App\Support\BangladeshPhone;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static ?string $navigationIcon = 'heroicon-o-users';

    protected static ?string $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 10;

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Basic info')
                    ->columns(['default' => 1, 'md' => 2])
                    ->schema([
                        Forms\Components\TextInput::make('name')
                            ->label('Full Name')
                            ->required()
                            ->maxLength(255),
                        Forms\Components\TextInput::make('phone')
                            ->label('Phone (01XXXXXXXXX)')
                            ->tel()
                            ->extraInputAttributes(['inputmode' => 'tel'])
                            ->required()
                            ->maxLength(30)
                            ->dehydrateStateUsing(fn ($state): ?string => BangladeshPhone::dehydrate(is_scalar($state) ? (string) $state : null))
                            ->unique(ignoreRecord: true)
                            ->validationMessages([
                                'unique' => 'This phone number is already registered to another staff account.',
                            ])
                            ->rules([new BangladeshPhoneRule]),
                        Forms\Components\TextInput::make('email')
                            ->email()
                            ->required()
                            ->maxLength(255)
                            ->unique(ignoreRecord: true)
                            ->validationMessages([
                                'unique' => 'This email address is already registered to another staff account.',
                                'email' => 'Please enter a valid email address.',
                            ]),
                        Forms\Components\TextInput::make('designation')
                            ->label('Designation (Optional)')
                            ->maxLength(255),
                        Forms\Components\FileUpload::make('avatar_url')
                            ->label('Profile Photo')
                            ->image()
                            ->avatar()
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/gif'])
                            ->disk('public')
                            ->directory('avatars')
                            ->maxSize(15360)
                            ->imageResizeMode('cover')
                            ->imageResizeTargetWidth('600')
                            ->columnSpanFull(),
                    ]),

                Forms\Components\Section::make('Role & access')
                    ->columns(['default' => 1, 'md' => 2])
                    ->schema([
                        Forms\Components\Select::make('role')
                            ->label('Role')
                            ->options(collect(UserRole::cases())->mapWithKeys(fn (UserRole $r) => [$r->value => $r->label()]))
                            ->required()
                            ->disabled(fn (?User $record): bool => $record !== null && $record->id === auth()->id())
                            ->dehydrated(fn (?User $record): bool => $record === null || $record->id !== auth()->id())
                            ->helperText(function (Get $get): string {
                                $raw = $get('role');
                                $role = $raw instanceof UserRole ? $raw : UserRole::tryFrom((string) $raw);

                                return $role ? $role->description() : 'Select a role to view its permissions.';
                            })
                            ->live(),
                        Forms\Components\Select::make('status')
                            ->label('Account Status')
                            ->options(collect(UserStatus::cases())->mapWithKeys(fn (UserStatus $s) => [$s->value => $s->label()]))
                            ->default(UserStatus::Active->value)
                            ->disabled(fn (?User $record): bool => $record !== null && $record->id === auth()->id())
                            ->dehydrated(fn (?User $record): bool => $record === null || $record->id !== auth()->id())
                            ->helperText(fn (?User $record): ?string => $record !== null && $record->id === auth()->id()
                                ? 'You cannot deactivate your own account.'
                                : 'Deactivating immediately signs the user out of all devices.')
                            ->required(),
                    ]),

                Forms\Components\Section::make('Security')
                    ->id('security')
                    ->columns(['default' => 1, 'md' => 2])
                    ->schema([
                        Forms\Components\View::make('filament.components.user-password-generator')
                            ->visible(fn (string $operation): bool => $operation === 'create')
                            ->columnSpanFull(),

                        Forms\Components\TextInput::make('password')
                            ->label('Password')
                            ->password()
                            ->revealable()
                            ->autocomplete('new-password')
                            ->required(fn (string $operation): bool => $operation === 'create')
                            ->dehydrated(fn (?string $state): bool => filled($state))
                            ->rule(function (Get $get) {
                                $rawRole = $get('role');
                                $role = $rawRole instanceof UserRole
                                    ? $rawRole
                                    : UserRole::tryFrom((string) $rawRole) ?? UserRole::SalesManager;

                                return StrongPasswordRule::forIdentity(
                                    email: is_string($get('email')) ? $get('email') : null,
                                    name: is_string($get('name')) ? $get('name') : null,
                                    phone: is_string($get('phone')) ? $get('phone') : null,
                                    role: $role,
                                );
                            })
                            ->helperText(fn (string $operation): string => $operation === 'edit'
                                ? 'Leave blank to keep the current password. At least 8 characters.'
                                : 'At least 8 characters.')
                            ->extraAlpineAttributes([
                                'x-on:erp-reset-password-fields.window' => 'if (typeof isPasswordRevealed !== "undefined") isPasswordRevealed = false; $el.type = "password"; $el.value = "";',
                            ]),
                        Forms\Components\TextInput::make('password_confirmation')
                            ->label('Confirm Password')
                            ->password()
                            ->revealable()
                            ->autocomplete('new-password')
                            ->requiredWith('password')
                            ->same('password')
                            ->validationMessages([
                                'same' => 'The password confirmation does not match.',
                            ])
                            ->dehydrated(false)
                            ->extraAlpineAttributes([
                                'x-on:erp-reset-password-fields.window' => 'if (typeof isPasswordRevealed !== "undefined") isPasswordRevealed = false; $el.type = "password"; $el.value = "";',
                            ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\Layout\Split::make([
                    Tables\Columns\Layout\Stack::make([
                        Tables\Columns\TextColumn::make('name')->weight('bold')->searchable()->sortable(),
                        Tables\Columns\TextColumn::make('email')->size('xs')->color('gray')->searchable(),
                        Tables\Columns\TextColumn::make('phone')->size('xs')->color('gray')->searchable(),
                    ])->space(1),
                    Tables\Columns\Layout\Stack::make([
                        Tables\Columns\TextColumn::make('role')
                            ->badge()
                            ->formatStateUsing(fn (UserRole $state): string => $state->label()),
                        Tables\Columns\TextColumn::make('status')
                            ->badge()
                            ->color(fn (UserStatus $state): string => $state === UserStatus::Active ? 'success' : 'danger')
                            ->formatStateUsing(fn (UserStatus $state): string => $state->label()),
                    ])->space(1),
                    Tables\Columns\TextColumn::make('last_login_at')
                        ->label('Last Login (Dhaka)')
                        ->timezone(config('erp.display_timezone', 'Asia/Dhaka'))
                        ->dateTime('d M Y, h:i A')
                        ->size('xs')
                        ->color('gray')
                        ->placeholder('Never')
                        ->visibleFrom('md'),
                ])->from('md'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('role')
                    ->options(collect(UserRole::cases())->mapWithKeys(fn (UserRole $r) => [$r->value => $r->label()])),
                Tables\Filters\SelectFilter::make('status')
                    ->options(collect(UserStatus::cases())->mapWithKeys(fn (UserStatus $s) => [$s->value => $s->label()])),
            ])
            ->actions([
                Tables\Actions\EditAction::make()->button()->size('sm'),
                Tables\Actions\ActionGroup::make([
                    Tables\Actions\Action::make('toggle_status')
                        ->label(fn (User $record): string => $record->isActive() ? 'Deactivate' : 'Activate')
                        ->color(fn (User $record): string => $record->isActive() ? 'danger' : 'success')
                        ->icon(fn (User $record): string => $record->isActive() ? 'heroicon-o-no-symbol' : 'heroicon-o-check-circle')
                        ->requiresConfirmation()
                        ->visible(fn (User $record): bool => auth()->id() !== $record->id)
                        ->action(function (User $record): void {
                            $newStatus = $record->isActive() ? UserStatus::Inactive : UserStatus::Active;
                            $record->update(['status' => $newStatus]);

                            if ($newStatus === UserStatus::Inactive) {
                                app(SessionRevocationService::class)->revokeAllForUser($record);
                            }

                            app(ActivityLogger::class)->log(
                                'USER_STATUS_CHANGED',
                                "Changed status of [{$record->email}] to {$newStatus->value}.",
                                auth()->user(),
                                'user',
                                $record->id
                            );
                        }),
                ]),
            ])
            ->bulkActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListUsers::route('/'),
            'create' => Pages\CreateUser::route('/create'),
            'edit' => Pages\EditUser::route('/{record}/edit'),
        ];
    }
}
