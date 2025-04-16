<?php

namespace MediaWiki\Extension\GlobalPermissions\Internal;

interface WggSpecialStatisticsGetSkipGroupsHook {
    /**
     * Custom wiki.gg core hook. Groups emitted by this hook will not be displayed on Special:Statistics.
     *
     * @param array &$results
     * @return void
     */
    public function onWggSpecialStatisticsGetSkipGroups( array &$results ): void;
}
