<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author PocketMine Team
 * @link http://www.pocketmine.net/
 *
 *
 */

declare(strict_types=1);

namespace pocketmine\entity\projectile;

use pocketmine\block\Block;
use pocketmine\entity\Entity;
use pocketmine\entity\EntitySizeInfo;
use pocketmine\entity\Explosive;
use pocketmine\entity\Living;
use pocketmine\entity\Location;
use pocketmine\entity\NeverSavedWithChunkEntity;
use pocketmine\entity\object\FireworkRocketEffectsTrait;
use pocketmine\event\entity\EntityDamageByChildEntityEvent;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\item\FireworkRocketExplosion;
use pocketmine\math\RayTraceResult;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;

class CrossbowFirework extends Projectile implements Explosive, NeverSavedWithChunkEntity{
	use FireworkRocketEffectsTrait;

	public static function getNetworkTypeId() : string{ return EntityIds::FIREWORKS_ROCKET; }

	/** @param FireworkRocketExplosion[] $explosions */
	public function __construct(Location $location, ?Entity $shootingEntity, private int $flightTime, private array $explosions){
		parent::__construct($location, $shootingEntity);
	}

	protected function getInitialSizeInfo() : EntitySizeInfo{ return new EntitySizeInfo(0.25, 0.25); }

	protected function getInitialDragMultiplier() : float{ return 0.0; }

	protected function getInitialGravity() : float{ return 0.0; }

	public function canSaveWithChunk() : bool{
		return false;
	}

	public function canBeMovedByCurrents() : bool{
		return false;
	}

	public function canCollideWith(Entity $entity) : bool{
		// In Bedrock, rockets fly through entities and detonate when the fuse expires.
		return false;
	}

	protected function onHitBlock(Block $blockHit, RayTraceResult $hitResult) : void{
		$normal = Vector3::zero()->getSide($hitResult->getHitFace());
		$normalSpeed = $this->motion->dot($normal);
		if($normalSpeed < 0){
			$this->motion = $this->motion->subtractVector($normal->multiply(1.7 * $normalSpeed));
		}
		$this->location = Location::fromObject(
			$this->location->addVector($normal->multiply(0.001)),
			$this->getWorld(),
			$this->location->yaw,
			$this->location->pitch
		);
		$this->recalculateBoundingBox();
	}

	protected function entityBaseTick(int $tickDiff = 1) : bool{
		parent::entityBaseTick($tickDiff);
		if(!$this->closed && !$this->isFlaggedForDespawn() && $this->ticksLived >= $this->flightTime){
			$this->flagForDespawn();
			$this->explode();
			return true;
		}
		// The fuse must keep ticking even after the rocket stops moving.
		return !$this->closed;
	}

	protected function canHitFireworkTarget(Living $target) : bool{
		return true;
	}

	protected function createFireworkDamageEvent(Living $target, float $damage) : EntityDamageByEntityEvent{
		$owner = $this->getOwningEntity();
		$event = $owner !== null ?
			new EntityDamageByChildEntityEvent($owner, $this, $target, EntityDamageEvent::CAUSE_ENTITY_EXPLOSION, $damage) :
			new EntityDamageByEntityEvent($this, $target, EntityDamageEvent::CAUSE_ENTITY_EXPLOSION, $damage);
		if($this->isPlayerDamageBlocked($target, $owner)){
			$event->cancel();
		}
		return $event;
	}

	public function explode() : void{
		$this->explodeFirework($this->explosions);
	}

	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);
		$this->syncFireworkProperties($properties, $this->explosions);
	}
}
