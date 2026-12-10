<?php

namespace MediaWiki\Extension\IssueTrackerLinks\Maintenance;

use MediaWiki\Maintenance\LoggedUpdateMaintenance;

$IP = getenv( 'MW_INSTALL_PATH' );
if ( $IP === false ) {
	$IP = dirname( __DIR__, 4 );
}
require_once "$IP/maintenance/Maintenance.php";

class PopulateAuthTokensActor extends LoggedUpdateMaintenance {

	public function __construct() {
		parent::__construct();
		$this->addDescription(
			'Populates issuetrackerlinks_auth_tokens.itlat_actor from issuetrackerlinks_auth_tokens.itlat_user'
		);
		$this->setBatchSize( 100 );
		$this->requireExtension( 'IssueTrackerLinks' );
	}

	/**
	 * @return string
	 */
	protected function getUpdateKey() {
		return 'IssueTrackerLinks-' . __CLASS__;
	}

	/**
	 * @return bool
	 */
	protected function doDBUpdates() {
		$dbw = $this->getPrimaryDB();
		if ( !$dbw->fieldExists( 'issuetrackerlinks_auth_tokens', 'itlat_actor', __METHOD__ ) ) {
			$this->output( "Field issuetrackerlinks_auth_tokens.itlat_actor does not exist, run update.php first\n" );
			return false;
		}
		$userIdentityLookup = $this->getServiceContainer()->getUserIdentityLookup();
		$actorNormalization = $this->getServiceContainer()->getActorNormalization();

		$updated = 0;
		$unknown = 0;
		$lastUserId = 0;
		while ( true ) {
			$userIds = $dbw->newSelectQueryBuilder()
				->select( 'itlat_user' )
				->distinct()
				->from( 'issuetrackerlinks_auth_tokens' )
				->where( [
					'itlat_actor' => 0,
					$dbw->expr( 'itlat_user', '>', $lastUserId ),
				] )
				->orderBy( 'itlat_user' )
				->limit( $this->getBatchSize() )
				->caller( __METHOD__ )
				->fetchFieldValues();
			if ( !$userIds ) {
				break;
			}
			foreach ( $userIds as $userId ) {
				$lastUserId = (int)$userId;
				$user = $userIdentityLookup->getUserIdentityByUserId( $lastUserId );
				if ( !$user ) {
					$this->output( "User with ID $lastUserId does not exist, skipping\n" );
					$unknown++;
					continue;
				}
				$actorId = $actorNormalization->acquireActorId( $user, $dbw );
				$dbw->newUpdateQueryBuilder()
					->update( 'issuetrackerlinks_auth_tokens' )
					->set( [ 'itlat_actor' => $actorId ] )
					->where( [ 'itlat_user' => $lastUserId, 'itlat_actor' => 0 ] )
					->caller( __METHOD__ )
					->execute();
				$updated += $dbw->affectedRows();
			}
			$this->waitForReplication();
		}

		$this->output( "Populated itlat_actor for $updated rows, $unknown unknown user IDs skipped\n" );
		return true;
	}
}

$maintClass = PopulateAuthTokensActor::class;
require_once RUN_MAINTENANCE_IF_MAIN;
