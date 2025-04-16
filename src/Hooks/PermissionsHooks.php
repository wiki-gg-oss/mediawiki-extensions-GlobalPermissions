<?php
namespace MediaWiki\Extension\GlobalPermissions\Hooks;

use MediaWiki\Extension\GlobalPermissions\GlobalPermissionsRegistry;
use MediaWiki\Pager\UsersPager;
use MediaWiki\User\User;
use MediaWiki\User\UserGroupMembership;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\Rdbms\IExpression;
use Wikimedia\Rdbms\IReadableDatabase;
use Wikimedia\Rdbms\OrExpressionGroup;

final class PermissionsHooks implements
    \MediaWiki\User\Hook\UserEffectiveGroupsHook,
	\MediaWiki\User\Hook\UserIsBotHook,
	\MediaWiki\Hook\SpecialListusersQueryInfoHook,
	\MediaWiki\Hook\UsersPagerDoBatchLookupsHook,
	\MediaWiki\Hook\ChangeUserGroupsHook,
	\MediaWiki\Extension\GlobalPermissions\Internal\WggSpecialStatisticsGetSkipGroupsHook
{
	public function __construct(
		private readonly GlobalPermissionsRegistry $registry
	) { }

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
		if ( !$isBot && $user->isRegistered() ) {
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

		$dbr = $pager->getDatabase();

		$group = $dbr->addQuotes( $pager->requestedGroup );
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
			foreach ( $query['conds'] as $index => $cond ) {
				// Get the SQL from this expression
				$condsql = $cond;
				if ( $cond instanceof IExpression ) {
					$condsql = $cond->toSql( $dbr );
				} else {
					$condsql = $cond;
				}

				if ( is_integer( $index ) && str_contains( $condsql, 'ug_expiry' ) ) {
					$query['conds'][] = str_replace( 'ug_expiry', 'user_groups.ug_expiry', $condsql );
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
		// We're doing queries locally to optimise this hotpath
        foreach ( $this->registry->getSources() as $shareDb => $shareGroups ) {
            $dbr = $this->registry->getReadDbConnectionRef( $shareDb );
            $rows = $dbr->newSelectQueryBuilder()
                ->select( [
					'ug_user',
					'ug_group',
					'ug_expiry',
				] )
                ->from( 'user_groups' )
                ->where( $this->registry->getQueryConditions( $dbr, $userIds, $shareGroups ) )
				->caller( __METHOD__ )
				->fetchResultSet();
			
			foreach ( $rows as $row ) {
				$ugm = new UserGroupMembership(
					(int)$row->ug_user,
					$row->ug_group,
					$row->ug_expiry === null ? null : wfTimestamp( TS_MW, $row->ug_expiry )
				);
				if ( !$ugm->isExpired() ) {
					$groups[$row->ug_group] = true;
					$cache[$row->ug_user][$row->ug_group] = $ugm;
				}
			}
		}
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

	/**
	 * @inheritDoc
	 */
    public function onWggSpecialStatisticsGetSkipGroups( array &$results ): void {
		$localGroups = $this->registry->getSources()[WikiMap::getCurrentWikiId()] ?? [];
		$results = [
			...$results,
			...array_diff( $this->registry->getRestrictedGroups(), $localGroups ),
		];
	}
}
