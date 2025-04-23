<?php
namespace MediaWiki\Extension\GlobalPermissions\Hooks;

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\GlobalPermissions\GlobalPermissionsRegistry;
use MediaWiki\Message\Message;
use MediaWiki\User\User;
use MediaWiki\User\UserGroupMembership;
use MediaWiki\WikiMap\WikiMap;

final class SpecialPagesHandler implements
    \MediaWiki\Preferences\Hook\GetPreferencesHook,
	\MediaWiki\Extension\GlobalPermissions\Internal\WggSpecialStatisticsGetSkipGroupsHook
{
	public function __construct(
		private readonly GlobalPermissionsRegistry $registry
	) { }

	/**
     * Display a list of global group memberships on Special:Preferences.
     *
	 * @param User $user User whose preferences are being modified
	 * @param array &$preferences Preferences description array, to be fed to an HTMLForm object
	 * @return bool|void True or no return value to continue or false to abort
	 */
	public function onGetPreferences( $user, &$preferences ) {
        $context = RequestContext::getMain();
		$userName = $user->getName();
		$lang = $context->getLanguage();
        $userGlobalGroups = $this->registry->getGroupsForUser( $user );

        $preferences = wfArrayInsertAfter(
            $preferences,
            [
                'globalusergroups' => [
                    'type' => 'info',
                    'label-message' => [ 'extglobalpermissions-prefs-globalmemberof',
                        Message::numParam( count( $userGlobalGroups ) ), $userName ],
                    'default' => function () use ( $user, $userGlobalGroups, $context, $lang, $userName ) {
                        if ( empty( $userGlobalGroups ) ) {
                            return $context->msg( 'rightsnone' )->escaped();
                        }

                        $userGroups = $userMembers = [];
                        foreach ( $userGlobalGroups as $ueg ) {
                            $userGroups[] = UserGroupMembership::getLinkHTML( $ueg, $context );
                            $userMembers[] = UserGroupMembership::getLinkHTML( $ueg, $context, $userName );
                        }
                        sort( $userGroups );
                        sort( $userMembers );
                        return $context->msg( 'prefs-memberingroups-type' )
                            ->rawParams( $lang->commaList( $userGroups ), $lang->commaList( $userMembers ) )
                            ->escaped();
                    },
                    'raw' => true,
                    'section' => 'personal/info',
                ],
            ],
            'usergroups'
        );
    }

	/**
     * Filter out global-only groups that cannot be granted locally from Special:Statistics. This requires a core patch,
     * as out-of-the-box there are no hooks that let us do this.
     *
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
