# GlobalPermissions

GlobalPermissions is an extension for MediaWiki that allows for global user groups managed on a single central wiki
through the standard Special:Userrights interface.

Shared user tables are required for this extension to work correctly.

## Configuration
<dl>
<dt><code>$wgGlobalPermissionsDatabases</code> (associative array, default: <code>[]</code>)</dt>
<dd>
	Configures user group sources. This array maps central wiki IDs to a list of groups that should be respected.

For example:

    $wgGlobalPermissionsDatabases = [
        'centralwiki' => [ 'staff' ],
    ];
</dd>

<dt><code>$wgGlobalPermissionsPinnedUsers</code> (associative array, default: <code>[]</code>)</dt>
<dd>
	This array maps user group names to user IDs, forcing those users to always implicitly receive this group.
</dd>

<dt><code>$wgGlobalPermissionsRestrictedGroups</code> (associative array, default: <code>[]</code>)</dt>
<dd>
	A list of user groups that should be disallowed from being granted locally regardless of <code>$wgAddGroups</code>
    or the <code>userrights</code> right.
</dd>
</dl>
