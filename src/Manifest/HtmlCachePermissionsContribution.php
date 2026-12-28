<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Manifest;

use Capell\Core\Contracts\Extensions\DeclaresPermissions;
use Capell\Core\Contracts\Extensions\ExtensionContribution;
use Capell\Core\Contracts\Extensions\RegistersExtensionPermission;
use Capell\Core\Data\Permissions\PermissionData;
use Capell\Core\Data\Permissions\PermissionSetData;
use Capell\Core\Enums\Install\InstallMode;
use Capell\HtmlCache\Actions\GrantHtmlCacheDefaultRolePermissionsAction;
use Capell\HtmlCache\Enums\HtmlCachePermission;
use Illuminate\Support\Str;

/**
 * What Capell's roles may do with stored pages inside an application's own panel, where no role record can hold it.
 * Capell's own admin keeps the rights the package's migration gave, so nothing is declared there.
 */
final class HtmlCachePermissionsContribution implements DeclaresPermissions, ExtensionContribution, RegistersExtensionPermission
{
    public static function compatibleCapellApiVersion(): string
    {
        return '^1.0';
    }

    public function permissions(): PermissionSetData
    {
        return new PermissionSetData(InstallMode::isEmbedded() ? array_map(
            static fn (HtmlCachePermission $permission): PermissionData => new PermissionData(
                key: $permission->value,
                label: Str::headline($permission->name),
                defaultRoles: GrantHtmlCacheDefaultRolePermissionsAction::DEFAULT_ROLE_KEYS,
            ),
            GrantHtmlCacheDefaultRolePermissionsAction::PERMISSIONS,
        ) : []);
    }
}
