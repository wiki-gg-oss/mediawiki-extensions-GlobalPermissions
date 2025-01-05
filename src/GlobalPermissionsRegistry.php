<?php
namespace MediaWiki\Extension\GlobalPermissions;

use MapCacheLRU;
use MediaWiki\Config\ServiceOptions;
use MediaWiki\MainConfigNames;
use MediaWiki\User\UserIdentity;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ReadOnlyMode;

class GlobalPermissionsRegistry {
    public const SERVICE_NAME = 'GlobalPermissions.Registry';

    /**
     * @internal Use only in ServiceWiring
     */
    public const CONSTRUCTOR_OPTIONS = [
        MainConfigNames::DBname,
        'GlobalPermissionsDatabases',
        'GlobalPermissionsPinnedUsers',
        'GlobalPermissionsRestrictedGroups',
    ];

    private const SHARED_CACHE_TTL = 60 * 2;
    private const PROCESS_CACHE_SIZE = 15;
    private const PROCESS_CACHE_TTL = WANObjectCache::TTL_PROC_SHORT;

    private array $dbReadIndexCache;
    private MapCacheLRU $processCache;

    public function __construct(
        private readonly ServiceOptions $options,
        private readonly IConnectionProvider $iConnectionProvider,
        private readonly ReadOnlyMode $readOnlyMode,
        private readonly WANObjectCache $wanObjectCache
    ) {
        $options->assertRequiredOptions( self::CONSTRUCTOR_OPTIONS );
        $this->dbReadIndexCache = [];
        $this->processCache = new MapCacheLRU( self::PROCESS_CACHE_SIZE );
    }

    private function getDbConnectionRef( string $name, int $index ): IDatabase {
        return $this->dbLoadBalancerFactory->getMainLB( $name )->getConnection( $index, [], $name );
    }

    public function getReadDbConnectionRef( string $name ): IDatabase {
        if ( !array_key_exists( $name, $this->dbReadIndexCache ) ) {
            $index = DB_REPLICA;
            if (
                !$this->readOnlyMode->isReadOnly( $name )
                && $this->dbLoadBalancerFactory->getMainLB( $name )->hasOrMadeRecentPrimaryChanges()
            ) {
                $index = DB_PRIMARY;
            }
            $this->dbReadIndexCache[$name] = $index;
        }
        return $this->getDbConnectionRef( $name, $this->dbReadIndexCache[$name] );
    }

    private function makeCacheKey( string $shareName, int $userId ): string {
        return $this->wanObjectCache->makeGlobalKey( 'globalpermissions', 1, $shareName, $userId );
    }

    public function getSources(): array {
        return $this->options->get( 'GlobalPermissionsDatabases' );
    }

    public function getRestrictedGroups(): array {
        $thisWikiId = WikiMap::getCurrentWikiId();
        $dbs = $this->options->get( 'GlobalPermissionsDatabases' );
        if ( array_key_exists( $thisWikiId, $dbs ) ) {
            unset( $dbs[$thisWikiId] );
        }
        $externals = array_merge( ...array_values( $dbs ) );
        $restricted = array_intersect( $externals, $this->options->get( 'GlobalPermissionsRestrictedGroups' ) );
        return $restricted;
    }

    public function getQueryConditions( IDatabase $dbr, $userIds, array $shareGroups ): array {
        return [
            'ug_user' => $userIds,
            'ug_group' => $shareGroups,
            'ug_expiry IS NULL OR ug_expiry >= ' . $dbr->addQuotes( $dbr->timestamp() ),
        ];
    }

    public function getGroupsForUserId( int $userId ): array {
        $results = [];

        // Get pinned permissions
        foreach ( $this->options->get( 'GlobalPermissionsPinnedUsers' ) as $group => $userIds ) {
            if ( in_array( $userId, $userIds ) ) {
                $results[] = $group;
            }
        }
        
        // Load permissions from databases
        foreach ( $this->options->get( 'GlobalPermissionsDatabases' ) as $shareDb => $shareGroups ) {
            $cacheKey = $this->makeCacheKey( $shareDb, $userId );
            $results = array_merge(
                $results,
                $this->processCache->getWithSetCallback(
                    $cacheKey,
                    function () use ( $cacheKey, $shareDb, &$shareGroups, $userId ) {
                        return $this->wanObjectCache->getWithSetCallback(
                            $cacheKey,
                            self::SHARED_CACHE_TTL,
                            function ( $old, &$ttl, &$setOpts ) use ( $shareDb, &$shareGroups, $userId ) {
                                $dbw = $this->getReadDbConnectionRef( $shareDb );
                                return $dbw->newSelectQueryBuilder()
                                    ->select( 'ug_group' )
                                    ->from( 'user_groups' )
                                    ->where( $this->getQueryConditions( $dbw, $userId, $shareGroups ) )
                                    ->caller( __METHOD__ )
                                    ->fetchFieldValues();
                            },
                            [
                                // Avoid database stampede
                                'lockTSE' => 300,
                            ]
                        );
                    },
                    1.0,
                    self::PROCESS_CACHE_TTL
                )
            );
        }

        sort( $results );
        return array_unique( $results );
    }

    public function getGroupsForUser( UserIdentity $user ): array {
        return $this->getGroupsForUserId( $user->getId() );
    }

    public function purgeLocalCacheForUserId( int $userId ): void {
        $key = $this->makeCacheKey( $this->options->get( MainConfigNames::DBname ), $userId );
        $this->wanObjectCache->delete( $key );
        $this->processCache->clear( [ $key ] );
    }

    public function purgeLocalCacheForUser( UserIdentity $user ): void {
        $this->purgeLocalCacheForUserId( $user->getId() );
    }
}
