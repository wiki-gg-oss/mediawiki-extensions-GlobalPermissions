<?php
namespace MediaWiki\Extension\GlobalPermissions\Hooks;

use MediaWiki\Extension\GlobalPermissions\GlobalPermissionsRegistry;
use MediaWiki\Pager\UsersPager;
use User;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\IReadableDatabase;

final class PermissionsHooks implements
    \MediaWiki\User\Hook\UserEffectiveGroupsHook,
	\MediaWiki\User\Hook\UserIsBotHook,
	\MediaWiki\Hook\SpecialListusersQueryInfoHook,
	\MediaWiki\Hook\UsersPagerDoBatchLookupsHook,
	\MediaWiki\Hook\ChangeUserGroupsHook
{
	private GlobalPermissionsRegistry $registry;

	public function __construct(
		GlobalPermissionsRegistry $registry
	) {
		$this->registry = $registry;
	}

	/**
	 * @param User $user User to get groups for
	 * @param string[] &$groups Current effective groups
	 * @return bool|void True or no return value to continue or false to abort
	 */
	public function onUserEffectiveGroups( $user, &$groups ) {
		if ( $user->isRegistered() ) {
			$groups = array_unique( array_merge( $groups, $this->registry->getGroupsForUser( $user ) ) );
		}
	}

	/**
	 * @param User $user
	 * @param bool &$isBot Whether this is user a bot or not (boolean)
	 * @return bool|void True or no return value to continue or false to abort
	 */
	public function onUserIsBot( $user, &$isBot ) {
		if ( $user->isRegistered() ) {
			foreach ( $this->registry->getGroupsForUser( $user ) as $group ) {
				if ( str_contains( $group, '-bot' ) ) {
					$isBot = true;
					break;
				}
			}
		}
	}

	/**
	 * @param UsersPager $pager The UsersPager instance
	 * @param array &$query The query array to be returned
	 * @return bool|void True or no return value to continue or false to abort
	 */
	public function onSpecialListusersQueryInfo( $pager, &$query ) {
		if ( !isset( $query['conds']['ug_group'] ) ) {
			return;
		}

		$group = $pager->getDatabase()->addQuotes( $pager->requestedGroup );
		$conds = [];

		foreach ( $this->registry->getSources() as $sourceDb => $info ) {
			if ( !in_array( $pager->requestedGroup, $info ) ) {
				continue;
			}

			$tableRef = "$sourceDb.user_groups";
			$tableAlias = "ug_$sourceDb";
			$query['tables'][$tableAlias] = $tableRef;
			$query['join_conds'][$tableAlias] = [
				'LEFT JOIN',
				"user_id = $tableAlias.ug_user"
			];

			$conds[] = "$tableAlias.ug_group = $group";
		}

		// Rewrite the group condition to account for the global groups
		if ( !empty( $conds ) ) {
			unset( $query['conds']['ug_group'] );
			$query['conds'][] = "user_groups.ug_group = $group OR " . implode( ' OR ', $conds );
			// We need to also rewrite the ug_expiry condition
			foreach ( $query['conds'] as $index => &$cond ) {
				if ( str_starts_with( $cond, 'ug_expiry' ) ) {
					$query['conds'][] = str_replace( 'ug_expiry', 'user_groups.ug_expiry', $cond );
					unset( $query['conds'][$index] );
					break;
				}
			}
		}
	}

	/**
	 * @param IReadableDatabase $dbr Read-only database handle
	 * @param int[] $userIds Array of user IDs whose groups we should look up
	 * @param array &$cache Array of user ID -> (array of internal group name (e.g. 'sysop') ->
	 *   UserGroupMembership object)
	 * @param array &$groups Array of group name -> bool true mappings for members of a given user
	 *   group
	 * @return bool|void True or no return value to continue or false to abort
	 */
	public function onUsersPagerDoBatchLookups( $dbr, $userIds, &$cache, &$groups ) {
		foreach ( $userIds as $userId ) {
			// TODO:
		}
		return true;
	}

	/**
	 * Do not allow anyone to grant restricted groups that are configured to be loaded from another wiki.
	 *
	 * @param User $performer The User who will perform the change
	 * @param User|UserIdentity $user The User whose groups will be changed, for local group changes this is a
	 *   User class, for interwiki group changes this was a UserRightsProxy until 1.40 and is a UserIdentity since 1.41
	 * @param array &$add The groups that will be added
	 * @param array &$remove The groups that will be removed
	 * @return bool|void True or no return value to continue or false to abort
	 */
	public function onChangeUserGroups( $performer, $user, &$add, &$remove ) {
		$add = array_diff( $add, $this->registry->getRestrictedGroups() );
	}
}
