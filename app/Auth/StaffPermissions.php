<?php

namespace App\Auth;

use App\Support\FeatureManifests;

/**
 * Every staff permission that may be stored, in Shield's naming scheme (`ViewAny:Staff`), with the
 * plain-language label and area people see on the roles screen. Raw names are never shown.
 *
 * The areas live in the feature manifests, one per feature. A test keeps the list equal to the
 * permissions Shield generates for the open resources, so a feature that opens a resource declares
 * its labels in its manifest first.
 */
final class StaffPermissions
{
    /**
     * Areas in display order, from the feature manifests (app/Features, key `permissions`). A feature
     * declares its own area there. The same permission may appear in two areas with a label for each.
     *
     * @return array<string, array{description: string, permissions: array<string, string>}>
     */
    public static function areas(): array
    {
        return app(FeatureManifests::class)->areas();
    }

    /**
     * Permissions used by actions that have no staff screen of their own, so Shield doesn't generate
     * them (manifest key `action_only`). A test keeps this list equal to what Shield leaves out.
     *
     * @return list<string>
     */
    public static function actionOnly(): array
    {
        return app(FeatureManifests::class)->actionOnly();
    }

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(array_merge(...array_column(self::areas(), 'permissions')));
    }

    public static function label(string $name): string
    {
        foreach (self::areas() as $area) {
            if (isset($area['permissions'][$name])) {
                return $area['permissions'][$name];
            }
        }

        return $name;
    }
}
