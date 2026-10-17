<?php

namespace App\Filament\Pages;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Models\Admin;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Size;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class AccessManagementPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.access-management-page';

    protected static ?string $slug = 'permissions';

    protected static ?int $navigationSort = 10;

    /**
     * The one role that carries every permission. Protected from reassignment
     * and from editing by anyone who is not the real Super Admin.
     */
    private const SUPER_ADMIN_ROLE = 'super_admin';

    public ?int $editingRoleId = null;

    public ?int $editingAdminId = null;

    public static function getNavigationLabel(): string
    {
        return __('admin.access_management.navigation_label');
    }

    public static function getNavigationIcon(): string|\BackedEnum|null
    {
        return 'heroicon-o-shield-check';
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.cms.navigation_group_settings');
    }

    public function getTitle(): string|Htmlable
    {
        return __('admin.access_management.title');
    }

    /**
     * The page carries two independent sections — roles and admins — so it
     * opens for an admin who can read either one. Each section, and every
     * mutation inside it, is then gated on its own permission; reaching the
     * page is never on its own permission to change anything.
     */
    public static function canAccess(): bool
    {
        if (! auth('admin')->check()) {
            return false;
        }

        return static::adminCan('roles.view') || static::adminCan('admins.view');
    }

    private static function adminCan(string $permission): bool
    {
        return (bool) auth('admin')->user()?->holdsPermission($permission);
    }

    public function canViewRoles(): bool
    {
        return static::adminCan('roles.view');
    }

    public function canCreateRoles(): bool
    {
        return static::adminCan('roles.create');
    }

    public function canUpdateRoles(): bool
    {
        return static::adminCan('roles.update');
    }

    public function canDeleteRoles(): bool
    {
        return static::adminCan('roles.delete');
    }

    public function canViewAdmins(): bool
    {
        return static::adminCan('admins.view');
    }

    public function canCreateAdmins(): bool
    {
        return static::adminCan('admins.create');
    }

    public function canUpdateAdmins(): bool
    {
        return static::adminCan('admins.update');
    }

    public function canDeleteAdmins(): bool
    {
        return static::adminCan('admins.delete');
    }

    /**
     * The project's Super Admin rule, unchanged: the real Super Admin is the
     * one identified by AdminType::SuperAdmin on the admins table. The
     * `super_admin` ROLE is what actually carries the permissions. Keeping the
     * two separate is deliberate — this method answers "is the actor the
     * protected root account", which is what guards the role and the records,
     * never "does the actor hold a permission".
     */
    private function actorIsSuperAdmin(): bool
    {
        return auth('admin')->user()?->type === AdminType::SuperAdmin;
    }

    /**
     * Denies a mutation that the UI already hides. Both layers are needed: the
     * visible()/hidden() callbacks keep unusable buttons off the screen, and
     * this keeps a hand-crafted Livewire call from reaching the write.
     */
    private function denyUnauthorized(): void
    {
        Notification::make()
            ->title(__('admin.access_management.unauthorized'))
            ->danger()
            ->send();
    }

    public function getRoles(): Collection
    {
        if (! $this->canViewRoles()) {
            return Role::query()->whereRaw('1 = 0')->get();
        }

        return Role::where('guard_name', 'admin')
            ->with('permissions')
            ->get();
    }

    public function getRoleDisplayName(Role $role): string
    {
        $locale = app()->getLocale();

        if ($locale === 'ar' && filled($role->display_name_ar)) {
            return $role->display_name_ar;
        }

        if ($locale === 'en' && filled($role->display_name_en)) {
            return $role->display_name_en;
        }

        return $role->name;
    }

    public function getLocalizedRoleName(string $roleName): string
    {
        $locale = app()->getLocale();
        $role = Role::where('guard_name', 'admin')->where('name', $roleName)->first();

        if (! $role) {
            return $roleName;
        }

        if ($locale === 'ar' && filled($role->display_name_ar)) {
            return $role->display_name_ar;
        }

        if ($locale === 'en' && filled($role->display_name_en)) {
            return $role->display_name_en;
        }

        return $role->name;
    }

    public function getPermissionLabel(Permission $permission): string
    {
        $locale = app()->getLocale();

        if ($locale === 'ar' && filled($permission->display_name_ar)) {
            return $permission->display_name_ar;
        }

        if ($locale === 'en' && filled($permission->display_name_en)) {
            return $permission->display_name_en;
        }

        return $permission->name;
    }

    private function getPermissionsOptions(): array
    {
        return Permission::where('guard_name', 'admin')
            ->get()
            ->mapWithKeys(fn (Permission $p) => [$p->name => $this->getPermissionLabel($p)])
            ->toArray();
    }

    /**
     * The assignable roles. `super_admin` is withheld from everyone except the
     * real Super Admin — it holds every permission, so offering it in the
     * dropdown would let any admin who can edit admin records grant themselves
     * (or anyone else) full access. assertRoleIsAssignable() enforces the same
     * rule on the write side.
     */
    private function getRolesOptions(): array
    {
        return Role::where('guard_name', 'admin')
            ->get()
            ->reject(fn (Role $r): bool => $r->name === self::SUPER_ADMIN_ROLE && ! $this->actorIsSuperAdmin())
            ->mapWithKeys(fn (Role $r) => [$r->name => $this->getRoleDisplayName($r)])
            ->toArray();
    }

    /**
     * Server-side counterpart to getRolesOptions(): a crafted Livewire payload
     * naming `super_admin` is refused unless the actor is the real Super Admin.
     */
    private function assertRoleIsAssignable(?string $roleName): bool
    {
        if ($roleName === self::SUPER_ADMIN_ROLE && ! $this->actorIsSuperAdmin()) {
            $this->denyUnauthorized();

            return false;
        }

        return true;
    }

    /**
     * Whether the actor may manage this role at all. The `super_admin` role is
     * reserved for the real Super Admin: editing its permission set is a way to
     * change what every Super Admin can do, so roles.update alone is not enough.
     */
    private function roleIsManageable(?int $roleId): bool
    {
        if ($roleId === null) {
            return false;
        }

        $role = Role::find($roleId);

        if (! $role) {
            return false;
        }

        return $role->name !== self::SUPER_ADMIN_ROLE || $this->actorIsSuperAdmin();
    }

    /**
     * A Super Admin record may only be touched by another Super Admin. Without
     * this, an admin holding admins.update could reset the root account's
     * password or suspend it — the per-field locks in the edit form guard the
     * email/type/role, not the credentials.
     */
    private function assertTargetIsManageable(Admin $record): bool
    {
        if ($record->type === AdminType::SuperAdmin && ! $this->actorIsSuperAdmin()) {
            $this->denyUnauthorized();

            return false;
        }

        return true;
    }

    /**
     * Only the real Super Admin is offered the Super Admin type — see
     * getRolesOptions() for the same rule on roles. The create/edit handlers
     * refuse the value server-side regardless of what the payload claims.
     */
    private function getAdminTypeOptions(): array
    {
        $options = [
            AdminType::Admin->value => __('admin.access_management.type_admin'),
        ];

        if ($this->actorIsSuperAdmin()) {
            $options[AdminType::SuperAdmin->value] = __('admin.access_management.type_super_admin');
        }

        return $options;
    }

    public static function getAdminTablePageOptions(): array
    {
        return [5, 10, 25, 50];
    }

    private function getAdminStatusOptions(): array
    {
        return [
            AccountStatus::Active->value => __('admin.access_management.status_active'),
            AccountStatus::Suspended->value => __('admin.access_management.status_suspended'),
            AccountStatus::Pending->value => __('admin.access_management.status_pending'),
            AccountStatus::Inactive->value => __('admin.access_management.status_inactive'),
            AccountStatus::Blocked->value => __('admin.access_management.status_blocked'),
        ];
    }

    private function generateUniqueName(string $displayNameEn): string
    {
        $base = Str::snake(preg_replace('/[^a-zA-Z0-9\s]/', '', $displayNameEn));
        $name = $base;
        $counter = 2;

        while (Role::where('name', $name)->where('guard_name', 'admin')->exists()) {
            $name = $base.'_'.$counter++;
        }

        return $name;
    }

    // ─── Role actions ────────────────────────────────────────────────────────────

    public function createRoleAction(): Action
    {
        return Action::make('createRole')
            ->label(__('admin.access_management.create_role'))
            ->visible(fn (): bool => $this->canCreateRoles())
            ->modalHeading(__('admin.access_management.create_role_heading'))
            ->modalSubmitActionLabel(__('admin.access_management.save'))
            ->schema([
                Grid::make(2)
                    ->schema([
                        TextInput::make('display_name_ar')
                            ->label(__('admin.access_management.arabic_role_name'))
                            ->required(),
                        TextInput::make('display_name_en')
                            ->label(__('admin.access_management.english_role_name'))
                            ->required(),
                    ]),
                CheckboxList::make('permissions')
                    ->label(__('admin.access_management.permissions'))
                    ->options(fn () => $this->getPermissionsOptions())
                    ->columns(2),
            ])
            ->action(function (array $data): void {
                if (! $this->canCreateRoles()) {
                    $this->denyUnauthorized();

                    return;
                }

                $name = $this->generateUniqueName($data['display_name_en']);

                $role = Role::create([
                    'name' => $name,
                    'guard_name' => 'admin',
                    'display_name_ar' => $data['display_name_ar'],
                    'display_name_en' => $data['display_name_en'],
                ]);

                $permissions = Permission::where('guard_name', 'admin')
                    ->whereIn('name', $data['permissions'] ?? [])
                    ->get();

                $role->syncPermissions($permissions);

                app(PermissionRegistrar::class)->forgetCachedPermissions();

                Notification::make()
                    ->title(__('admin.access_management.role_created'))
                    ->success()
                    ->send();
            });
    }

    public function editRoleAction(): Action
    {
        return Action::make('editRole')
            ->label(__('admin.access_management.edit_role'))
            ->visible(fn (array $arguments): bool => $this->canUpdateRoles()
                && $this->roleIsManageable($arguments['roleId'] ?? null))
            ->color('warning')
            ->button()
            ->outlined()
            ->size(Size::Small)
            ->extraAttributes(['class' => 'fi-btn-admin-filled-hover'])
            ->modalHeading(__('admin.access_management.edit_role_heading'))
            ->modalSubmitActionLabel(__('admin.access_management.save'))
            ->mountUsing(function (Schema $form, array $arguments): void {
                $this->editingRoleId = $arguments['roleId'];
                $role = Role::with('permissions')->find($arguments['roleId']);
                $form->fill([
                    'display_name_ar' => $role->display_name_ar,
                    'display_name_en' => $role->display_name_en,
                    'permissions' => $role->permissions->pluck('name')->toArray(),
                ]);
            })
            ->schema([
                Grid::make(2)
                    ->schema([
                        TextInput::make('display_name_ar')
                            ->label(__('admin.access_management.arabic_role_name'))
                            ->required(),
                        TextInput::make('display_name_en')
                            ->label(__('admin.access_management.english_role_name'))
                            ->required(),
                    ]),
                CheckboxList::make('permissions')
                    ->label(__('admin.access_management.permissions'))
                    ->options(fn () => $this->getPermissionsOptions())
                    ->columns(2),
            ])
            ->action(function (array $data, array $arguments): void {
                if (! $this->canUpdateRoles() || ! $this->roleIsManageable($arguments['roleId'] ?? null)) {
                    $this->denyUnauthorized();

                    return;
                }

                $role = Role::find($arguments['roleId']);

                if (! $role) {
                    return;
                }

                $role->display_name_ar = $data['display_name_ar'];
                $role->display_name_en = $data['display_name_en'];
                $role->save();

                $permissions = Permission::where('guard_name', 'admin')
                    ->whereIn('name', $data['permissions'] ?? [])
                    ->get();

                $role->syncPermissions($permissions);

                app(PermissionRegistrar::class)->forgetCachedPermissions();

                Notification::make()
                    ->title(__('admin.access_management.role_updated'))
                    ->success()
                    ->send();
            });
    }

    public function deleteRoleAction(): Action
    {
        return Action::make('deleteRole')
            ->label(__('admin.access_management.delete_role'))
            ->visible(fn (array $arguments): bool => $this->canDeleteRoles()
                && $this->roleIsManageable($arguments['roleId'] ?? null))
            ->color('danger')
            ->button()
            ->outlined()
            ->size(Size::Small)
            ->extraAttributes(['class' => 'fi-btn-admin-filled-hover'])
            ->requiresConfirmation()
            ->modalHeading(__('admin.access_management.delete_role_heading'))
            ->modalDescription(__('admin.access_management.delete_role_description'))
            ->modalSubmitActionLabel(__('admin.access_management.delete_role_confirm'))
            ->action(function (array $arguments): void {
                if (! $this->canDeleteRoles() || ! $this->roleIsManageable($arguments['roleId'] ?? null)) {
                    $this->denyUnauthorized();

                    return;
                }

                $role = Role::find($arguments['roleId']);

                if (! $role) {
                    return;
                }

                if ($role->name === self::SUPER_ADMIN_ROLE) {
                    Notification::make()
                        ->title(__('admin.access_management.cannot_delete_super_admin'))
                        ->body(__('admin.access_management.cannot_delete_super_admin_body'))
                        ->danger()
                        ->send();

                    return;
                }

                $hasAdmins = Admin::whereHas(
                    'roles',
                    fn ($q) => $q->where('id', $role->id)
                )->exists();

                if ($hasAdmins) {
                    Notification::make()
                        ->title(__('admin.access_management.cannot_delete_role_with_admins'))
                        ->body(__('admin.access_management.cannot_delete_role_with_admins_body'))
                        ->danger()
                        ->send();

                    return;
                }

                $role->delete();

                app(PermissionRegistrar::class)->forgetCachedPermissions();

                Notification::make()
                    ->title(__('admin.access_management.role_deleted'))
                    ->success()
                    ->send();
            });
    }

    // ─── Admin actions ───────────────────────────────────────────────────────────

    public function createAdminAction(): Action
    {
        return Action::make('createAdmin')
            ->label(__('admin.access_management.create_admin'))
            ->visible(fn (): bool => $this->canCreateAdmins())
            ->modalHeading(__('admin.access_management.create_admin_heading'))
            ->modalSubmitActionLabel(__('admin.access_management.save'))
            ->schema([
                Grid::make(2)
                    ->schema([
                        TextInput::make('name')
                            ->label(__('admin.access_management.field_name'))
                            ->required(),
                        TextInput::make('email')
                            ->label(__('admin.access_management.field_email'))
                            ->email()
                            ->required()
                            ->unique(table: Admin::class, column: 'email'),
                    ]),
                Grid::make(2)
                    ->schema([
                        TextInput::make('password')
                            ->label(__('admin.access_management.field_password'))
                            ->password()
                            ->required()
                            ->minLength(8),
                        TextInput::make('password_confirmation')
                            ->label(__('admin.access_management.field_password_confirmation'))
                            ->password()
                            ->required()
                            ->same('password'),
                    ]),
                Grid::make(2)
                    ->schema([
                        Select::make('type')
                            ->label(__('admin.access_management.field_type'))
                            ->options(fn () => $this->getAdminTypeOptions())
                            ->default(AdminType::Admin->value)
                            ->required(),
                        Select::make('status')
                            ->label(__('admin.access_management.field_status'))
                            ->options(fn () => $this->getAdminStatusOptions())
                            ->default(AccountStatus::Active->value)
                            ->required(),
                    ]),
                Select::make('role')
                    ->label(__('admin.access_management.field_role'))
                    ->options(fn () => $this->getRolesOptions())
                    ->required(),
            ])
            ->action(function (array $data): void {
                if (! $this->canCreateAdmins()) {
                    $this->denyUnauthorized();

                    return;
                }

                if (! $this->assertRoleIsAssignable($data['role'] ?? null)) {
                    return;
                }

                // Creating an account of type SuperAdmin would mint a second
                // protected root record, so that too is the real Super Admin's
                // call alone.
                if ($data['type'] === AdminType::SuperAdmin->value && ! $this->actorIsSuperAdmin()) {
                    $this->denyUnauthorized();

                    return;
                }

                $admin = Admin::create([
                    'name' => $data['name'],
                    'email' => $data['email'],
                    'password' => $data['password'],
                    'type' => $data['type'],
                    'status' => $data['status'],
                ]);

                $admin->syncRoles([$data['role']]);

                app(PermissionRegistrar::class)->forgetCachedPermissions();

                Notification::make()
                    ->title(__('admin.access_management.admin_created'))
                    ->success()
                    ->send();
            });
    }

    // ─── Table ───────────────────────────────────────────────────────────────────

    public function table(Table $table): Table
    {
        return $table
            // The page also opens for a roles.view-only admin, who has no
            // business reading the employee list — so the query itself returns
            // nothing rather than relying on the view to omit the table.
            ->query(fn (): Builder => $this->canViewAdmins()
                ? Admin::query()->with('roles')->latest()
                : Admin::query()->whereRaw('1 = 0'))
            ->paginationPageOptions(static::getAdminTablePageOptions())
            ->columns([
                TextColumn::make('name')
                    ->label(__('admin.access_management.column_name'))
                    ->searchable()
                    ->sortable(),

                TextColumn::make('email')
                    ->label(__('admin.access_management.column_email'))
                    ->searchable()
                    ->sortable(),

                TextColumn::make('role')
                    ->label(__('admin.access_management.column_role'))
                    ->state(fn (Admin $record): ?string => $record->roles->first()?->name)
                    ->formatStateUsing(fn (?string $state): string => $state
                        ? $this->getLocalizedRoleName($state)
                        : '—'
                    )
                    ->badge()
                    ->color('primary'),

                TextColumn::make('status')
                    ->label(__('admin.access_management.column_status'))
                    ->badge()
                    ->formatStateUsing(fn (AccountStatus $state): string => match ($state) {
                        AccountStatus::Active => __('admin.access_management.status_active'),
                        AccountStatus::Suspended => __('admin.access_management.status_suspended'),
                        AccountStatus::Blocked => __('admin.access_management.status_blocked'),
                        AccountStatus::Pending => __('admin.access_management.status_pending'),
                        AccountStatus::Inactive => __('admin.access_management.status_inactive'),
                    })
                    ->color(fn (AccountStatus $state): string => match ($state) {
                        AccountStatus::Active => 'success',
                        AccountStatus::Suspended, AccountStatus::Blocked => 'danger',
                        AccountStatus::Pending, AccountStatus::Inactive => 'gray',
                    }),
            ])
            ->recordActions([
                Action::make('editAdmin')
                    ->label(__('admin.access_management.edit_admin'))
                    ->visible(fn (Admin $record): bool => $this->canUpdateAdmins()
                        && ($record->type !== AdminType::SuperAdmin || $this->actorIsSuperAdmin()))
                    ->icon('heroicon-o-pencil')
                    ->color('warning')
                    ->button()
                    ->outlined()
                    ->size(Size::Small)
                    ->extraAttributes(['class' => 'fi-btn-admin-filled-hover'])
                    ->modalHeading(__('admin.access_management.edit_admin_heading'))
                    ->modalSubmitActionLabel(__('admin.access_management.save'))
                    ->fillForm(function (Admin $record): array {
                        $this->editingAdminId = $record->id;

                        return [
                            'name' => $record->name,
                            'email' => $record->email,
                            'type' => $record->type->value,
                            'status' => $record->status->value,
                            'role' => $record->roles->first()?->name,
                            '_is_root_admin' => $record->type === AdminType::SuperAdmin,
                        ];
                    })
                    ->schema([
                        Hidden::make('_admin_id'),
                        Hidden::make('_is_root_admin'),
                        Grid::make(2)
                            ->schema([
                                TextInput::make('name')
                                    ->label(__('admin.access_management.field_name'))
                                    ->required(),
                                TextInput::make('email')
                                    ->label(__('admin.access_management.field_email'))
                                    ->email()
                                    ->required()
                                    ->unique(
                                        table: Admin::class,
                                        column: 'email',
                                        ignorable: fn () => Admin::find($this->editingAdminId)
                                    )
                                    ->disabled(fn (Get $get): bool => (bool) $get('_is_root_admin'))
                                    ->dehydrated(true),
                            ]),
                        Grid::make(2)
                            ->schema([
                                TextInput::make('password')
                                    ->label(__('admin.access_management.field_password'))
                                    ->password()
                                    ->minLength(8)
                                    ->nullable()
                                    ->dehydrated(fn (?string $state): bool => filled($state)),
                                TextInput::make('password_confirmation')
                                    ->label(__('admin.access_management.field_password_confirmation'))
                                    ->password()
                                    ->nullable()
                                    ->requiredWith('password')
                                    ->same('password')
                                    ->dehydrated(false),
                            ]),
                        Grid::make(2)
                            ->schema([
                                Select::make('type')
                                    ->label(__('admin.access_management.field_type'))
                                    ->options(fn () => $this->getAdminTypeOptions())
                                    ->required()
                                    ->disabled(fn (Get $get): bool => (bool) $get('_is_root_admin'))
                                    ->dehydrated(true),
                                Select::make('status')
                                    ->label(__('admin.access_management.field_status'))
                                    ->options(fn () => $this->getAdminStatusOptions())
                                    ->required(),
                            ]),
                        Select::make('role')
                            ->label(__('admin.access_management.field_role'))
                            ->options(fn () => $this->getRolesOptions())
                            ->required()
                            ->disabled(fn (Get $get): bool => (bool) $get('_is_root_admin'))
                            ->dehydrated(true),
                    ])
                    ->action(function (array $data, Admin $record): void {
                        if (! $this->canUpdateAdmins()) {
                            $this->denyUnauthorized();

                            return;
                        }

                        if (! $this->assertTargetIsManageable($record)) {
                            return;
                        }

                        if (! $this->assertRoleIsAssignable($data['role'] ?? null)) {
                            return;
                        }

                        if (($data['type'] ?? null) === AdminType::SuperAdmin->value && ! $this->actorIsSuperAdmin()) {
                            $this->denyUnauthorized();

                            return;
                        }

                        // Capture identity from DB before any mutation.
                        $isRootAdmin = $record->type === AdminType::SuperAdmin;

                        $updateData = [
                            'name' => $data['name'],
                            'email' => $isRootAdmin ? $record->email : $data['email'],
                            'type' => $isRootAdmin ? AdminType::SuperAdmin->value : $data['type'],
                            'status' => $data['status'],
                        ];

                        if (filled($data['password'] ?? null)) {
                            $updateData['password'] = $data['password'];
                        }

                        $record->update($updateData);

                        $roleToSync = $isRootAdmin ? 'super_admin' : ($data['role'] ?? null);

                        if (filled($roleToSync)) {
                            $record->syncRoles([$roleToSync]);
                        }

                        app(PermissionRegistrar::class)->forgetCachedPermissions();

                        Notification::make()
                            ->title(__('admin.access_management.admin_updated'))
                            ->success()
                            ->send();
                    }),

                Action::make('toggleStatus')
                    ->label(fn (Admin $record): string => $record->status === AccountStatus::Active
                        ? __('admin.access_management.suspend_admin')
                        : __('admin.access_management.activate_admin'))
                    ->icon(fn (Admin $record): string => $record->status === AccountStatus::Active
                        ? 'heroicon-o-no-symbol'
                        : 'heroicon-o-check-circle')
                    ->color(fn (Admin $record): string => $record->status === AccountStatus::Active
                        ? 'danger'
                        : 'success')
                    ->requiresConfirmation()
                    ->modalHeading(fn (Admin $record): string => $record->status === AccountStatus::Active
                        ? __('admin.access_management.suspend_admin_heading')
                        : __('admin.access_management.activate_admin_heading'))
                    ->modalDescription(fn (Admin $record): string => $record->status === AccountStatus::Active
                        ? __('admin.access_management.suspend_admin_description')
                        : __('admin.access_management.activate_admin_description'))
                    ->modalSubmitActionLabel(fn (Admin $record): string => $record->status === AccountStatus::Active
                        ? __('admin.access_management.suspend_admin_confirm')
                        : __('admin.access_management.activate_admin_confirm'))
                    ->visible(fn (Admin $record): bool => $this->canUpdateAdmins()
                        && ($record->type !== AdminType::SuperAdmin || $this->actorIsSuperAdmin()))
                    ->hidden(fn (Admin $record): bool => $record->id === auth('admin')->id())
                    ->action(function (Admin $record): void {
                        if (! $this->canUpdateAdmins()) {
                            $this->denyUnauthorized();

                            return;
                        }

                        if (! $this->assertTargetIsManageable($record)) {
                            return;
                        }

                        if ($record->id === auth('admin')->id()) {
                            Notification::make()
                                ->title(__('admin.access_management.cannot_self_suspend'))
                                ->danger()
                                ->send();

                            return;
                        }

                        $newStatus = $record->status === AccountStatus::Active
                            ? AccountStatus::Suspended
                            : AccountStatus::Active;

                        $record->update(['status' => $newStatus]);

                        $notificationKey = $newStatus === AccountStatus::Active
                            ? 'admin_activated'
                            : 'admin_suspended';

                        Notification::make()
                            ->title(__("admin.access_management.{$notificationKey}"))
                            ->success()
                            ->send();
                    }),

                Action::make('deleteAdmin')
                    ->label(__('admin.access_management.delete_admin'))
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(__('admin.access_management.delete_admin_heading'))
                    ->modalDescription(__('admin.access_management.delete_admin_description'))
                    ->modalSubmitActionLabel(__('admin.access_management.delete_admin_confirm'))
                    ->visible(fn (): bool => $this->canDeleteAdmins())
                    ->hidden(fn (Admin $record): bool => $record->id === auth('admin')->id()
                        || $record->type === AdminType::SuperAdmin)
                    ->action(function (Admin $record): void {
                        if (! $this->canDeleteAdmins()) {
                            $this->denyUnauthorized();

                            return;
                        }

                        if ($record->id === auth('admin')->id()) {
                            Notification::make()
                                ->title(__('admin.access_management.cannot_self_delete'))
                                ->danger()
                                ->send();

                            return;
                        }

                        if ($record->type === AdminType::SuperAdmin) {
                            Notification::make()
                                ->title(__('admin.access_management.cannot_delete_protected_admin'))
                                ->danger()
                                ->send();

                            return;
                        }

                        $record->delete();

                        Notification::make()
                            ->title(__('admin.access_management.admin_deleted'))
                            ->success()
                            ->send();
                    }),
            ])
            ->striped()
            ->defaultSort('name');
    }
}
