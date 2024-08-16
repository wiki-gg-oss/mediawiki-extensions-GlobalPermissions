<?php
namespace MediaWiki\Extension\GlobalPermissions\SpecialPages;

use MediaWiki\Extension\GlobalPermissions\GlobalPermissionsRegistry;
use MediaWiki\Html\Html;
use MediaWiki\Pager\UsersPager;
use MediaWiki\Specials\SpecialUserRights;
use MediaWiki\User\ActorStoreFactory;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserGroupManagerFactory;
use MediaWiki\User\UserGroupMembership;
use MediaWiki\User\UserIdentity;
use MediaWiki\User\UserNamePrefixSearch;
use MediaWiki\User\UserNameUtils;
use MediaWiki\Watchlist\WatchlistManager;
use User;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\IReadableDatabase;

class SpecialUserRightsGp extends SpecialUserRights {
	/**
	 * @param GlobalPermissionsRegistry $globalPermissionsRegistry
	 * @param UserGroupManagerFactory|null $userGroupManagerFactory
	 * @param UserNameUtils|null $userNameUtils
	 * @param UserNamePrefixSearch|null $userNamePrefixSearch
	 * @param UserFactory|null $userFactory
	 * @param ActorStoreFactory|null $actorStoreFactory
	 * @param WatchlistManager|null $watchlistManager
	 */
	public function __construct(
        private GlobalPermissionsRegistry $globalPermissionsRegistry,
		UserGroupManagerFactory $userGroupManagerFactory = null,
		UserNameUtils $userNameUtils = null,
		UserNamePrefixSearch $userNamePrefixSearch = null,
		UserFactory $userFactory = null,
		ActorStoreFactory $actorStoreFactory = null,
		WatchlistManager $watchlistManager = null
	) {
		parent::__construct(
            $userGroupManagerFactory,
            $userNameUtils,
            $userNamePrefixSearch,
            $userFactory,
            $actorStoreFactory,
            $watchlistManager
        );
	}

	/**
     * Disallow adding restricted global groups unless on origin wiki.
     *
	 * @return array [
	 *   'add' => [ addablegroups ],
	 *   'remove' => [ removablegroups ],
	 *   'add-self' => [ addablegroups to self ],
	 *   'remove-self' => [ removable groups from self ]
	 *  ]
	 */
	protected function changeableGroups() {
		$ret = parent::changeableGroups();
        $restricted = $this->globalPermissionsRegistry->getRestrictedGroups();
		$ret['add'] = array_diff( $ret['add'], $restricted );
		$ret['add-self'] = array_diff( $ret['add-self'], $restricted );
        return $ret;
	}

	/**
	 * Inject a line with global group memberships. Yes, this sucks. No, it can't be done any better.
	 *
	 * @param UserIdentity $user
	 * @param string[] $groups Array of groups the user is in. Not used by this implementation
	 *   anymore, but kept for backward compatibility with subclasses
	 * @param UserGroupMembership[] $groupMemberships Associative array of (group name => UserGroupMembership
	 *   object) containing the groups the user is in
	 */
	protected function showEditUserGroupsForm( $user, $groups, $groupMemberships ) {
        parent::showEditUserGroupsForm( $user, $groups, $groupMemberships );

        $globalGroups = $this->globalPermissionsRegistry->getGroupsForUser( $user );
        if ( empty( $globalGroups ) ) {
            return;
        }

		$language = $this->getLanguage();
		$globalLinks = $language->commaList( array_map(
            fn ( $item ) => UserGroupMembership::getLinkHTML( $item, $this->getContext(), null ),
            $globalGroups
        ) );
		$globalIntro = $this->msg( 'extglobalpermissions-globalmemberof' )
		    ->numParams( count( $globalGroups ) )
			->params( $user->getName() )
			->parse();
		$inject = Html::rawElement(
            'p',
            [],
            "$globalIntro $globalLinks"
        );

        $html = str_replace(
            '<table class="mw-userrights-groups">',
            "$inject<table class=\"mw-userrights-group\">",
            $this->getOutput()->getHTML()
        );
        $this->getOutput()->clearHTML();
        $this->getOutput()->addHTML( $html );
    }
}
